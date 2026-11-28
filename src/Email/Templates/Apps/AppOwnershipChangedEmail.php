<?php
/**
 * App ownership changed email template.
 *
 * Sent to both the previous and new owner when ownership of a
 * hosted application is transferred.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 * @since 0.2.0
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\Email\Templates\EmailTemplate;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\Security\Actors\User;

class AppOwnershipChangedEmail extends EmailTemplate {

	/**
	 * @param HostedAppsInterface $app            The application being transferred.
	 * @param string              $to             Recipient email address.
	 * @param string              $recipient_name Name of the recipient.
	 * @param string              $previous_owner Name of the previous owner.
	 * @param string              $new_owner      Name of the new owner.
	 * @param bool                $is_new_owner   True if recipient is the new owner,
	 *                                            false if they are the previous owner.
	 * @param User|null           $user           The recipient's account, to write in their language.
	 */
	public function __construct(
		private readonly HostedAppsInterface $app,
		private readonly string              $to,
		private readonly string              $recipient_name,
		private readonly string              $previous_owner,
		private readonly string              $new_owner,
		private readonly bool                $is_new_owner = true,
		private readonly ?User               $user = null
	) {}

	static public function template_key() : string {
		return 'app_ownership_changed';
	}

	protected function subject() : string {
		return $this->is_new_owner
			/* translators: %s: app name. */
			? sprintf( smliser__( 'Ownership of %s Has Been Transferred to You' ), $this->app->get_name() )
			/* translators: %s: app name. */
			: sprintf( smliser__( 'You Are No Longer the Owner of %s' ), $this->app->get_name() );
	}

	protected function recipient() : string {
		return $this->to;
	}

	protected function preheader() : string {
		return $this->is_new_owner
			/* translators: %s: app name. */
			? sprintf( smliser__( 'You are now the owner of %s.' ), $this->app->get_name() )
			/* translators: 1: app name, 2: the new owner. */
			: sprintf( smliser__( 'Ownership of %1$s has been transferred to %2$s.' ), $this->app->get_name(), $this->new_owner );
	}

	/**
	 * Write to the recipient in their own language, when their account is known.
	 */
	protected function locale() : ?string {
		return null !== $this->user && $this->user->get_id() > 0 ? smliser_user_locale( $this->user ) : parent::locale();
	}

	protected function variables() : array {
		return array_merge( parent::variables(), [
			'{{recipient_name}}' => $this->recipient_name,
			'{{app_name}}'       => $this->app->get_name(),
			'{{app_type}}'       => HostedAppsRegistry::instance()->get_app_type_label( $this->app->get_type() ),
			'{{app_slug}}'       => $this->app->get_slug(),
			'{{previous_owner}}' => $this->previous_owner,
			'{{new_owner}}'      => $this->new_owner,
		] );
	}

	/**
	 * The body, from the template's own blocks (the same ones the email editor starts from).
	 *
	 * The tokens are HTML-escaped here, as they go into HTML.
	 */
	protected function body() : string {
		$vars = array_intersect_key(
			$this->variables(),
			array_flip( [ '{{recipient_name}}', '{{app_name}}', '{{app_type}}', '{{app_slug}}', '{{previous_owner}}', '{{new_owner}}' ] )
		);

		return str_replace(
			array_keys( $vars ),
			array_map( static fn ( $value ) : string => \escHtml( (string) $value ), array_values( $vars ) ),
			$this->render_blocks( $this->get_blocks() )
		);
	}

	public function label() : string {
		return smliser__( 'Application Ownership Changed' );
	}
	public function description() : string {
		return smliser__( 'Sent to both the previous and new owner when application ownership is transferred.' );
	}
	public static function preview() : static {
		$app = WPPlugin::from_array_minimal( [
			'name' => 'My Awesome Plugin',
			'type' => 'wpplugin',
			'slug' => 'my-awesome-plugin',
		] );
		return new static( $app, 'preview@example.com', smliser__( 'Jane Doe' ), smliser__( 'John Smith' ), smliser__( 'Jane Doe' ), true );
	}

	public function get_blocks() : array {
		$banner_content = $this->is_new_owner
			? smliser__( 'You are now the owner of {{app_name}}. You have full control over this application.' )
			: smliser__( 'Ownership of {{app_name}} has been transferred to {{new_owner}}. You no longer have owner-level access.' );

		$banner_tone = $this->is_new_owner ? 'success' : 'warning';

		return [
			[
				'id'        => 'greeting',
				'type'      => 'greeting',
				'content'   => smliser__( 'Hi {{recipient_name}},' ),
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'banner',
				'type'      => 'banner',
				'tone'      => $banner_tone,
				'content'   => $banner_content,
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'   => 'details',
				'type' => 'detail_card',
				'rows' => [
					[ 'label' => smliser__( 'Application' ),     'value' => '{{app_name}}' ],
					[ 'label' => smliser__( 'Type' ),            'value' => '{{app_type}}' ],
					[ 'label' => smliser__( 'Previous Owner' ),  'value' => '{{previous_owner}}' ],
					[ 'label' => smliser__( 'New Owner' ),       'value' => '{{new_owner}}' ],
				],
				'editable'  => true,
				'removable' => false,
			],
			[
				'id'        => 'closing',
				'type'      => 'closing',
				'content'   => smliser__( 'If you did not expect this change or believe it was made in error, please contact us immediately at {{support_email}}.' ),
				'editable'  => true,
				'removable' => false,
			],
		];
	}
}
