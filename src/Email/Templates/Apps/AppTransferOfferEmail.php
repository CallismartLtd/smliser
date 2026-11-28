<?php
/**
 * App transfer offer email template.
 *
 * Sent to the recipient of an app transfer: the offer, with the link to accept or decline it.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

/**
 * The offer of an app to its recipient, with the link to answer it.
 */
class AppTransferOfferEmail extends AppTransferEmail {

	public static function template_key() : string {
		return 'app_transfer_offer';
	}

	protected function subject() : string {
		$names = $this->names();

		/* translators: 1: owner offering the app, 2: app name. */
		return sprintf( smliser__( '%1$s wants to transfer %2$s to you' ), $names['from'], $names['app'] );
	}

	protected function preheader() : string {
		$names = $this->names();

		/* translators: %s: app name. */
		return sprintf( smliser__( 'Review the transfer of %s: it moves only if you accept.' ), $names['app'] );
	}

	public function label() : string {
		return smliser__( 'App Transfer Offer' );
	}

	public function description() : string {
		return smliser__( 'Sent to the recipient when an app owner offers them an app, with the link to accept or decline.' );
	}

	public function get_blocks() : array {
		return [
			self::greeting_block(),
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => 'info',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( '{{from_owner}} wants to transfer {{app_title}} to {{to_owner}}. Ownership moves only if the offer is accepted.' ),
				'editable'  => true,
				'removable' => false,
			],
			self::details_block(),
			[
				'id'        => 'button',
				'type'      => 'button',
				'label'     => smliser__( 'Review the transfer' ),
				'url'       => '{{action_url}}',
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'instructions',
				'type'      => 'text',
				/* translators: Words in double braces, such as {{app_title}}, are replaced; keep them as is. */
				'content'   => smliser__( 'Sign in to review the offer and accept or decline it. An offer to an organization is answered by one of its administrators, acting for the organization. If nobody answers by {{expires_at}}, the offer lapses and nothing changes.' ),
				'editable'  => true,
				'removable' => true,
			],
			self::closing_block(),
		];
	}
}
