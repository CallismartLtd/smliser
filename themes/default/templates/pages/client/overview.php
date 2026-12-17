<?php
/**
 * The client dashboard overview.
 *
 * @author Callistus Nwachukwu
 * @var string $name       The signed-in user's display name.
 * @var string $email      The signed-in user's email address.
 * @var string $role       The user's role where they act.
 * @var string $acting_for The organization the user acts for; "" in the personal context.
 * @var list<array{key: string, label: string, count: int, url: string}> $cards Counts of what the current context holds.
 * @var array{message: string, action: string, context: string}|null $notice The offer to switch back to the personal account.
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.client.overview.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

$cards      = $cards ?? [];
$notice     = $notice ?? null;
$acting_for = $acting_for ?? '';

?>
<?php if ( is_array( $notice ) ) : ?>
	<div class="notice dash-notice" role="status">
		<p><?php echo escHtml( $notice['message'] ); ?></p>
		<form method="post" action="<?php echo escUrl( $notice['action'] ); ?>" data-smliser-form>
			<input type="hidden" name="context" value="<?php echo escAttr( $notice['context'] ); ?>">
			<div class="notice" data-smliser-form-message hidden></div>
			<button type="submit" class="btn btn-small"><?php smliser_esc_html_e( 'Switch to my personal account' ); ?></button>
		</form>
	</div>
<?php endif; ?>

<p class="dash-lead"><?php echo escHtml( sprintf( smliser__( 'Welcome back, %s.' ), $name ) ); ?></p>

<div class="cells">
	<div class="cell">
		<h3><?php smliser_esc_html_e( 'Account' ); ?></h3>
		<p><?php echo escHtml( $name ); ?></p>
		<?php if ( '' !== $email ) : ?>
			<code><?php echo escHtml( $email ); ?></code>
		<?php endif; ?>
	</div>

	<div class="cell">
		<h3><?php smliser_esc_html_e( 'Acting as' ); ?></h3>
		<p><?php echo escHtml( '' !== $acting_for ? $acting_for : smliser__( 'Your personal account' ) ); ?></p>
		<?php /* translators: %s: the user's role, e.g. "Resource owner". */ ?>
		<code><?php echo escHtml( sprintf( smliser__( 'Role: %s' ), $role ) ); ?></code>
	</div>

	<?php foreach ( $cards as $card ) : ?>
		<div class="cell" data-overview-card="<?php echo escAttr( $card['key'] ); ?>">
			<h3><?php echo escHtml( $card['label'] ); ?></h3>
			<p><?php echo escHtml( (string) $card['count'] ); ?></p>
			<code><a href="<?php echo escUrl( $card['url'] ); ?>"><?php smliser_esc_html_e( 'View' ); ?></a></code>
		</div>
	<?php endforeach; ?>

	<div class="cell">
		<h3><?php smliser_esc_html_e( 'API' ); ?></h3>
		<p><?php smliser_esc_html_e( 'Your software talks to this server through the REST API.' ); ?></p>
		<code><a href="<?php echo escUrl( $this->url( 'documentation' )->url() ); ?>"><?php smliser_esc_html_e( 'Documentation' ); ?></a></code>
	</div>
</div>
<?php $this->slot( 'pages.client.overview.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
