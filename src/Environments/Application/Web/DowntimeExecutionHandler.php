<?php
/**
 * DowntimeExecutionHandler class file.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Environments\Application\Web
 * @since 0.2.0
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Environments\Application\Web;

use SmartLicenseServer\Core\Request;
use SmartLicenseServer\Core\Response;
use SmartLicenseServer\Environments\Application\Maintenance\MaintenanceHandlers;
use SmartLicenseServer\Environments\Application\Kernel\ExecutionHandlerInterface;
use SmartLicenseServer\Exceptions\Exception;

/**
 * Class DowntimeExecutionHandler
 *
 * Execution unit for HTTP requests while the application is unavailable
 * (maintenance or upgrade). Every request receives a 503 Service Unavailable
 * response; no routing, authentication or database access takes place.
 *
 * Requests that accept JSON receive the standard JSON error body, all others
 * receive the HTML error document rendered by Response.
 *
 * @package SmartLicenseServer\Environments\Application\Web
 * @since 0.2.0
 */
class DowntimeExecutionHandler implements ExecutionHandlerInterface {

	/**
	 * Error code carried by the downtime response.
	 */
	public const ERROR_CODE = 'service_unavailable';

	/**
	 * The generated HTTP response.
	 *
	 * @var Response|null
	 */
	protected ?Response $response = null;

	/**
	 * Class constructor.
	 *
	 * @param string                  $message     User-facing explanation of the downtime.
	 * @param int                     $retry_after Seconds clients should wait before retrying. Sent as Retry-After.
	 * @param MaintenanceHandlers|null $handlers   Extension endpoints that may answer during maintenance.
	 * @param Request|null            $request     The incoming request.
	 */
	public function __construct(
		protected string $message,
		protected int $retry_after = 300,
		protected ?MaintenanceHandlers $handlers = null,
		protected ?Request $request = null
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function handle() : int {
		if ( null !== $this->handlers && null !== $this->request ) {
			$answer = $this->handlers->dispatch( $this->request );

			if ( null !== $answer ) {
				$this->response = $answer;
				$this->send_response( $answer );

				return $this->response->get_status_code() >= 400 ? 1 : 0;
			}
		}

		$error = new Exception();
		$error->add( self::ERROR_CODE, $this->message, [ 'status' => 503 ] );

		$headers = [
			'Retry-After'   => (string) max( 0, $this->retry_after ),
			'Cache-Control' => 'no-store, no-cache, must-revalidate',
		];

		if ( $this->wants_json() ) {
			$headers['Content-Type'] = 'application/json; charset=utf-8';
		}

		$this->response = Response::error( $error, 503, $headers );
		$this->send_response( $this->response );

		return 1;
	}

	/**
	 * Send a response to the client.
	 *
	 * @param Response $response Response to send.
	 * @return void
	 */
	protected function send_response( Response $response ) : void {
		$response->send();
	}

	/**
	 * Get the resolved response instance.
	 *
	 * @return Response|null
	 */
	public function getResponse() : ?Response {
		return $this->response;
	}

	/**
	 * Whether the client asked for a JSON response.
	 *
	 * @return bool
	 */
	protected function wants_json() : bool {
		$accept = (string) ( $_SERVER['HTTP_ACCEPT'] ?? '' );

		return false !== stripos( $accept, 'application/json' );
	}
}
