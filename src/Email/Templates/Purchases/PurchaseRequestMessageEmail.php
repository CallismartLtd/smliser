<?php
/**
 * Purchase message email template.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Purchases;

use SmartLicenseServer\Monetization\Purchase;

/**
 * Sent to a buyer when a reviewer emails them a note about their request.
 *
 * Tokens, besides PurchaseRequestEmail's:
 *   {{message}} The reviewer's note.
 */
class PurchaseRequestMessageEmail extends PurchaseRequestEmail {

	/**
	 * @param Purchase $request The purchase.
	 * @param string          $to      Recipient email address.
	 * @param string          $product What was bought.
	 * @param string          $message The reviewer's note; plain text.
	 */
	public function __construct(
		Purchase $request,
		string $to,
		string $product,
		private readonly string $message
	) {
		parent::__construct( $request, $to, $product );
	}

	public static function template_key() : string {
		return 'purchase_request_message';
	}

	protected function subject() : string {
		return sprintf( smliser__( 'About your purchase #%d' ), $this->request->get_id() );
	}

	protected function preheader() : string {
		return smliser__( 'A message about your purchase.' );
	}

	protected function request_variables() : array {
		return [ '{{message}}' => $this->message ];
	}

	public function label() : string {
		return smliser__( 'Purchase Message' );
	}

	public function description() : string {
		return smliser__( 'Sent to a buyer when a reviewer emails them a note while processing their purchase.' );
	}

	public static function preview() : static {
		return new static( static::preview_request(), 'jane@example.com', smliser__( 'Demo Plugin — Yearly' ), smliser__( "The receipt you sent is hard to read.\nPlease reply to this email with a clearer copy." ) );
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
				'content'   => smliser__( 'We have a message about your purchase #{{request_id}} for {{product}}:' ),
				'editable'  => true,
				'removable' => false,
			],
			static::message_block( 'message', '{{message}}', true ),
			[
				'id'        => 'closing',
				'type'      => 'closing',
				'content'   => smliser__( 'To answer, contact us at {{support_email}} and mention purchase #{{request_id}}.' ),
				'editable'  => true,
				'removable' => false,
			],
		];
	}
}
