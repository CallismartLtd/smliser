<?php
/**
 * Email templates list page.
 *
 * Variables available from OptionsPage::email_template_options():
 *   $templates — array<string, array> from EmailTemplateRegistry::all()
 *
 * @package SmartLicenseServer\templates
 * @since   0.2.0
 * @var array<string, array<string, mixed>> $templates
 * @var SmartLicenseServer\Core\Request $request
 * @var \SmartLicenseServer\Admin\ContentHandlers\OptionsPage $page_handler
 * @var \SmartLicenseServer\Core\URLManager $urlmanager
 */

defined( 'SMLISER_ROOT' ) || exit;

$menu_args   = $page_handler->get_menu_args( $request );
$this->slot( 'admin.contents.options.email.templates.before-content', $data );
$current_url = smliser_get_current_url()->remove_query_param( 'message', 'provider' );

/**
 * Each template's group, by template key; the group class stays free of it.
 */
$group_map = [
	'license_issued'               => 'License',
	'license_activated'            => 'License',
	'license_deactivated'          => 'License',
	'license_expiry_reminder'      => 'License',
	'license_expired'              => 'License',
	'license_suspended'            => 'License',
	'license_renewed'              => 'License',
	'welcome'                      => 'Account',
	'password_reset'               => 'Account',
	'password_changed'             => 'Account',
	'organization_invite'          => 'Organization',
	'organization_member_removed'  => 'Organization',
	'app_published'                => 'Apps',
	'app_updated'                  => 'Apps',
	'new_app_version_notification' => 'Apps',
	'app_status_changed'           => 'Apps',
	'app_ownership_changed'        => 'Apps',
	'app_transfer_offer'           => 'Apps',
	'app_transfer_requested'       => 'Apps',
	'app_transfer_declined'        => 'Apps',
	'app_transfer_cancelled'       => 'Apps',
	'app_transfer_expired'         => 'Apps',
	'payment_received'             => 'Monetization',
	'payment_failed'               => 'Monetization',
	'subscription_cancelled'       => 'Monetization',
	'bulk_message'                 => 'Messaging',
	'test_email'                   => 'System',
	'system_alert'                 => 'System',
];

// Group: its translated label and its badge tone (.smliser-pill--<tone>).
$groups = [
	'License'      => [ smliser__( 'License' ), 'accent' ],
	'Account'      => [ smliser__( 'Account' ), 'success' ],
	'Organization' => [ smliser__( 'Organization' ), 'neutral' ],
	'Apps'         => [ smliser__( 'Apps' ), 'accent' ],
	'Monetization' => [ smliser__( 'Monetization' ), 'warning' ],
	'Messaging'    => [ smliser__( 'Messaging' ), 'warning' ],
	'System'       => [ smliser__( 'System' ), 'neutral' ],
];
?>

<div class="smliser-admin-page smliser-email-templates">
	<?php smliser_print_admin_content_header( $menu_args ); ?>

	<div class="smliser-page-intro">
		<div>
			<h1 class="smliser-page-title"><?php smliser_esc_html_e( 'Email templates' ); ?></h1>
			<p class="smliser-page-lead"><?php smliser_esc_html_e( 'The emails this site sends. Turn each one on or off, and open it to preview and customize it.' ); ?></p>
		</div>
	</div>

	<div class="smliser-template-filter" role="group" aria-label="<?php smliser_esc_attr_e( 'Filter by group' ); ?>">
		<button type="button" class="smliser-filter-btn smliser-filter-btn--active" data-group="all">
			<?php smliser_esc_html_e( 'All' ); ?> <span class="smliser-filter-count"><?php echo count( $templates ); ?></span>
		</button>
		<?php foreach ( $groups as $group => [ $label ] ) :
			$count = count( array_filter( array_keys( $templates ), static fn( $k ) => ( $group_map[ $k ] ?? 'System' ) === $group ) );

			if ( 0 === $count ) {
				continue;
			}
			?>
			<button type="button" class="smliser-filter-btn" data-group="<?php echo escAttr( $group ); ?>">
				<?php echo escHtml( $label ); ?> <span class="smliser-filter-count"><?php echo (int) $count; ?></span>
			</button>
		<?php endforeach; ?>
	</div>

	<div class="smliser-table-wrapper">
		<table class="smliser-table widefat" id="smliser-email-templates-table">
			<thead>
				<tr>
					<th class="smliser-email-templates-name"><?php smliser_esc_html_e( 'Template' ); ?></th>
					<th><?php smliser_esc_html_e( 'Description' ); ?></th>
					<th class="smliser-email-templates-status"><?php smliser_esc_html_e( 'Status' ); ?></th>
					<th class="smliser-email-templates-actions"><?php smliser_esc_html_e( 'Actions' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $templates as $key => $entry ) :
					$group           = $group_map[ $key ] ?? 'System';
					[ $label, $tone ] = $groups[ $group ] ?? $groups['System'];
					$detail_url      = $current_url
						->add_query_param( 'section', 'templates' )
						->add_query_param( 'template', $key );
					?>
					<tr data-group="<?php echo escAttr( $group ); ?>">
						<td>
							<strong class="smliser-email-templates-label"><?php echo escHtml( $entry['label'] ); ?></strong>
							<span class="smliser-pill smliser-pill--<?php echo escAttr( $tone ); ?>"><?php echo escHtml( $label ); ?></span>
							<?php if ( $entry['has_custom'] ) : ?>
								<span class="smliser-pill smliser-pill--accent"><?php smliser_esc_html_e( 'Custom' ); ?></span>
							<?php endif; ?>
						</td>

						<td class="smliser-email-templates-description"><?php echo escHtml( $entry['description'] ); ?></td>

						<td>
							<span class="smliser-pill smliser-pill--<?php echo $entry['is_enabled'] ? 'success' : 'neutral'; ?>" data-template-status>
								<?php echo $entry['is_enabled'] ? smliser_esc_html__( 'Enabled' ) : smliser_esc_html__( 'Disabled' ); ?>
							</span>
						</td>

						<td>
							<div class="smliser-email-templates-buttons">
								<button
									type="button"
									class="smliser-btn smliser-btn-sm smliser-template-toggle<?php echo $entry['is_enabled'] ? ' smliser-btn-danger' : ''; ?>"
									data-key="<?php echo escAttr( $key ); ?>"
									data-enabled="<?php echo $entry['is_enabled'] ? '1' : '0'; ?>"
									title="<?php echo $entry['is_enabled'] ? smliser_esc_attr__( 'Disable this template' ) : smliser_esc_attr__( 'Enable this template' ); ?>"
								>
									<i class="ti <?php echo $entry['is_enabled'] ? 'ti-eye-off' : 'ti-eye'; ?>"></i>
									<span><?php echo $entry['is_enabled'] ? smliser_esc_html__( 'Disable' ) : smliser_esc_html__( 'Enable' ); ?></span>
								</button>

								<a href="<?php echo escUrl( $detail_url->url() ); ?>" class="smliser-btn smliser-btn-sm" title="<?php smliser_esc_attr_e( 'Preview and configure this template' ); ?>">
									<i class="ti ti-settings"></i> <?php smliser_esc_html_e( 'Manage' ); ?>
								</a>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</div>
<?php $this->slot( 'admin.contents.options.email.templates.after-content', $data ); ?>
