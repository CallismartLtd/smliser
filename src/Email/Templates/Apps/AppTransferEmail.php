<?php
/**
 * Base of the app transfer email templates.
 *
 * @author Callistus Nwachukwu
 * @package SmartLicenseServer\Email\Templates
 */

declare( strict_types=1 );

namespace SmartLicenseServer\Email\Templates\Apps;

use SmartLicenseServer\Email\Templates\EmailTemplate;
use SmartLicenseServer\HostedApps\HostedAppsInterface;
use SmartLicenseServer\HostedApps\HostedAppsRegistry;
use SmartLicenseServer\HostedApps\WPPlugin;
use SmartLicenseServer\Security\Actors\User;

/**
 * An email about an offer to transfer an app to another owner.
 *
 * Mandatory (not in EmailPreferences::OPTIONAL_TEMPLATES): it concerns who
 * owns an app. Written in the recipient's language. The body is rendered
 * from the template's own blocks (get_blocks()), the same blocks the email
 * editor starts from.
 *
 * Every token this class adds is HTML-escaped in variables(), because
 * tokens are put into HTML on both render paths.
 *
 * Tokens:
 *   {{recipient_name}}  Who the email is to.
 *   {{app_title}}       The app's name.
 *   {{app_type}}        Its type, e.g. WordPress Plugin.
 *   {{from_owner}}      The owner offering it.
 *   {{to_owner}}        The person or organization it is offered to.
 *   {{expires_at}}      When the offer lapses.
 *   {{action_url}}      The page to act on: the offer, or the app.
 */
abstract class AppTransferEmail extends EmailTemplate {

	/**
	 * @param HostedAppsInterface $app            The app.
	 * @param string              $to             Recipient email address.
	 * @param User|null           $user           The recipient's account, for their language.
	 * @param string              $recipient_name The recipient's name.
	 * @param string              $from_owner     The owner offering the app.
	 * @param string              $to_owner       Who it is offered to.
	 * @param string              $expires_at     When the offer lapses, formatted.
	 * @param string              $action_url     The page to act on.
	 */
	public function __construct(
		protected readonly HostedAppsInterface $app,
		protected readonly string $to,
		protected readonly ?User $user,
		protected readonly string $recipient_name,
		protected readonly string $from_owner,
		protected readonly string $to_owner,
		protected readonly string $expires_at,
		protected readonly string $action_url = ''
	) {}

	protected function recipient() : string {
		return $this->to;
	}

	/**
	 * Write to the recipient in their own language.
	 */
	protected function locale() : ?string {
		return null !== $this->user && $this->user->get_id() > 0 ? smliser_user_locale( $this->user ) : parent::locale();
	}

	/**
	 * The tokens of this template, HTML-escaped.
	 *
	 * @return array<string, string>
	 */
	protected function variables() : array {
		$own = [
			'{{recipient_name}}' => $this->recipient_name,
			'{{app_title}}'      => $this->app->get_name(),
			'{{app_type}}'       => HostedAppsRegistry::instance()->get_app_type_label( $this->app->get_type() ),
			'{{from_owner}}'     => $this->from_owner,
			'{{to_owner}}'       => $this->to_owner,
			'{{expires_at}}'     => $this->expires_at,
			'{{action_url}}'     => $this->action_url,
		];

		return array_merge( parent::variables(), array_map( static fn ( $value ) : string => \escHtml( (string) $value ), $own ) );
	}

	protected function body() : string {
		return $this->interpolate( $this->render_blocks( $this->get_blocks() ) );
	}

	/**
	 * Plain text tokens for a subject line or preheader.
	 *
	 * @return array{app: string, from: string, to: string}
	 */
	protected function names() : array {
		return [ 'app' => $this->app->get_name(), 'from' => $this->from_owner, 'to' => $this->to_owner ];
	}

	/**
	 * The shared greeting block.
	 *
	 * @return array<string, mixed>
	 */
	protected static function greeting_block() : array {
		return [
			'id'        => 'greeting',
			'type'      => 'greeting',
			/* translators: {{recipient_name}} is replaced with a name; keep it as is. */
			'content'   => smliser__( 'Hi {{recipient_name}},' ),
			'editable'  => true,
			'removable' => false,
		];
	}

	/**
	 * The shared details card.
	 *
	 * @param bool $with_expiry Whether to show when the offer lapses.
	 * @return array<string, mixed>
	 */
	protected static function details_block( bool $with_expiry = true ) : array {
		$rows = [
			[ 'label' => smliser__( 'Application' ), 'value' => '{{app_title}}' ],
			[ 'label' => smliser__( 'Type' ), 'value' => '{{app_type}}' ],
			[ 'label' => smliser__( 'From' ), 'value' => '{{from_owner}}' ],
			[ 'label' => smliser__( 'To' ), 'value' => '{{to_owner}}' ],
		];

		if ( $with_expiry ) {
			$rows[] = [ 'label' => smliser__( 'Offer valid until' ), 'value' => '{{expires_at}}' ];
		}

		return [
			'id'        => 'details',
			'type'      => 'detail_card',
			'rows'      => $rows,
			'editable'  => true,
			'removable' => false,
		];
	}

	/**
	 * The shared closing block.
	 *
	 * @return array<string, mixed>
	 */
	protected static function closing_block() : array {
		return [
			'id'        => 'closing',
			'type'      => 'closing',
			/* translators: {{support_email}} is replaced with an email address; keep it as is. */
			'content'   => smliser__( 'If you did not expect this email or believe something is wrong, contact us at {{support_email}}.' ),
			'editable'  => true,
			'removable' => false,
		];
	}

	/**
	 * A preview instance with sample data.
	 *
	 * @return static
	 */
	public static function preview() : static {
		$app = WPPlugin::from_array_minimal( [
			'name' => 'My Awesome Plugin',
			'type' => 'wpplugin',
			'slug' => 'my-awesome-plugin',
		] );

		return new static( $app, 'preview@example.com', null, smliser__( 'Jane Doe' ), smliser__( 'John Smith' ), smliser__( 'Jane Doe' ), gmdate( 'Y-m-d H:i', time() + 14 * 86400 ), 'https://example.com/transfers' );
	}
}
