<?php
/**
 * Apps > Monetization: the current owner's apps and whether each is for sale.
 *
 * @author Callistus Nwachukwu
 * @var list<array{name: string, type: string, tiers: int, on_sale: bool, url: string}> $apps
 * @var array{page: int, total_pages: int, previous_url: string, next_url: string} $pagination
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.app-monetization-list.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );
?>
<p class="dash-lead"><?php smliser_esc_html_e( 'Sell your apps: give each one pricing tiers, sold by the payment providers this site offers. Buyers get a license for the tier they buy.' ); ?></p>

<?php if ( [] === $apps ) : ?>
	<div class="cell">
		<h3><?php smliser_esc_html_e( 'No apps yet' ); ?></h3>
		<p><?php smliser_esc_html_e( 'Upload an app first; then give it pricing tiers here.' ); ?></p>
	</div>
<?php else : ?>
	<ul class="records">
		<?php foreach ( $apps as $app ) : ?>
			<li class="record">
				<div class="record-head">
					<div>
						<h3><a href="<?php echo escUrl( $app['url'] ); ?>"><?php echo escHtml( $app['name'] ); ?></a></h3>
						<span class="muted"><?php echo escHtml( $app['type'] ); ?></span>
					</div>
					<span class="badge" data-tone="<?php echo escAttr( $app['on_sale'] ? 'success' : 'neutral' ); ?>"><?php echo escHtml( $app['on_sale'] ? smliser__( 'For sale' ) : smliser__( 'Not for sale' ) ); ?></span>
				</div>
				<dl class="record-facts">
					<div>
						<dt><?php smliser_esc_html_e( 'Pricing tiers' ); ?></dt>
						<dd><?php echo escHtml( (string) $app['tiers'] ); ?></dd>
					</div>
				</dl>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php $this->partial( 'repository.pagination', [ 'pagination' => $pagination ] ); ?>
<?php endif; ?>
<?php $this->slot( 'pages.client.app-monetization-list.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
