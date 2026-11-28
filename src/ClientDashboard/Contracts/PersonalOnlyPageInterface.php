<?php
/**
 * Personal-only page interface file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\ClientDashboard\Contracts
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\ClientDashboard\Contracts;

/**
 * Marks a client dashboard page that exists in the personal context only.
 *
 * Such a page shows what the signed-in person holds as a buyer (their
 * licenses, their purchases). While they act for an organization it is
 * hidden from the menu and its URL redirects to the overview, which
 * offers to switch back (see ClientDashboard\ClientContext and
 * ClientDashboard\Page\Dispatcher). The page must also read the user
 * through ClientContext::personal_user(), so it shows nothing even when
 * reached another way.
 */
interface PersonalOnlyPageInterface extends ClientPageInterface {}
