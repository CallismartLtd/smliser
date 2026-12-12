<?php
/**
 * Purchase received email template.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Purchases;

/**
 * Sent to a buyer when their payment receipt is received.
 */
class PurchaseRequestReceivedEmail extends PurchaseRequestEmail {

	public static function template_key() : string {
		return 'purchase_request_received';
	}

	protected function subject() : string {
		return sprintf( smliser__( 'We received your payment receipt (purchase #%d)' ), $this->request->get_id() );
	}

	protected function preheader() : string {
		return smliser__( 'Your payment receipt is being reviewed. Your license follows once the payment is confirmed.' );
	}

	public function label() : string {
		return smliser__( 'Payment Receipt Received' );
	}

	public function description() : string {
		return smliser__( 'Sent to a buyer when their payment receipt is received.' );
	}

	public static function preview() : static {
		return new static( static::preview_request(), 'jane@example.com', smliser__( 'Demo Plugin — Yearly' ) );
	}

	public function get_blocks() : array {
		return [
			[
				'id'        => 'greeting',
				'type'      => 'greeting',
				'content'   => smliser__( 'Hi {{buyer_name}},' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'intro',
				'type'      => 'text',
				'content'   => smliser__( 'Thank you. We received your payment receipt. We will check the payment and email your license as soon as it is confirmed.' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'details',
				'type'      => 'detail_card',
				'rows'      => [
					[ 'label' => smliser__( 'Purchase' ), 'value' => '#{{request_id}}' ],
					[ 'label' => smliser__( 'Product' ), 'value' => '{{product}}' ],
					[ 'label' => smliser__( 'Price' ), 'value' => '{{price}}' ],
				],
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'closing',
				'type'      => 'closing',
				'content'   => smliser__( 'If you have a question about your purchase, contact us at {{support_email}} and mention purchase #{{request_id}}.' ),
				'editable'  => true,
				'removable' => false,
			],
		];
	}
}
