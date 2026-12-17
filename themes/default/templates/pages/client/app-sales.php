<?php
/**
 * Sales ledger for one owned app.
 *
 * @var array{name: string} $app
 * @var list<array{id: int, product: string, buyer_name: string, buyer_email: string,
 *     price: string, amount_minor: int|null, currency: string, provider: string,
 *     reference: string, status: string, status_key: string, created_at: string,
 *     events: list<array{type: string, status: string, created_at: string}>}> $purchases
 * @var array{page: int, total_pages: int, previous_url: string, next_url: string} $pagination
 * @var string $back_url
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.app-sales.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );
?>
<p class="dash-lead"><a href="<?php echo escUrl( $back_url ); ?>">&larr; <?php echo escHtml( $app['name'] ); ?></a></p>

<?php if ( [] === $purchases ) : ?>
	<div class="cell">
		<h3><?php smliser_esc_html_e( 'No sales yet' ); ?></h3>
		<p><?php smliser_esc_html_e( 'Checkout attempts and completed sales for this app will appear here.' ); ?></p>
	</div>
<?php else : ?>
	<ul class="records">
		<?php foreach ( $purchases as $purchase ) : ?>
			<li class="record">
				<div class="record-head">
					<div>
						<h3><?php echo escHtml( $purchase['product'] ); ?></h3>
						<span class="muted"><?php echo escHtml( $purchase['created_at'] ); ?></span>
					</div>
					<span class="badge" data-tone="<?php echo escAttr( 'fulfilled' === $purchase['status_key'] ? 'success' : 'neutral' ); ?>"><?php echo escHtml( $purchase['status'] ); ?></span>
				</div>
				<dl class="record-facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Buyer' ); ?></dt>
						<dd><?php echo escHtml( $purchase['buyer_name'] ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Buyer email' ); ?></dt>
						<dd><?php echo escHtml( $purchase['buyer_email'] ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Provider' ); ?></dt>
						<dd><?php echo escHtml( $purchase['provider'] ); ?></dd>
					</div>
					<?php if ( '' !== $purchase['reference'] ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Payment reference' ); ?></dt>
							<dd><?php echo escHtml( $purchase['reference'] ); ?></dd>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $purchase['price'] ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Price' ); ?></dt>
							<dd><?php echo escHtml( $purchase['price'] ); ?></dd>
						</div>
					<?php elseif ( null !== $purchase['amount_minor'] ) : ?>
						<div>
							<dt><?php smliser_esc_html_e( 'Amount (minor units)' ); ?></dt>
							<dd><?php echo escHtml( sprintf( '%s %d', $purchase['currency'], $purchase['amount_minor'] ) ); ?></dd>
						</div>
					<?php endif; ?>
				</dl>
				<?php if ( [] !== $purchase['events'] ) : ?>
					<ol class="record-notes">
						<?php foreach ( $purchase['events'] as $event ) : ?>
							<li>
								<span class="muted"><?php echo escHtml( $event['created_at'] ); ?></span>
								<p><?php echo escHtml( trim( $event['type'] . ( '' !== $event['status'] ? ' — ' . $event['status'] : '' ) ) ); ?></p>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php if ( '' !== $pagination['previous_url'] || '' !== $pagination['next_url'] ) : ?>
		<nav class="pagination" aria-label="<?php smliser_esc_attr_e( 'Sales pages' ); ?>">
			<?php if ( '' !== $pagination['previous_url'] ) : ?>
				<a class="btn btn-small" href="<?php echo escUrl( $pagination['previous_url'] ); ?>"><?php smliser_esc_html_e( 'Previous' ); ?></a>
			<?php endif; ?>
			<?php if ( '' !== $pagination['next_url'] ) : ?>
				<a class="btn btn-small" href="<?php echo escUrl( $pagination['next_url'] ); ?>"><?php smliser_esc_html_e( 'Next' ); ?></a>
			<?php endif; ?>
		</nav>
	<?php endif; ?>
<?php endif; ?>
<?php $this->slot( 'pages.client.app-sales.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
