<?php
/**
 * One license of the current owner's apps: its terms, its sites and its activity.
 *
 * @author Callistus Nwachukwu
 * @var array{id: int, licensee: string, email: string, app: string, tier: string, status: string,
 *     status_label: string, sites: string, expires: string, url: string, partial_key: string,
 *     starts: string, created: string} $license
 * @var list<array{host: string, origin: string, activated: string}> $sites
 * @var list<array{event: string, website: string, comment: string, ip_address: string, date: string}> $history
 * @var array{page: int, total_pages: int, total: int, previous_url: string, next_url: string} $history_pagination
 * @var array{free_site: bool, reactivate: bool, suspend: bool, unsuspend: bool, revoke: bool, edit: bool, delete: bool} $can
 * @var array{licensee_fullname: string, licensee_email: string, max_allowed_domains: string,
 *     start_date: string, end_date: string, features: string} $form
 * @var array<string, string> $actions
 * @var string $list_url
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.app-license.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

$tones = [
	'active'      => 'success',
	'lifetime'    => 'success',
	'expired'     => 'failure',
	'revoked'     => 'failure',
	'suspended'   => 'failure',
	'deactivated' => 'failure',
];

$status_form = function ( string $action, string $label, string $question = '' ) use ( $license, $actions ) : void {
	?>
	<form method="post" action="<?php echo escUrl( $actions['status'] ); ?>" data-smliser-form
		<?php if ( '' !== $question ) : ?>data-confirm="<?php echo escAttr( $question ); ?>" data-confirm-label="<?php echo escAttr( $label ); ?>" data-confirm-danger<?php endif; ?>>
		<input type="hidden" name="license_id" value="<?php echo escAttr( (string) $license['id'] ); ?>">
		<input type="hidden" name="license_action" value="<?php echo escAttr( $action ); ?>">
		<div class="notice" data-smliser-form-message hidden></div>
		<button type="submit" class="btn btn-small"><?php echo escHtml( $label ); ?></button>
	</form>
	<?php
};
?>
<div class="record">
	<div class="record-head">
		<div>
			<h3><?php echo escHtml( '' !== $license['licensee'] ? $license['licensee'] : $license['email'] ); ?></h3>
			<span class="muted"><?php echo escHtml( $license['email'] ); ?></span>
		</div>
		<span class="badge" data-tone="<?php echo escAttr( $tones[ $license['status'] ] ?? 'neutral' ); ?>"><?php echo escHtml( $license['status_label'] ); ?></span>
	</div>

	<dl class="record-facts">
		<div>
			<dt><?php smliser_esc_html_e( 'App' ); ?></dt>
			<dd><?php echo escHtml( $license['app'] ); ?></dd>
		</div>
		<div>
			<dt><?php smliser_esc_html_e( 'Tier' ); ?></dt>
			<dd><?php echo escHtml( '' !== $license['tier'] ? $license['tier'] : '—' ); ?></dd>
		</div>
		<div>
			<dt><?php smliser_esc_html_e( 'License key' ); ?></dt>
			<dd><code><?php echo escHtml( $license['partial_key'] ); ?></code></dd>
		</div>
		<div>
			<dt><?php smliser_esc_html_e( 'Sites' ); ?></dt>
			<dd><?php echo escHtml( $license['sites'] ); ?></dd>
		</div>
		<div>
			<dt><?php smliser_esc_html_e( 'Starts' ); ?></dt>
			<dd><?php echo escHtml( '' !== $license['starts'] ? $license['starts'] : '—' ); ?></dd>
		</div>
		<div>
			<dt><?php smliser_esc_html_e( 'Expires' ); ?></dt>
			<dd><?php echo escHtml( $license['expires'] ); ?></dd>
		</div>
	</dl>

	<div class="record-actions">
		<a class="btn btn-small" href="<?php echo escUrl( $list_url ); ?>">
			<i class="ti ti-arrow-left" aria-hidden="true"></i>
			<span><?php smliser_esc_html_e( 'App licenses' ); ?></span>
		</a>
	</div>
</div>

<?php if ( 'deactivated' === $license['status'] ) : ?>
	<div class="notice" data-state="error" role="status"><?php smliser_esc_html_e( 'The license holder deactivated this license. It works again only once you reactivate it.' ); ?></div>
<?php endif; ?>

<section class="dash-section" aria-labelledby="sites-title">
	<h2 id="sites-title"><?php smliser_esc_html_e( 'Activated sites' ); ?></h2>
	<?php if ( $can['free_site'] ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'Free a site to let the license be activated somewhere else. The site loses its download access at once.' ); ?></p>
	<?php endif; ?>

	<?php if ( [] === $sites ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'The license is not activated on any site.' ); ?></p>
	<?php else : ?>
		<ul class="records">
			<?php foreach ( $sites as $site ) : ?>
				<li class="record record-compact">
					<div class="record-head">
						<div>
							<h3><?php echo escHtml( $site['host'] ); ?></h3>
							<?php if ( '' !== $site['activated'] ) : ?>
								<?php /* translators: %s: the date the site was activated. */ ?>
								<span class="muted"><?php echo escHtml( sprintf( smliser__( 'Activated %s' ), $site['activated'] ) ); ?></span>
							<?php endif; ?>
						</div>
						<?php if ( $can['free_site'] ) : ?>
							<div class="record-actions">
								<?php /* translators: %s: the site's domain. */ ?>
								<form method="post" action="<?php echo escUrl( $actions['free_site'] ); ?>" data-smliser-form
									data-confirm="<?php echo escAttr( sprintf( smliser__( 'Free %s? It can no longer use this license or download the app, until the license is activated on it again.' ), $site['host'] ) ); ?>"
									data-confirm-label="<?php smliser_esc_attr_e( 'Free site' ); ?>" data-confirm-danger>
									<input type="hidden" name="license_id" value="<?php echo escAttr( (string) $license['id'] ); ?>">
									<input type="hidden" name="domain" value="<?php echo escAttr( $site['host'] ); ?>">
									<div class="notice" data-smliser-form-message hidden></div>
									<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Free site' ); ?></button>
								</form>
							</div>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>

<?php if ( $can['edit'] ) : ?>
	<section class="dash-section" aria-labelledby="edit-title">
		<h2 id="edit-title"><?php smliser_esc_html_e( 'Details' ); ?></h2>
		<form class="dash-form dash-form-wide" method="post" action="<?php echo escUrl( $actions['save'] ); ?>" data-smliser-form>
			<input type="hidden" name="license_id" value="<?php echo escAttr( (string) $license['id'] ); ?>">
			<div class="notice" data-smliser-form-message hidden></div>

			<div class="field-row">
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Licensee email' ); ?></span>
					<input type="email" name="licensee_email" value="<?php echo escAttr( $form['licensee_email'] ); ?>" required>
				</label>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Licensee name' ); ?></span>
					<input type="text" name="licensee_fullname" value="<?php echo escAttr( $form['licensee_fullname'] ); ?>">
				</label>
			</div>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Sites' ); ?></span>
				<input type="number" name="max_allowed_domains" min="1" value="<?php echo escAttr( $form['max_allowed_domains'] ); ?>" placeholder="<?php smliser_esc_attr_e( 'Unlimited' ); ?>">
			</label>

			<div class="field-row">
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Starts' ); ?></span>
					<input type="date" name="start_date" value="<?php echo escAttr( $form['start_date'] ); ?>">
				</label>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Expires' ); ?></span>
					<input type="date" name="end_date" value="<?php echo escAttr( $form['end_date'] ); ?>">
					<span class="field-hint"><?php smliser_esc_html_e( 'Leave empty for a lifetime license.' ); ?></span>
				</label>
			</div>

			<label class="field">
				<span class="field-label"><?php smliser_esc_html_e( 'Features' ); ?></span>
				<textarea name="features" rows="3" placeholder="<?php smliser_esc_attr_e( 'One per line' ); ?>" data-list-input="<?php smliser_esc_attr_e( 'Add a feature, then press Enter' ); ?>"><?php echo escHtml( $form['features'] ); ?></textarea>
				<span class="field-hint"><?php smliser_esc_html_e( 'Each feature is its own item: press Enter or type a comma to add it.' ); ?></span>
			</label>

			<button type="submit" class="btn btn-accent"><?php smliser_esc_html_e( 'Save license' ); ?></button>
		</form>
	</section>
<?php endif; ?>

<?php if ( $can['reactivate'] || $can['suspend'] || $can['unsuspend'] || $can['revoke'] || $can['delete'] ) : ?>
	<section class="dash-section dash-danger" aria-labelledby="status-title">
		<h2 id="status-title"><?php smliser_esc_html_e( 'Status' ); ?></h2>
		<p class="muted"><?php smliser_esc_html_e( 'A suspended or deactivated license cannot be validated or used to download the app.' ); ?></p>
		<div class="record-actions">
			<?php
			if ( $can['reactivate'] ) {
				$status_form( 'reactivate', smliser__( 'Reactivate' ) );
			}

	if ( $can['unsuspend'] ) {
		$status_form( 'unsuspend', smliser__( 'Unsuspend' ) );
	}

	if ( $can['suspend'] ) {
		$status_form( 'suspend', smliser__( 'Suspend' ), smliser__( 'Suspend this license? It stops working on every site until you unsuspend it.' ) );
	}

	if ( $can['revoke'] ) {
		$status_form( 'revoke', smliser__( 'Revoke' ), smliser__( 'Revoke this license for good? It stops working on every site and cannot be reactivated.' ) );
	}
	?>
			<?php if ( $can['delete'] ) : ?>
				<form method="post" action="<?php echo escUrl( $actions['delete'] ); ?>" data-smliser-form
					data-confirm="<?php smliser_esc_attr_e( 'Delete this license and its activity? This cannot be undone.' ); ?>"
					data-confirm-label="<?php smliser_esc_attr_e( 'Delete license' ); ?>" data-confirm-danger>
					<input type="hidden" name="license_id" value="<?php echo escAttr( (string) $license['id'] ); ?>">
					<div class="notice" data-smliser-form-message hidden></div>
					<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Delete' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
	</section>
<?php endif; ?>

<section class="dash-section" aria-labelledby="history-title">
	<h2 id="history-title"><?php smliser_esc_html_e( 'Activity' ); ?></h2>

	<?php if ( [] === $history ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'No activity recorded for this license yet.' ); ?></p>
	<?php else : ?>
		<ul class="records">
			<?php foreach ( $history as $entry ) : ?>
				<li class="record record-compact">
					<div class="record-head">
						<div>
							<h3><?php echo escHtml( $entry['event'] ); ?></h3>
							<span class="muted"><?php echo escHtml( implode( ' · ', array_filter( [ $entry['date'], $entry['website'], $entry['ip_address'] ] ) ) ); ?></span>
						</div>
					</div>
					<?php if ( '' !== $entry['comment'] ) : ?>
						<p class="muted"><?php echo escHtml( $entry['comment'] ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php $this->partial( 'repository.pagination', [ 'pagination' => $history_pagination ] ); ?>
	<?php endif; ?>
</section>
<?php $this->slot( 'pages.client.app-license.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
