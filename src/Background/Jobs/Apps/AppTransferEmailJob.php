<?php
/**
 * App transfer email job class file.
 *
 * Emails both sides of an app transfer (HostedApps\Transfers) about what
 * happened to it, each in their own language.
 *
 * Triggered from: AppTransferNotifications.
 *
 * Payload:
 *   transfer_id  (int)    The transfer.
 *   event        (string) One of the EVENT_* constants.
 *   token        (string) requested only: the token of the recipient's link.
 *   new_owner_id (int)    accepted only: the app's new owner record.
 *
 * Who gets what:
 *   requested  The recipient: the offer, with its link. The sender: a confirmation.
 *   accepted   Both: AppOwnershipChangedEmail, as for an owner change in the admin dashboard.
 *   declined   The sender.
 *   cancelled  The recipient.
 *   expired    The sender.
 *
 * A side is a person, or an organization's administrators.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Background\Jobs\Apps
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Background\Jobs\Apps;

use SmartLicenseServer\Background\Jobs\JobHandlerInterface;
use SmartLicenseServer\Core\URLManager;
use Callismart\Mail\Mailer;
use SmartLicenseServer\Email\Templates\Apps\AppOwnershipChangedEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferCancelledEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferDeclinedEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferExpiredEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferOfferEmail;
use SmartLicenseServer\Email\Templates\Apps\AppTransferRequestedEmail;
use SmartLicenseServer\Email\Templates\EmailTemplate;
use SmartLicenseServer\HostedApps\AbstractHostedApp;
use SmartLicenseServer\HostedApps\Transfers\AppTransfer;
use SmartLicenseServer\HostedApps\Transfers\AppTransferRepository;
use SmartLicenseServer\Security\Actors\User;
use SmartLicenseServer\Security\Context\ContextServiceProvider;
use SmartLicenseServer\Security\Owner;

/**
 * Sends the emails of one step of an app transfer.
 */
class AppTransferEmailJob implements JobHandlerInterface {

	public const EVENT_REQUESTED = 'requested';
	public const EVENT_ACCEPTED  = 'accepted';
	public const EVENT_DECLINED  = 'declined';
	public const EVENT_CANCELLED = 'cancelled';
	public const EVENT_EXPIRED   = 'expired';

	/**
	 * @param Mailer                $mailer
	 * @param URLManager            $urlmanager
	 * @param AppTransferRepository $transfers
	 */
	public function __construct(
		protected Mailer $mailer,
		protected URLManager $urlmanager,
		protected AppTransferRepository $transfers
	) {}

	public static function get_job_name() : string {
		return 'send_app_transfer_email';
	}

	public static function get_job_description() : string {
		return smliser__( 'Emails both sides of an app ownership transfer when it is offered, accepted, declined, cancelled or expires.' );
	}

	/**
	 * @param array{transfer_id?: int, event?: string, token?: string, new_owner_id?: int} $payload
	 * @return array{sent: int, skipped: int}
	 */
	public function handle( array $payload = [] ) : mixed {
		$sent     = 0;
		$skipped  = 0;
		$transfer = $this->transfers->find( (int) ( $payload['transfer_id'] ?? 0 ) );
		$app      = $transfer ? $this->transfers->app( $transfer->app_type, $transfer->app_id ) : null;

		if ( null === $transfer || null === $app ) {
			return compact( 'sent', 'skipped' );
		}

		$from      = $this->sender_name( $transfer );
		$to        = $this->recipient_name( $transfer );
		$app_url   = $this->urlmanager->client_dashboard_url( 'apps', [ 'type' => $app->get_type(), 'app' => $app->get_id() ] )->url();
		$token     = (string) ( $payload['token'] ?? '' );
		$offer_url = '' !== $token ? $this->urlmanager->client_dashboard_url( 'transfers', [ 'transfer' => $token ] )->url() : '';

		/** @var list<array{0: list<array{email: string, name: string, user: User}>, 1: callable(array{email: string, name: string, user: User}): EmailTemplate}> $batches */
		$batches = match ( (string) ( $payload['event'] ?? '' ) ) {
			self::EVENT_REQUESTED => '' === $offer_url ? [] : [
				[ $this->recipient_side( $transfer ), $this->transfer_email( AppTransferOfferEmail::class, $transfer, $app, $from, $to, $offer_url ) ],
				[ $this->sender_side( $transfer ), $this->transfer_email( AppTransferRequestedEmail::class, $transfer, $app, $from, $to, $app_url ) ],
			],
			self::EVENT_ACCEPTED  => [
				[ $this->sender_side( $transfer ), $this->ownership_email( $app, $from, $to, false ) ],
				[ $this->recipient_side( $transfer ), $this->ownership_email( $app, $from, $to, true ) ],
			],
			self::EVENT_DECLINED  => [
				[ $this->sender_side( $transfer ), $this->transfer_email( AppTransferDeclinedEmail::class, $transfer, $app, $from, $to, $app_url ) ],
			],
			self::EVENT_CANCELLED => [
				[ $this->recipient_side( $transfer ), $this->transfer_email( AppTransferCancelledEmail::class, $transfer, $app, $from, $to, '' ) ],
			],
			self::EVENT_EXPIRED   => [
				[ $this->sender_side( $transfer ), $this->transfer_email( AppTransferExpiredEmail::class, $transfer, $app, $from, $to, $app_url ) ],
			],
			default               => [],
		};

		foreach ( $batches as [ $recipients, $build ] ) {
			foreach ( $recipients as $recipient ) {
				$message = $build( $recipient )->to_message();

				if ( null === $message ) {
					$skipped++;
					continue;
				}

				try {
					$this->mailer->send( $message );
					$sent++;
				} catch ( \Throwable ) {
					$skipped++;
				}
			}
		}

		return compact( 'sent', 'skipped' );
	}

	/*
	|---------
	| HELPERS
	|---------
	*/

	/**
	 * Builds an AppTransferEmail for one recipient.
	 *
	 * @param class-string<AppTransferEmail> $class
	 * @param AppTransfer                    $transfer
	 * @param AbstractHostedApp              $app
	 * @param string                         $from
	 * @param string                         $to
	 * @param string                         $url
	 * @return callable(array{email: string, name: string, user: User}): EmailTemplate
	 */
	private function transfer_email( string $class, AppTransfer $transfer, AbstractHostedApp $app, string $from, string $to, string $url ) : callable {
		return static function ( array $recipient ) use ( $class, $transfer, $app, $from, $to, $url ) : EmailTemplate {
			// The date as the recipient reads it.
			$expires = smliser_with_locale(
				smliser_user_locale( $recipient['user'] ),
				static fn () : string => \smliser_format_datetime( $transfer->expires_at ) . ' ' . \smliser_display_timezone()->getName()
			);

			return new $class( $app, $recipient['email'], $recipient['user'], $recipient['name'], $from, $to, $expires, $url );
		};
	}

	/**
	 * Builds an AppOwnershipChangedEmail for one recipient.
	 *
	 * @param AbstractHostedApp $app
	 * @param string            $from
	 * @param string            $to
	 * @param bool              $is_new_owner
	 * @return callable(array{email: string, name: string, user: User}): EmailTemplate
	 */
	private function ownership_email( AbstractHostedApp $app, string $from, string $to, bool $is_new_owner ) : callable {
		return static fn ( array $recipient ) : EmailTemplate => new AppOwnershipChangedEmail(
			$app,
			$recipient['email'],
			$recipient['name'],
			$from,
			$to,
			$is_new_owner,
			$recipient['user']
		);
	}

	/**
	 * The people of the offering owner.
	 *
	 * @param AppTransfer $transfer
	 * @return list<array{email: string, name: string, user: User}>
	 */
	private function sender_side( AppTransfer $transfer ) : array {
		$owner = $this->transfers->owner( $transfer->from_owner_id );

		return match ( true ) {
			null === $owner             => [],
			$owner->is_individual()     => $this->people( Owner::TYPE_INDIVIDUAL, $owner->get_subject_id() ),
			$owner->is_organization()   => $this->people( Owner::TYPE_ORGANIZATION, $owner->get_subject_id() ),
			default                     => [],
		};
	}

	/**
	 * The people of the recipient.
	 *
	 * @param AppTransfer $transfer
	 * @return list<array{email: string, name: string, user: User}>
	 */
	private function recipient_side( AppTransfer $transfer ) : array {
		return $this->people( $transfer->to_type, $transfer->to_subject_id );
	}

	/**
	 * A person, or an organization's administrators.
	 *
	 * @param string $type
	 * @param int    $subject_id
	 * @return list<array{email: string, name: string, user: User}>
	 */
	private function people( string $type, int $subject_id ) : array {
		$users = [];

		if ( Owner::TYPE_INDIVIDUAL === $type ) {
			$user  = $this->transfers->user( $subject_id );
			$users = null !== $user ? [ $user ] : [];
		} elseif ( Owner::TYPE_ORGANIZATION === $type ) {
			$organization = $this->transfers->organization( $subject_id );
			$users        = null !== $organization ? ContextServiceProvider::get_organization_admins( $organization ) : [];
		}

		$people = [];

		foreach ( $users as $user ) {
			$email = $user->get_email();

			if ( false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) && User::STATUS_ACTIVE === $user->get_status() ) {
				$people[ strtolower( $email ) ] = [ 'email' => $email, 'name' => $user->get_display_name(), 'user' => $user ];
			}
		}

		return array_values( $people );
	}

	/**
	 * @param AppTransfer $transfer
	 * @return string
	 */
	private function sender_name( AppTransfer $transfer ) : string {
		$owner = $this->transfers->owner( $transfer->from_owner_id );

		return null !== $owner && '' !== $owner->get_name() ? $owner->get_name() : smliser__( 'The previous owner' );
	}

	/**
	 * @param AppTransfer $transfer
	 * @return string
	 */
	private function recipient_name( AppTransfer $transfer ) : string {
		$subject = $transfer->is_for_individual()
			? $this->transfers->user( $transfer->to_subject_id )
			: $this->transfers->organization( $transfer->to_subject_id );

		return null !== $subject && '' !== $subject->get_display_name() ? $subject->get_display_name() : smliser__( 'The recipient' );
	}
}
