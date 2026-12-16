<?php
/**
 * Paystack monetization provider class file.
 * 
 * @author Callistus Nwachukwu
 * @package SmliserPaystack
 */
declare( strict_types=1 );
namespace SmliserPaystack;

use Callismart\Cache\Cache;
use Callismart\Http\Exceptions\HttpRequestException;
use Callismart\Http\Exceptions\HttpTimeoutException;
use Callismart\Http\HttpClient;
use Callismart\Http\HttpRequest;
use SmartLicenseServer\Core\URL;
use SmartLicenseServer\Core\URLManager;
use SmartLicenseServer\Monetization\Sales\PaymentRequest;
use SmartLicenseServer\Monetization\Sales\PaymentStep;
use SmartLicenseServer\Exceptions\Exception;
use SmartLicenseServer\Monetization\Price;
use SmartLicenseServer\Monetization\Sales\PaymentResult;

/**
 * The Paystack monetization provider class.
 */
final class PaystackProvider extends MonetizationSupport {

	public function __construct(
        protected HttpClient $http_client,
        protected Cache $cache,
        URLManager $urlmanager
    ) {
		return parent::__construct( $urlmanager );
	}

	public function start_payment( PaymentRequest $request ) : PaymentStep|Exception {
		if ( ! $this->is_ready() ) {
            return $this->error( 'not_configured', smliser__( 'Paystack is not configured.' ), 503 );
        }

        $amount = 'XOF' === $request->currency ? $request->amount_minor * 100 : $request->amount_minor;
        try {
			$tx_ref = sprintf( '%s-%s', $request->checkout_id, bin2hex( random_bytes( 4 ) ) );
		} catch ( \Throwable $e ) {
			return $this->error( 'reference_unavailable', smliser__( 'Could not create a checkout reference.' ), 503 );
		}

        $data   = $this->api(
            method: 'POST',
            path: 'initialize',
            data: [
                'email'     => $request->buyer_email,
                'amount'    => $amount,
                'currency'  => $request->currency,
                'reference' => $tx_ref,
                'metadata'  => [
                    'smliser_checkout_id'   => $request->checkout_id,
                    'smliser_tier_id'       => $request->tier_id,
                    'smliser_tier_name'     => $request->tier_name,
                    'smliser_app_name'      => $request->app_name
                ],
                
            ],
        );

        if ( $data instanceof Exception ) {
            return $data;
        }

        $access_code    = (string) ( $data['data']['access_code'] ?? '' );
        $config = [
            'amount'    => $amount,
            'currency'  => $request->currency,
            'tx_ref'    => $tx_ref,
            'customer'  => [
                'name'  => $request->buyer_name,
                'email' => $request->buyer_email
            ],
            'access_code'   => $access_code
        ];

        return PaymentStep::widget(
            script_url: $this->urlmanager->extensions_url( "{$this->get_id()}/checkout.js" )->url(),
            config: $config,
            reference: $tx_ref
        );
	}

	public function verify_payment( PaymentRequest $request, array $hint = [] ) : PaymentResult|Exception {
        $reference = (string) $request->payment_reference;

        if ( ! str_starts_with( $reference, $request->checkout_id . '-' ) ) {
            return PaymentResult::pending();
        }

        $response = $this->api( 'GET', 'verify/' . $reference );

        if ( $response instanceof Exception ) {
            return $response;
        }

        $tx = $response['data'] ?? null;

        if ( ! is_array( $tx ) ) {
            return $this->error( 'paystack_error', smliser__( 'An unexpected error has occurred' ), 503 );
        }

        $status = $tx['status'] ?? '';

        if ( 'abandoned' === $status ) {
            return PaymentResult::none();
        }

        if ( in_array( $status, [ 'failed', 'reversed' ], true ) ) {
            return PaymentResult::failed( $this->text( $tx['gateway_response'] ?? '' ) ?: smliser__( 'Transaction was not successful.' ) );
        }

        if ( 'success' !== $status ) {
            return PaymentResult::pending();
        }

        if ( ( $tx['reference'] ?? '' ) !== $reference ) {
            return $this->error( 'transaction_mismatch', smliser__( 'This transaction does not match the checkout.' ), 409 );
        }

        $amount = min( (int) ( $tx['requested_amount'] ?? 0 ), (int) ( $tx['amount'] ?? 0 ) );
        $paid   = $this->from_paystack_amount( $amount, (string) ( $tx['currency'] ?? '' ) );

        return $paid instanceof Exception
            ? $paid
            : PaymentResult::paid( (string) $tx['id'], $paid->amount_minor, $paid->currency );
    }

    private function api(string $method, string $path, array $data = []): array|Exception {
        $credentials    = $this->get_credentials();
        $http_request   = new HttpRequest(
            method: $method,
            url: URL::from( static::API_URL )->append_path( $path )->url(),
            headers: [
                'Authorization' => \sprintf( 'Bearer %s', $credentials['secret_key'] ),
                'Cache-Control' => 'no-cache'
            ],
            verify_ssl: true,
            timeout: 60
        );

        if ( 'GET' !== $method ) {
            $http_request   = $http_request->with_json( $data );
        }

        try {
            $response   = $this->http_client->send( $http_request );
        } catch ( HttpTimeoutException $e ) {

            return $this->error( 'http_timeout', smliser__( 'Provider API timed out' ), 503 );
            
        } catch ( HttpRequestException $e ) {
            \smliser_log_error( $e , true );
            return $this->error( 'unexpected_error', smliser__( 'An unexpected error occurred, contact us if this issue persists.' ), 503 );
        }

		$body = $response->json();

		if ( ! $response->is_success() || ! is_array( $body ) || true !== $body['status'] ) {
			$message = is_array( $body ) ? $this->text( $body['message'] ?? '' ) : '';

			return $this->error(
				'paystack_api_error',
				'' !== $message ? $message : smliser__( 'Paystack rejected the request.' ),
				$response->is_server_error() ? 503 : 400
			);
		}

		return $body;
    }

    private function from_paystack_amount( int $amount, string $currency ) : Price|Exception {
        if ( 'XOF' === $currency ) {
            if ( 0 !== $amount % 100 ) {
                return $this->error( 'conversion_error', 'Unexpected fractional XOF amount.', 503 );
            }

            $amount = intdiv( $amount, 100 );
        }

        return new Price( $amount, $currency );
    }
}
