<?php
/**
 * App transfer declined email template.
 *
 * Sent to the owner of an app when the recipient declines its transfer.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

/**
 * The news, to the offering owner, that the recipient declined.
 */
class AppTransferDeclinedEmail extends AppTransferEmail {

	public static function template_key() : string {
		return 'app_transfer_declined';
	}

	protected function subject() : string {
		$names = $this->names();

		/* translators: 1: who the app was offered to, 2: app name. */
		return sprintf( smliser__( '%1$s declined the transfer of %2$s' ), $names['to'], $names['app'] );
	}

	protected function preheader() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( '%s stays yours.' ), $names['app'] );
	}

	public function label() : string {
		return smliser__( 'App Transfer Declined' );
	}

	public function description() : string {
		return smliser__( 'Sent to the owner of an app when the recipient declines its transfer.' );
	}

	public function get_blocks() : array {
		return [
			self::greeting_block(),
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => 'warning',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( '{{to_owner}} declined the transfer of {{app_title}}. The app stays yours; you can offer it to someone else.' ),
				'editable'  => true,
				'removable' => false,
			],
			self::details_block( false ),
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
