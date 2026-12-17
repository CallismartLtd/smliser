<?php
/**
 * App transfers: offers to whoever the user acts for, and the offers that owner made.
 *
 * @author Callistus Nwachukwu
 * @var list<array{id: int, app_name: string, app_type: string, from: string, to: string,
 *     expires: string, can_respond: bool, highlight: bool}> $incoming
 * @var list<array{id: int, app_name: string, app_type: string, to: string, expires: string,
 *     app_url: string, can_cancel: bool}> $outgoing
 * @var array{state: string, context?: string, name?: string}|null $link The offer opened from an email.
 * @var array{accept: string, decline: string, cancel: string, switch: string} $actions
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.transfers.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

?>
<?php if ( null !== $link && 'invalid' === $link['state'] ) : ?>
	<div class="notice" data-state="error" role="alert"><?php smliser_esc_html_e( 'This transfer link has expired, was already answered or cancelled, or is not for this account.' ); ?></div>
<?php elseif ( null !== $link && 'switch' === $link['state'] ) : ?>
	<div class="notice" role="status">
		<?php /* translators: %s: an organization's name, or "yourself". */ echo escHtml( sprintf( smliser__( 'This transfer is offered to %s. Switch to it to accept or decline it, then open App transfers again.' ), $link['name'] ?? '' ) ); ?>
		<form method="post" action="<?php echo escUrl( $actions['switch'] ); ?>" data-smliser-form>
			<input type="hidden" name="context" value="<?php echo escAttr( $link['context'] ?? '' ); ?>">
			<div class="notice" data-smliser-form-message hidden></div>
			<button type="submit" class="btn btn-small btn-accent"><?php smliser_esc_html_e( 'Switch to it' ); ?></button>
		</form>
	</div>
<?php endif; ?>

<p class="dash-lead"><?php smliser_esc_html_e( 'An app changes owner only when its recipient accepts the transfer. Its files, pricing and licenses go with it, and licenses already issued stay valid.' ); ?></p>

<section class="dash-section" aria-labelledby="incoming-title">
	<h2 id="incoming-title"><?php smliser_esc_html_e( 'Offered to you' ); ?></h2>

	<?php if ( [] === $incoming ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'No apps are being offered to who you act for.' ); ?></p>
	<?php else : ?>
		<ul class="records">
			<?php foreach ( $incoming as $transfer ) : ?>
				<li class="record<?php echo $transfer['highlight'] ? ' record-highlight' : ''; ?>">
					<div class="record-head">
						<div>
							<h3><?php echo escHtml( '' !== $transfer['app_name'] ? $transfer['app_name'] : '—' ); ?></h3>
							<span class="muted"><?php echo escHtml( $transfer['app_type'] ); ?></span>
						</div>
						<span class="badge" data-tone="neutral"><?php smliser_esc_html_e( 'Pending' ); ?></span>
					</div>

					<dl class="record-facts">
						<div>
							<dt><?php smliser_esc_html_e( 'From' ); ?></dt>
							<dd><?php echo escHtml( $transfer['from'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'To' ); ?></dt>
							<dd><?php echo escHtml( $transfer['to'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Offer valid until' ); ?></dt>
							<dd><?php echo escHtml( $transfer['expires'] ); ?></dd>
						</div>
					</dl>

					<?php if ( $transfer['can_respond'] ) : ?>
						<div class="record-actions">
							<form method="post" action="<?php echo escUrl( $actions['accept'] ); ?>" data-smliser-form
								data-confirm="<?php /* translators: %s: app name. */ echo escAttr( sprintf( smliser__( 'Accept %s? You become its owner, responsible for its files, pricing and licenses.' ), $transfer['app_name'] ) ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Accept' ); ?>">
								<input type="hidden" name="transfer_id" value="<?php echo escAttr( (string) $transfer['id'] ); ?>">
								<div class="notice" data-smliser-form-message hidden></div>
								<button type="submit" class="btn btn-accent"><?php smliser_esc_html_e( 'Accept' ); ?></button>
							</form>
							<form method="post" action="<?php echo escUrl( $actions['decline'] ); ?>" data-smliser-form
								data-confirm="<?php /* translators: %s: app name. */ echo escAttr( sprintf( smliser__( 'Decline the transfer of %s?' ), $transfer['app_name'] ) ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Decline' ); ?>">
								<input type="hidden" name="transfer_id" value="<?php echo escAttr( (string) $transfer['id'] ); ?>">
								<div class="notice" data-smliser-form-message hidden></div>
								<button type="submit" class="btn"><?php smliser_esc_html_e( 'Decline' ); ?></button>
							</form>
						</div>
					<?php else : ?>
						<p class="muted"><?php smliser_esc_html_e( 'An organization administrator answers this offer.' ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>

<?php if ( [] !== $outgoing ) : ?>
	<section class="dash-section" aria-labelledby="outgoing-title">
		<h2 id="outgoing-title"><?php smliser_esc_html_e( 'Offered by you' ); ?></h2>
		<ul class="records">
			<?php foreach ( $outgoing as $transfer ) : ?>
				<li class="record">
					<div class="record-head">
						<div>
							<h3>
								<?php if ( '' !== $transfer['app_url'] ) : ?>
									<a href="<?php echo escUrl( $transfer['app_url'] ); ?>"><?php echo escHtml( $transfer['app_name'] ); ?></a>
								<?php else : ?>
									<?php echo escHtml( '' !== $transfer['app_name'] ? $transfer['app_name'] : '—' ); ?>
								<?php endif; ?>
							</h3>
							<span class="muted"><?php echo escHtml( $transfer['app_type'] ); ?></span>
						</div>
						<span class="badge" data-tone="neutral"><?php smliser_esc_html_e( 'Pending' ); ?></span>
					</div>

					<dl class="record-facts">
						<div>
							<dt><?php smliser_esc_html_e( 'To' ); ?></dt>
							<dd><?php echo escHtml( $transfer['to'] ); ?></dd>
						</div>
						<div>
							<dt><?php smliser_esc_html_e( 'Offer valid until' ); ?></dt>
							<dd><?php echo escHtml( $transfer['expires'] ); ?></dd>
						</div>
					</dl>

					<?php if ( $transfer['can_cancel'] ) : ?>
						<div class="record-actions">
							<form method="post" action="<?php echo escUrl( $actions['cancel'] ); ?>" data-smliser-form
								data-confirm="<?php /* translators: %s: app name. */ echo escAttr( sprintf( smliser__( 'Cancel the transfer of %s?' ), $transfer['app_name'] ) ); ?>" data-confirm-label="<?php smliser_esc_attr_e( 'Cancel transfer' ); ?>" data-confirm-danger>
								<input type="hidden" name="transfer_id" value="<?php echo escAttr( (string) $transfer['id'] ); ?>">
								<div class="notice" data-smliser-form-message hidden></div>
								<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Cancel transfer' ); ?></button>
							</form>
						</div>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
<?php $this->slot( 'pages.client.transfers.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
