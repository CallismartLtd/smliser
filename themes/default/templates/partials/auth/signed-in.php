<?php
/**
 * Shown on a sign-in page to a visitor who is already signed in.
 *
 * @author Callistus Nwachukwu
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'partials.auth.signed-in.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

$principal   = $this->principal();
$destination = \SmartLicenseServer\Admin\AdminAreas::may_enter( $principal ) ? $this->urls()->admin_url() : $this->urls()->client_dashboard_url();
?>
<div class="panel">
	<h1 class="panel-heading"><?php smliser_esc_html_e( 'You are signed in' ); ?></h1>
	<p class="panel-lead"><?php echo escHtml( sprintf( smliser__( 'Signed in as %s.' ), $principal->get_display_name() ) ); ?></p>
	<div class="actions">
		<a class="btn btn-accent" href="<?php echo escUrl( $destination->url() ); ?>"><?php smliser_esc_html_e( 'Continue' ); ?></a>
		<a class="btn" href="<?php echo escUrl( $this->urls()->logout_url()->url() ); ?>"><?php smliser_esc_html_e( 'Sign out' ); ?></a>
	</div>
</div>
<?php $this->slot( 'partials.auth.signed-in.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
