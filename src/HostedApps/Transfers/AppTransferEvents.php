<?php
/**
 * App transfer events interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\HostedApps\Transfers
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\HostedApps\Transfers;

use SmartLicenseServer\HostedApps\AbstractHostedApp;

/**
 * What happens around an offer once AppTransferService has changed it:
 * emails, the security log, caches. Called after the change is stored.
 *
 * AppTransferNotifications is the real one.
 */
interface AppTransferEvents {

	/**
	 * An offer was made.
	 *
	 * @param AppTransfer $transfer
	 * @param string      $token The token for the recipient's link; nowhere else.
	 * @return void
	 */
	public function requested( AppTransfer $transfer, string $token ) : void;

	/**
	 * The recipient accepted: the app has its new owner.
	 *
	 * @param AppTransfer       $transfer
	 * @param AbstractHostedApp $app
	 * @param int               $new_owner_id
	 * @param string|null       $new_role The person's new own role; null when unchanged.
	 * @return void
	 */
	public function accepted( AppTransfer $transfer, AbstractHostedApp $app, int $new_owner_id, ?string $new_role ) : void;

	/**
	 * The recipient declined.
	 *
	 * @param AppTransfer $transfer
	 * @return void
	 */
	public function declined( AppTransfer $transfer ) : void;

	/**
	 * The sender cancelled, or the offer could no longer be carried out.
	 *
	 * @param AppTransfer $transfer
	 * @param string      $reason "sender" when the sender cancelled; "app_changed" when the app
	 *                            was deleted or given to another owner meanwhile.
	 * @return void
	 */
	public function cancelled( AppTransfer $transfer, string $reason ) : void;

	/**
	 * Nobody answered in time.
	 *
	 * @param AppTransfer $transfer
	 * @return void
	 */
	public function expired( AppTransfer $transfer ) : void;
}
