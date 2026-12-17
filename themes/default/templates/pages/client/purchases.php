<?php
/**
 * My purchases: the signed-in user's purchases.
 *
 * @author Callistus Nwachukwu
 * @var list<array{id: int, product: string, price: string, method: string, status: string, status_key: string,
 *     awaits_review: bool, renewal: bool, started: string, reason: string, url: string,
 *     license_url: string, notes: list<array{date: string, body: string}>}> $purchases
 * @var array{page: int, total_pages: int, total: int, previous_url: string, next_url: string} $pagination
 * @var bool $verified Whether the user's email address is verified.
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.purchases.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

$tones = [
	'completed' => 'success',
	'rejected'  => 'failure',
	'failed'    => 'failure',
	'refunded'  => 'failure',
];
?>
<p class="dash-lead"><?php smliser_esc_html_e( 'Your checkouts and purchases.' ); ?></p>

<?php if ( [] === $purchases ) : ?>
	<div class="cell">
		<h3><?php smliser_esc_html_e( 'No purchases yet' ); ?></h3>
		<p>
			<?php echo escHtml( $verified
				? smliser__( 'Your purchases and checkouts appear here.' )
				: smliser__( 'Your purchases and checkouts appear here. Verify your email address to see purchases made with it before you signed in.' ) ); ?>
		</p>
	</div>
<?php else : ?>
	<ul class="records">
		<?php foreach ( $purchases as $purchase ) : ?>
			<li class="record">
				<div class="record-head">
					<h3><?php echo escHtml( $purchase['product'] ); ?></h3>
					<span class="badge" data-tone="<?php echo escAttr( $tones[ $purchase['status_key'] ] ?? 'neutral' ); ?>">
						<?php echo escHtml( $purchase['awaits_review'] ? smliser__( 'Awaiting review' ) : $purchase['status'] ); ?>
					</span>
				</div>

				<dl class="record-facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Purchase' ); ?></dt>
						<dd>#<?php echo escHtml( (string) $purchase['id'] ); ?><?php echo $purchase['renewal'] ? ' · ' . escHtml( smliser__( 'renewal' ) ) : ''; ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Price' ); ?></dt>
						<dd><?php echo escHtml( $purchase['price'] ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Payment method' ); ?></dt>
						<dd><?php echo escHtml( $purchase['method'] ); ?></dd>
					</div>
					<div>
						<dt><?php smliser_esc_html_e( 'Started' ); ?></dt>
						<dd><?php echo escHtml( $purchase['started'] ); ?></dd>
					</div>
				</dl>

				<?php if ( '' !== $purchase['reason'] ) : ?>
					<div class="record-message">
						<strong><?php smliser_esc_html_e( 'Reason' ); ?></strong>
						<p><?php echo nl2br( escHtml( $purchase['reason'] ) ); ?></p>
					</div>
				<?php endif; ?>

				<?php if ( [] !== $purchase['notes'] ) : ?>
					<ol class="record-notes" aria-label="<?php smliser_esc_attr_e( 'Messages about this purchase' ); ?>">
						<?php foreach ( $purchase['notes'] as $note ) : ?>
							<li>
								<span class="muted"><?php echo escHtml( $note['date'] ); ?></span>
								<p><?php echo nl2br( escHtml( $note['body'] ) ); ?></p>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>

				<div class="record-actions">
					<a class="btn btn-small" href="<?php echo escUrl( $purchase['url'] ); ?>"><?php smliser_esc_html_e( 'Open purchase' ); ?></a>
					<?php if ( '' !== $purchase['license_url'] ) : ?>
						<a class="btn btn-small" href="<?php echo escUrl( $purchase['license_url'] ); ?>">
							<i class="ti ti-certificate" aria-hidden="true"></i>
							<span><?php smliser_esc_html_e( 'See your license' ); ?></span>
						</a>
					<?php endif; ?>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php $this->partial( 'repository.pagination', [ 'pagination' => $pagination ] ); ?>
<?php endif; ?>
<?php $this->slot( 'pages.client.purchases.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
