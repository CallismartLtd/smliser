<?php
/**
 * App transfer expired email template.
 *
 * Sent to the owner of an app when its transfer offer lapses unanswered.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

/**
 * The news, to the offering owner, that nobody answered the offer in time.
 */
class AppTransferExpiredEmail extends AppTransferEmail {

	public static function template_key() : string {
		return 'app_transfer_expired';
	}

	protected function subject() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( 'The transfer of %s expired' ), $names['app'] );
	}

	protected function preheader() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( '%s stays yours.' ), $names['app'] );
	}

	public function label() : string {
		return smliser__( 'App Transfer Expired' );
	}

	public function description() : string {
		return smliser__( 'Sent to the owner of an app when its transfer offer lapses without an answer.' );
	}

	public function get_blocks() : array {
		return [
			self::greeting_block(),
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => 'warning',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( 'The offer to transfer {{app_title}} to {{to_owner}} lapsed on {{expires_at}} without an answer. The app stays yours; you can offer it again.' ),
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
