<?php
/**
 * Admin accounts overview: figures that open the lists behind them, what
 * needs attention, the newest accounts and service account keys.
 *
 * Laid out like the admin app page (repository/view.php).
 *
 * @author Callistus Nwachukwu
 * @see \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage::dashboard()
 *
 * @var array<string, array<string, int>> $statuses Accounts per list tab (users, service-accounts, organizations, owners) and status.
 * @var array{no_key: int, never_used: int, stale: int} $keys Service account key health.
 * @var array{users: \SmartLicenseServer\Security\Actors\User[], service_accounts: \SmartLicenseServer\Security\Actors\ServiceAccount[]} $recent
 * @var array<string, int|bool> $integrity Orphan counts.
 * @var array<string, mixed> $usage Service account usage: total, ever_used, never_used, most_recent_use, oldest_use.
 * @var list<array{tone: string, icon: string, text: string, action: string, url: string}> $attention
 * @var int $members Organization memberships.
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 * @var \SmartLicenseServer\Core\AvatarManager $avatar_manager
 */

use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$url   = static fn ( string $tab, array $query = [] ) : string => $urlmanager->admin_accounts_page_url( $tab, $query )->url();
$this->slot( 'admin.contents.accounts.index.before-content', $data );
$total = static fn ( string $tab ) : int => array_sum( $statuses[ $tab ] ?? [] );
$other = static fn ( string $tab ) : int => $total( $tab ) - (int) ( $statuses[ $tab ]['active'] ?? 0 );

$status_labels = [
	'active'    => smliser__( 'Active' ),
	'suspended' => smliser__( 'Suspended' ),
	'disabled'  => smliser__( 'Disabled' ),
];

$status_tones = [
	'active'    => 'success',
	'suspended' => 'warning',
	'disabled'  => 'danger',
];

$sa_total  = $total( 'service-accounts' );
$sa_issued = max( 0, $sa_total - $keys['no_key'] );
$orphans   = (int) ( $integrity['orphaned_service_accounts'] ?? 0 ) + (int) ( $integrity['orphaned_owners'] ?? 0 ) + (int) ( $integrity['orphaned_members'] ?? 0 );

$groups = [
	'users'            => smliser__( 'Users' ),
	'service-accounts' => smliser__( 'Service Accounts' ),
	'organizations'    => smliser__( 'Organizations' ),
	'owners'           => smliser__( 'Resource Owners' ),
];

$kpis = [
	[
		'label' => smliser__( 'Users' ),
		'value' => $total( 'users' ),
		'url'   => $url( 'users' ),
		/* translators: %s: number of accounts. */
		'note'  => $other( 'users' ) > 0 ? sprintf( smliser_n( '%s suspended or disabled', '%s suspended or disabled', $other( 'users' ) ), Format::number( $other( 'users' ) ) ) : smliser__( 'All active' ),
	],
	[
		'label' => smliser__( 'Service Accounts' ),
		'value' => $sa_total,
		'url'   => $url( 'service-accounts' ),
		/* translators: %s: number of service accounts. */
		'note'  => $keys['no_key'] > 0 ? sprintf( smliser_n( '%s without an API key', '%s without an API key', $keys['no_key'] ), Format::number( $keys['no_key'] ) ) : smliser__( 'Every account has a key' ),
	],
	[
		'label' => smliser__( 'Organizations' ),
		'value' => $total( 'organizations' ),
		'url'   => $url( 'organizations' ),
		/* translators: %s: number of organization members. */
		'note'  => sprintf( smliser_n( '%s member', '%s members', $members ), Format::number( $members ) ),
	],
	[
		'label' => smliser__( 'Resource Owners' ),
		'value' => $total( 'owners' ),
		'url'   => $url( 'owners' ),
		'note'  => smliser__( 'Users and organizations that own apps' ),
	],
];
?>
<div class="smliser-admin-page smliser-app-overview smliser-accounts-overview">
	<?php $page_handler->print_header( $request ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon"><i class="ti ti-users" aria-hidden="true"></i></span>
			<div>
				<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Accounts' ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<?php if ( [] === $attention ) : ?>
						<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'Nothing needs attention' ); ?></span>
					<?php else : ?>
						<?php /* translators: %s: number of items. */ ?>
						<span class="smliser-pill smliser-pill--warning"><?php echo escHtml( sprintf( smliser_n( '%s item needs attention', '%s items need attention', count( $attention ) ), Format::number( count( $attention ) ) ) ); ?></span>
					<?php endif; ?>
					<span class="smliser-app-overview_muted"><?php smliser_esc_html_e( 'People, organizations and the service accounts that use the REST API.' ); ?></span>
				</p>
			</div>
		</div>
		<div class="smliser-app-overview_actions">
			<a class="smliser-btn smliser-btn-primary" href="<?php echo escUrl( $url( 'users', [ 'section' => 'add-new' ] ) ); ?>">
				<i class="ti ti-user-plus" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add user' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $url( 'service-accounts', [ 'section' => 'add-new' ] ) ); ?>">
				<i class="ti ti-robot" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add service account' ); ?>
			</a>
			<a class="smliser-btn smliser-btn-secondary" href="<?php echo escUrl( $url( 'organizations', [ 'section' => 'add-new' ] ) ); ?>">
				<i class="ti ti-building" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Add organization' ); ?>
			</a>
		</div>
	</header>

	<nav class="smliser-app-overview_kpis" aria-label="<?php smliser_esc_attr_e( 'Key figures' ); ?>">
		<?php foreach ( $kpis as $kpi ) : ?>
			<a class="smliser-app-overview_kpi smliser-accounts-overview_kpi" href="<?php echo escUrl( $kpi['url'] ); ?>">
				<span class="smliser-app-overview_kpi-label"><?php echo escHtml( $kpi['label'] ); ?></span>
				<strong class="smliser-app-overview_kpi-value"><?php echo escHtml( Format::number( $kpi['value'] ) ); ?></strong>
				<span class="smliser-app-overview_kpi-note"><?php echo escHtml( $kpi['note'] ); ?></span>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="smliser-app-overview_grid">
		<div class="smliser-app-overview_main">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-attention-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-attention-title"><?php smliser_esc_html_e( 'Needs attention' ); ?></h2>
				</header>

				<?php if ( [] === $attention ) : ?>
					<p class="smliser-app-overview_empty">
						<i class="ti ti-circle-check" aria-hidden="true"></i>
						<?php smliser_esc_html_e( 'Every account can sign in, every service account has a key in use, and no record points to a deleted account.' ); ?>
					</p>
				<?php else : ?>
					<ul class="smliser-accounts-attention" role="list">
						<?php foreach ( $attention as $item ) : ?>
							<li class="smliser-accounts-attention_item is-<?php echo escAttr( $item['tone'] ); ?>">
								<i class="<?php echo escAttr( $item['icon'] ); ?>" aria-hidden="true"></i>
								<span class="smliser-accounts-attention_text"><?php echo escHtml( $item['text'] ); ?></span>
								<a class="smliser-btn smliser-btn-secondary smliser-btn-sm" href="<?php echo escUrl( $item['url'] ); ?>"><?php echo escHtml( $item['action'] ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-recent-sa-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-recent-sa-title"><?php smliser_esc_html_e( 'Newest service accounts' ); ?></h2>
					<span class="smliser-app-overview_panel-links">
						<a href="<?php echo escUrl( $url( 'service-accounts' ) ); ?>"><?php smliser_esc_html_e( 'View all' ); ?></a>
					</span>
				</header>

				<?php if ( [] === $recent['service_accounts'] ) : ?>
					<p class="smliser-app-overview_empty">
						<?php smliser_esc_html_e( 'No service accounts yet. Add one to let an app or a server use the REST API.' ); ?>
						<a href="<?php echo escUrl( $url( 'service-accounts', [ 'section' => 'add-new' ] ) ); ?>"><?php smliser_esc_html_e( 'Add service account' ); ?></a>
					</p>
				<?php else : ?>
					<div class="smliser-accounts-table_scroll">
						<table class="smliser-app-overview_table smliser-accounts-table">
							<thead>
								<tr>
									<th scope="col"><?php smliser_esc_html_e( 'Name' ); ?></th>
									<th scope="col"><?php smliser_esc_html_e( 'API key' ); ?></th>
									<th scope="col"><?php smliser_esc_html_e( 'Last used' ); ?></th>
									<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $recent['service_accounts'] as $sa ) : ?>
									<?php $owner = $sa->get_owner(); ?>
									<tr>
										<td class="smliser-accounts-table_name">
											<div class="smliser-accounts-table_who">
												<img src="<?php echo escUrl( $avatar_manager->url( $sa->get_unique_identifier(), $sa->get_type() )->url() ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
												<span>
													<a href="<?php echo escUrl( $url( 'service-accounts', [ 'section' => 'edit', 'id' => $sa->get_id() ] ) ); ?>"><strong><?php echo escHtml( $sa->get_display_name() ); ?></strong></a>
													<small><?php echo escHtml( $owner ? $owner->get_name() : smliser__( 'Owner missing' ) ); ?></small>
												</span>
											</div>
										</td>
										<td data-label="<?php smliser_esc_attr_e( 'API key' ); ?>">
											<?php if ( $sa->has_api_key() ) : ?>
												<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'Issued' ); ?></span>
											<?php else : ?>
												<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Revoked' ); ?></span>
											<?php endif; ?>
										</td>
										<td data-label="<?php smliser_esc_attr_e( 'Last used' ); ?>">
											<?php echo escHtml( smliser_format_datetime( $sa->get_last_used_at(), null, smliser__( 'Never' ) ) ); ?>
										</td>
										<td class="smliser-accounts-table_actions">
											<button type="button" class="smliser-btn smliser-btn-ghost smliser-btn-sm smliser-sa-key-action" data-id="<?php echo escAttr( (string) $sa->get_id() ); ?>" data-key-action="regenerate" data-name="<?php echo escAttr( $sa->get_display_name() ); ?>">
												<i class="ti ti-refresh" aria-hidden="true"></i> <?php echo escHtml( $sa->has_api_key() ? smliser__( 'Regenerate key' ) : smliser__( 'Issue key' ) ); ?>
											</button>
											<?php if ( $sa->has_api_key() ) : ?>
												<button type="button" class="smliser-btn smliser-btn-danger smliser-btn-sm smliser-sa-key-action" data-id="<?php echo escAttr( (string) $sa->get_id() ); ?>" data-key-action="revoke" data-name="<?php echo escAttr( $sa->get_display_name() ); ?>">
													<i class="ti ti-key-off" aria-hidden="true"></i>
													<?php /* translators: %s: service account name. */ ?>
													<span class="screen-reader-text"><?php echo escHtml( sprintf( smliser__( 'Revoke the key of %s' ), $sa->get_display_name() ) ); ?></span>
												</button>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-recent-users-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-recent-users-title"><?php smliser_esc_html_e( 'Newest users' ); ?></h2>
					<span class="smliser-app-overview_panel-links">
						<a href="<?php echo escUrl( $url( 'users' ) ); ?>"><?php smliser_esc_html_e( 'View all' ); ?></a>
					</span>
				</header>

				<?php if ( [] === $recent['users'] ) : ?>
					<p class="smliser-app-overview_empty"><?php smliser_esc_html_e( 'No users yet.' ); ?></p>
				<?php else : ?>
					<div class="smliser-accounts-table_scroll">
						<table class="smliser-app-overview_table smliser-accounts-table">
							<thead>
								<tr>
									<th scope="col"><?php smliser_esc_html_e( 'Name' ); ?></th>
									<th scope="col"><?php smliser_esc_html_e( 'Status' ); ?></th>
									<th scope="col"><?php smliser_esc_html_e( 'Created' ); ?></th>
									<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $recent['users'] as $user ) : ?>
									<?php $status = $user->get_status(); ?>
									<tr>
										<td class="smliser-accounts-table_name">
											<div class="smliser-accounts-table_who">
												<img src="<?php echo escUrl( $avatar_manager->url( $user->get_unique_identifier(), $user->get_type() )->url() ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
												<span>
													<a href="<?php echo escUrl( $url( 'users', [ 'section' => 'edit', 'id' => $user->get_id() ] ) ); ?>"><strong><?php echo escHtml( $user->get_display_name() ); ?></strong></a>
													<small><?php echo escHtml( $user->get_email() ); ?></small>
												</span>
											</div>
										</td>
										<td data-label="<?php smliser_esc_attr_e( 'Status' ); ?>">
											<span class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $status ] ?? 'accent' ); ?>"><?php echo escHtml( $status_labels[ $status ] ?? ucfirst( $status ) ); ?></span>
										</td>
										<td data-label="<?php smliser_esc_attr_e( 'Created' ); ?>">
											<?php echo escHtml( smliser_format_datetime( $user->get_created_at(), null, '—' ) ); ?>
										</td>
										<td class="smliser-accounts-table_actions">
											<a class="smliser-btn smliser-btn-secondary smliser-btn-sm" href="<?php echo escUrl( $url( 'users', [ 'section' => 'edit', 'id' => $user->get_id() ] ) ); ?>">
												<i class="ti ti-pencil" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Edit' ); ?>
											</a>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<aside class="smliser-app-overview_aside">
			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-keys-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-keys-title"><?php smliser_esc_html_e( 'Service account keys' ); ?></h2>
				</header>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Keys issued' ); ?></dt>
						<dd><?php echo escHtml( Format::number( $sa_issued ) ); ?></dd>
					</div>
					<div>
						<dt><a href="<?php echo escUrl( $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_NONE ] ) ); ?>"><?php smliser_esc_html_e( 'Revoked or missing' ); ?></a></dt>
						<dd><?php echo escHtml( Format::number( $keys['no_key'] ) ); ?></dd>
					</div>
					<div>
						<dt><a href="<?php echo escUrl( $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_UNUSED ] ) ); ?>"><?php smliser_esc_html_e( 'Never used' ); ?></a></dt>
						<dd><?php echo escHtml( Format::number( $keys['never_used'] ) ); ?></dd>
					</div>
					<div>
						<?php /* translators: %d: number of days. */ ?>
						<dt><a href="<?php echo escUrl( $url( 'service-accounts', [ 'key' => ServiceAccount::KEY_FILTER_STALE ] ) ); ?>"><?php echo escHtml( sprintf( smliser_n( 'Unused for %d day', 'Unused for %d days', ServiceAccount::STALE_DAYS ), ServiceAccount::STALE_DAYS ) ); ?></a></dt>
						<dd><?php echo escHtml( Format::number( $keys['stale'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Last API sign-in' ); ?></dt>
						<dd><?php echo escHtml( smliser_format_datetime( $usage['most_recent_use'] ?? null, null, smliser__( 'Never' ) ) ); ?></dd>
					</div>
				</dl>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-status-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-status-title"><?php smliser_esc_html_e( 'Accounts by status' ); ?></h2>
				</header>

				<dl class="smliser-app-overview_facts">
					<?php foreach ( $groups as $tab => $label ) : ?>
						<div>
							<dt><a href="<?php echo escUrl( $url( $tab ) ); ?>"><?php echo escHtml( $label ); ?></a></dt>
							<dd class="smliser-accounts-overview_statuses">
								<?php foreach ( array_filter( $statuses[ $tab ] ?? [] ) as $status => $count ) : ?>
									<a class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $status ] ?? 'accent' ); ?>" href="<?php echo escUrl( $url( $tab, [ 'status' => $status ] ) ); ?>">
										<?php echo escHtml( ( $status_labels[ $status ] ?? ucfirst( $status ) ) . ' ' . Format::number( $count ) ); ?>
									</a>
								<?php endforeach; ?>
								<?php if ( 0 === $total( $tab ) ) : ?>
									<span class="smliser-app-overview_muted">—</span>
								<?php endif; ?>
							</dd>
						</div>
					<?php endforeach; ?>
				</dl>
			</section>

			<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-integrity-title">
				<header class="smliser-app-overview_panel-head">
					<h2 id="accounts-integrity-title"><?php smliser_esc_html_e( 'Data integrity' ); ?></h2>
					<?php if ( 0 === $orphans ) : ?>
						<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'No problems' ); ?></span>
					<?php else : ?>
						<span class="smliser-pill smliser-pill--danger"><?php smliser_esc_html_e( 'Needs fixing' ); ?></span>
					<?php endif; ?>
				</header>

				<dl class="smliser-app-overview_facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Service accounts without an owner' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) ( $integrity['orphaned_service_accounts'] ?? 0 ) ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Owners of deleted accounts' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) ( $integrity['orphaned_owners'] ?? 0 ) ) ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Members who were deleted' ); ?></dt>
						<dd><?php echo escHtml( Format::number( (int) ( $integrity['orphaned_members'] ?? 0 ) ) ); ?></dd>
					</div>
				</dl>
			</section>
		</aside>
	</div>
</div>
<?php $this->slot( 'admin.contents.accounts.index.after-content', $data ); ?>
