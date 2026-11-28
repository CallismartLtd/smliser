<?php
/**
 * App transfer cancelled email template.
 *
 * Sent to the recipient of an app transfer when the offer is withdrawn.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

/**
 * The news, to the recipient, that an offer was withdrawn.
 */
class AppTransferCancelledEmail extends AppTransferEmail {

	public static function template_key() : string {
		return 'app_transfer_cancelled';
	}

	protected function subject() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( 'The transfer of %s was cancelled' ), $names['app'] );
	}

	protected function preheader() : string {
		$names = $this->names();

		/* translators: %s: owner who offered the app. */
		return sprintf( smliser__( 'The offer from %s no longer stands.' ), $names['from'] );
	}

	public function label() : string {
		return smliser__( 'App Transfer Cancelled' );
	}

	public function description() : string {
		return smliser__( 'Sent to the recipient of an app transfer when the offer is cancelled.' );
	}

	public function get_blocks() : array {
		return [
			self::greeting_block(),
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => 'warning',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( 'The offer to transfer {{app_title}} from {{from_owner}} to {{to_owner}} was cancelled. Nothing changes for you.' ),
				'editable'  => true,
				'removable' => false,
			],
			self::details_block( false ),
			self::closing_block(),
		];
	}
}
