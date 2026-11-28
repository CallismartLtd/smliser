<?php
/**
 * App transfer requested email template.
 *
 * Sent to the owner of an app when they offer it to someone else.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

/**
 * The confirmation, to the offering owner, that an offer was made.
 */
class AppTransferRequestedEmail extends AppTransferEmail {

	public static function template_key() : string {
		return 'app_transfer_requested';
	}

	protected function subject() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( 'You offered %s to another owner' ), $names['app'] );
	}

	protected function preheader() : string {
		$names = $this->names();

		/* translators: %s: who the app is offered to. */
		return sprintf( smliser__( 'The app stays yours until %s accepts.' ), $names['to'] );
	}

	public function label() : string {
		return smliser__( 'App Transfer Requested' );
	}

	public function description() : string {
		return smliser__( 'Sent to the owner of an app to confirm they offered it to another owner.' );
	}

	public function get_blocks() : array {
		return [
			self::greeting_block(),
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => 'info',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( 'You offered {{app_title}} to {{to_owner}}. It stays yours until they accept, and you can cancel the offer from the app\'s page until then.' ),
				'editable'  => true,
				'removable' => false,
			],
			self::details_block(),
			[
				'id'        => 'button',
				'type'      => 'button',
				'label'     => smliser__( 'Open the app' ),
				'url'       => '{{action_url}}',
				'editable'  => true,
				'removable' => false,
			],
			self::closing_block(),
		];
	}
}
