<?php
/**
 * Admin accounts list: users, organizations, resource owners or service
 * accounts, searched, filtered by status and paged.
 *
 * Laid out like the admin license log (license/logs.php).
 *
 * @author Callistus Nwachukwu
 * @see \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage::render_list()
 *
 * @var string $kind One of user, organization, owner, service_account.
 * @var array{items: array, pagination: array{page: int, limit: int, total: int, total_pages: int}} $result
 * @var array{search: string, status: string, limit: int, key: string} $filters
 * @var array<string, int> $status_counts Accounts per status.
 * @var \SmartLicenseServer\Core\URL $base_url
 * @var \SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\AccessControlPage $page_handler
 * @var \SmartLicenseServer\Core\AvatarManager $avatar_manager
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

use SmartLicenseServer\Admin\ContentHandlers\AccessControlPage;
use SmartLicenseServer\Security\Actors\ServiceAccount;
use SmartLicenseServer\Security\Owner;
use SmartLicenseServer\Utils\Format;

defined( 'SMLISER_ROOT' ) || exit;

$items    = $result['items'];
$this->slot( 'admin.contents.accounts.principals.before-content', $data );
$total    = (int) $result['pagination']['total'];
$filtered = '' !== $filters['search'] || '' !== $filters['status'] || '' !== $filters['key'];

$screen = match ( $kind ) {
	'user' => [
		'title'       => smliser__( 'Users' ),
		'icon'        => 'ti ti-user',
		'add'         => smliser__( 'Add user' ),
		'description' => smliser__( 'People who can sign in to the dashboards.' ),
		'empty'       => smliser__( 'No users yet.' ),
		'search'      => smliser__( 'Name or email address' ),
	],
	'organization' => [
		'title'       => smliser__( 'Organizations' ),
		'icon'        => 'ti ti-users-group',
		'add'         => smliser__( 'Add organization' ),
		'description' => smliser__( 'An organization is an account that represents a group, business, or other entity under which users, service accounts, resources, and access policies can be managed collectively.' ),
		'empty'       => smliser__( 'No organizations yet.' ),
		'search'      => smliser__( 'Name or slug' ),
	],
	'owner' => [
		'title'       => smliser__( 'Resource Owners' ),
		'icon'        => 'ti ti-source-code',
		'add'         => smliser__( 'Add owner' ),
		'description' => smliser__( 'Resource owners are individual users or organizations that own or host resources in this repository.' ),
		'empty'       => smliser__( 'No resource owners yet.' ),
		'search'      => smliser__( 'Name or type' ),
	],
	'service_account' => [
		'title'       => smliser__( 'Service Accounts' ),
		'icon'        => 'ti ti-robot',
		'add'         => smliser__( 'Add service account' ),
		'description' => smliser__( 'A service account is a non-human account used by software, an application, server, or automated process to authenticate and access resources.' ),
		'empty'       => smliser__( 'No service accounts yet.' ),
		'search'      => smliser__( 'Name or identifier' ),
	],
};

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

$key_labels = [
	ServiceAccount::KEY_FILTER_NONE   => smliser__( 'No API key' ),
	ServiceAccount::KEY_FILTER_UNUSED => smliser__( 'Key never used' ),
	/* translators: %d: number of days. */
	ServiceAccount::KEY_FILTER_STALE  => sprintf( smliser_n( 'Key unused for %d day', 'Key unused for %d days', ServiceAccount::STALE_DAYS ), ServiceAccount::STALE_DAYS ),
];

/**
 * The list's URL with the current filters, changed by $changes. Empty values
 * and the default page size are left out; any change but paging starts at page 1.
 *
 * @param array<string, int|string> $changes
 * @return string
 */
$link = static function ( array $changes = [] ) use ( $filters, $base_url ) : string {
	$query = [];

	foreach ( array_merge( $filters, $changes ) as $name => $value ) {
		if ( '' === $value || ( 'limit' === $name && 25 === $value ) ) {
			continue;
		}

		$query[ $name ] = $value;
	}

	return $base_url->add_query_params( $query )->url();
};

$edit_url = static fn ( int $id ) : string => $base_url->add_query_params( [ 'section' => 'edit', 'id' => $id ] )->url();

/* translators: %s: number of accounts. */
$found = sprintf( smliser_n( '%s account', '%s accounts', $total ), Format::number( $total ) );
?>
<div class="smliser-admin-page smliser-app-overview smliser-accounts-list">
	<?php $page_handler->print_header( $request ); ?>

	<header class="smliser-app-overview_head">
		<div class="smliser-app-overview_identity">
			<span class="smliser-app-overview_icon"><i class="<?php echo escAttr( $screen['icon'] ); ?>" aria-hidden="true"></i></span>
			<div>
				<h1 class="smliser-page-title"><?php echo escHtml( $screen['title'] ); ?></h1>
				<p class="smliser-app-overview_subtitle">
					<span class="smliser-pill"><?php echo escHtml( $found ); ?></span>
					<span class="smliser-app-overview_muted"><?php echo escHtml( $screen['description'] ); ?></span>
				</p>
			</div>
		</div>
		<div class="smliser-app-overview_actions">
			<a class="smliser-btn smliser-btn-primary" href="<?php echo escUrl( $base_url->add_query_param( 'section', 'add-new' )->url() ); ?>">
				<i class="ti ti-plus" aria-hidden="true"></i> <?php echo escHtml( $screen['add'] ); ?>
			</a>
		</div>
	</header>

	<?php if ( $message = $request->get( 'message' ) ) : ?>
		<div class="notice notice-info is-dismissible"><p><?php echo escHtml( (string) $message ); ?></p></div>
	<?php endif; ?>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-filters-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="accounts-filters-title"><?php smliser_esc_html_e( 'Filters' ); ?></h2>
			<?php if ( $filtered ) : ?>
				<span class="smliser-app-overview_panel-links">
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				</span>
			<?php endif; ?>
		</header>

		<form class="smliser-log-filters" method="get" action="<?php echo escUrl( $base_url->url() ); ?>" role="search">
			<?php if ( '' !== $filters['key'] ) : ?>
				<input type="hidden" name="key" value="<?php echo escAttr( $filters['key'] ); ?>">
			<?php endif; ?>
			<label class="smliser-log-filters_field smliser-log-filters_field--wide">
				<span><?php smliser_esc_html_e( 'Search' ); ?></span>
				<input type="search" name="search" value="<?php echo escAttr( $filters['search'] ); ?>" maxlength="200" placeholder="<?php echo escAttr( $screen['search'] ); ?>">
			</label>
			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Status' ); ?></span>
				<select name="status">
					<option value=""><?php smliser_esc_html_e( 'All statuses' ); ?></option>
					<?php foreach ( $status_counts as $value => $count ) : ?>
						<option value="<?php echo escAttr( $value ); ?>" <?php echo $value === $filters['status'] ? 'selected' : ''; ?>>
							<?php echo escHtml( $status_labels[ $value ] ?? ucfirst( $value ) ); ?> (<?php echo escHtml( Format::number( $count ) ); ?>)
						</option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="smliser-log-filters_field">
				<span><?php smliser_esc_html_e( 'Per page' ); ?></span>
				<select name="limit">
					<?php foreach ( AccessControlPage::LIST_LIMITS as $limit ) : ?>
						<option value="<?php echo escAttr( (string) $limit ); ?>" <?php echo $limit === $filters['limit'] ? 'selected' : ''; ?>><?php echo escHtml( Format::number( $limit ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<div class="smliser-log-filters_submit">
				<button type="submit" class="smliser-btn smliser-btn-primary"><i class="ti ti-filter" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Apply' ); ?></button>
			</div>
		</form>

		<nav class="smliser-template-filter smliser-log-filters_events" aria-label="<?php smliser_esc_attr_e( 'Filter by status' ); ?>">
			<?php $all_active = '' === $filters['status'] && '' === $filters['key']; ?>
			<a class="smliser-filter-btn<?php echo $all_active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'status' => '', 'key' => '' ] ) ); ?>"<?php echo $all_active ? ' aria-current="page"' : ''; ?>>
				<?php smliser_esc_html_e( 'All' ); ?>
				<span class="smliser-filter-count"><?php echo escHtml( Format::number( array_sum( $status_counts ) ) ); ?></span>
			</a>
			<?php foreach ( $status_counts as $value => $count ) : ?>
				<?php $active = $value === $filters['status']; ?>
				<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'status' => $value ] ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
					<?php echo escHtml( $status_labels[ $value ] ?? ucfirst( $value ) ); ?>
					<span class="smliser-filter-count"><?php echo escHtml( Format::number( $count ) ); ?></span>
				</a>
			<?php endforeach; ?>
			<?php if ( 'service_account' === $kind ) : ?>
				<?php foreach ( $key_labels as $value => $label ) : ?>
					<?php $active = $value === $filters['key']; ?>
					<a class="smliser-filter-btn<?php echo $active ? ' smliser-filter-btn--active' : ''; ?>" href="<?php echo escUrl( $link( [ 'key' => $active ? '' : $value ] ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
						<?php echo escHtml( $label ); ?>
					</a>
				<?php endforeach; ?>
			<?php endif; ?>
		</nav>
	</section>

	<section class="smliser-panel smliser-app-overview_panel" aria-labelledby="accounts-list-title">
		<header class="smliser-app-overview_panel-head">
			<h2 id="accounts-list-title"><?php echo escHtml( $screen['title'] ); ?></h2>
			<span class="smliser-app-overview_muted"><?php echo escHtml( $found ); ?></span>
		</header>

		<?php if ( [] === $items ) : ?>
			<p class="smliser-app-overview_empty">
				<?php if ( $filtered ) : ?>
					<?php smliser_esc_html_e( 'No accounts match these filters.' ); ?>
					<a href="<?php echo escUrl( $base_url->url() ); ?>"><?php smliser_esc_html_e( 'Clear filters' ); ?></a>
				<?php else : ?>
					<?php echo escHtml( $screen['empty'] ); ?>
					<a href="<?php echo escUrl( $base_url->add_query_param( 'section', 'add-new' )->url() ); ?>"><?php echo escHtml( $screen['add'] ); ?></a>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<div class="smliser-accounts-table_scroll">
				<table class="smliser-app-overview_table smliser-accounts-table">
					<thead>
						<tr>
							<th scope="col"><?php smliser_esc_html_e( 'Name' ); ?></th>
							<?php if ( 'service_account' === $kind ) : ?>
								<th scope="col"><?php smliser_esc_html_e( 'Owner' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'API key' ); ?></th>
								<th scope="col"><?php smliser_esc_html_e( 'Last used' ); ?></th>
							<?php elseif ( 'owner' === $kind ) : ?>
								<th scope="col"><?php smliser_esc_html_e( 'Type' ); ?></th>
							<?php endif; ?>
							<th scope="col"><?php smliser_esc_html_e( 'Status' ); ?></th>
							<?php if ( 'service_account' !== $kind ) : ?>
							<th scope="col"><?php smliser_esc_html_e( 'Created' ); ?></th>
						<?php endif; ?>
							<th scope="col"><span class="screen-reader-text"><?php smliser_esc_html_e( 'Actions' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $entity ) : ?>
							<?php
							$entity_id   = (int) $entity->get_id();
							$is_owner    = $entity instanceof Owner;
							$name        = $is_owner ? $entity->get_name() : $entity->get_display_name();
							$status      = (string) $entity->get_status();
							$entity_type = $is_owner ? 'owner' : $entity->get_type();
							$detail      = match ( $kind ) {
								'user'            => $entity->get_email(),
								'organization'    => $entity->get_slug(),
								'service_account' => $entity->get_identifier(),
								default           => '',
							};
							?>
							<tr>
								<td class="smliser-accounts-table_name">
									<div class="smliser-accounts-table_who">
										<?php if ( ! $is_owner ) : ?>
											<img src="<?php echo escUrl( $avatar_manager->url( $entity->get_unique_identifier(), $entity->get_type() )->url() ); ?>" alt="" width="36" height="36" loading="lazy" decoding="async">
										<?php else : ?>
											<span class="smliser-accounts-table_avatar" aria-hidden="true"><i class="ti <?php echo Owner::TYPE_ORGANIZATION === $entity->get_type() ? 'ti-building' : 'ti-user'; ?>"></i></span>
										<?php endif; ?>
										<span>
											<a href="<?php echo escUrl( $edit_url( $entity_id ) ); ?>"><strong><?php echo escHtml( '' !== $name ? $name : sprintf( '#%d', $entity_id ) ); ?></strong></a>
											<?php if ( '' !== $detail ) : ?>
												<small><?php echo escHtml( $detail ); ?></small>
											<?php endif; ?>
										</span>
									</div>
								</td>
								<?php if ( 'service_account' === $kind ) : ?>
									<?php $owner = $entity->get_owner(); ?>
									<td data-label="<?php smliser_esc_attr_e( 'Owner' ); ?>">
										<?php if ( $owner ) : ?>
											<a href="<?php echo escUrl( $urlmanager->admin_accounts_page_url( 'owners', [ 'section' => 'edit', 'id' => $owner->get_id() ] )->url() ); ?>"><?php echo escHtml( $owner->get_name() ); ?></a>
										<?php else : ?>
											<span class="smliser-pill smliser-pill--danger"><?php smliser_esc_html_e( 'Owner missing' ); ?></span>
										<?php endif; ?>
									</td>
									<td data-label="<?php smliser_esc_attr_e( 'API key' ); ?>">
										<?php if ( $entity->has_api_key() ) : ?>
											<span class="smliser-pill smliser-pill--success"><?php smliser_esc_html_e( 'Issued' ); ?></span>
										<?php else : ?>
											<span class="smliser-pill smliser-pill--warning"><?php smliser_esc_html_e( 'Revoked' ); ?></span>
										<?php endif; ?>
									</td>
									<td data-label="<?php smliser_esc_attr_e( 'Last used' ); ?>">
										<?php echo escHtml( smliser_format_datetime( $entity->get_last_used_at(), null, smliser__( 'Never' ) ) ); ?>
									</td>
								<?php elseif ( 'owner' === $kind ) : ?>
									<td data-label="<?php smliser_esc_attr_e( 'Type' ); ?>">
										<?php echo escHtml( Owner::TYPE_ORGANIZATION === $entity->get_type() ? smliser__( 'Organization' ) : smliser__( 'Individual' ) ); ?>
									</td>
								<?php endif; ?>
								<td data-label="<?php smliser_esc_attr_e( 'Status' ); ?>">
									<span class="smliser-pill smliser-pill--<?php echo escAttr( $status_tones[ $status ] ?? 'accent' ); ?>"><?php echo escHtml( $status_labels[ $status ] ?? ucfirst( $status ) ); ?></span>
								</td>
								<?php if ( 'service_account' !== $kind ) : ?>
									<td data-label="<?php smliser_esc_attr_e( 'Created' ); ?>">
										<?php echo escHtml( smliser_format_datetime( $entity->get_created_at(), null, '—' ) ); ?>
									</td>
								<?php endif; ?>
								<td class="smliser-accounts-table_actions">
									<a class="smliser-btn smliser-btn-secondary smliser-btn-sm" href="<?php echo escUrl( $edit_url( $entity_id ) ); ?>">
										<i class="ti ti-pencil" aria-hidden="true"></i> <?php smliser_esc_html_e( 'Edit' ); ?>
									</a>
									<?php if ( 'service_account' === $kind ) : ?>
										<?php $key_label = $entity->has_api_key() ? smliser__( 'Regenerate key' ) : smliser__( 'Issue key' ); ?>
									<button type="button" class="smliser-btn smliser-btn-secondary smliser-btn-sm smliser-sa-key-action" title="<?php echo escAttr( $key_label ); ?>" data-id="<?php echo escAttr( (string) $entity_id ); ?>" data-key-action="regenerate" data-name="<?php echo escAttr( $name ); ?>">
											<i class="ti ti-key" aria-hidden="true"></i>
										<span class="screen-reader-text"><?php echo escHtml( $key_label ); ?></span>
										</button>
									<?php endif; ?>
									<?php /* translators: %s: account name. */ ?>
								<button type="button" class="smliser-btn smliser-btn-danger smliser-btn-sm smliser-delete-entity" title="<?php echo escAttr( sprintf( smliser__( 'Delete %s' ), $name ) ); ?>" data-args="<?php echo escAttr( smliser_json_encode_attr( [ 'id' => $entity_id, 'entity_type' => $entity_type ] ) ); ?>">
										<i class="ti ti-trash" aria-hidden="true"></i>
										<?php /* translators: %s: account name. */ ?>
										<span class="screen-reader-text"><?php echo escHtml( sprintf( smliser__( 'Delete %s' ), $name ) ); ?></span>
									</button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php smliser_render_pagination( $result['pagination'], $link( [] ) ); ?>
		<?php endif; ?>
	</section>
</div>
<?php $this->slot( 'admin.contents.accounts.principals.after-content', $data ); ?>
