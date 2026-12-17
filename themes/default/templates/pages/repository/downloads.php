<?php
/**
 * An app's downloads: its main package and its artifacts.
 *
 * A free app's files link straight to their download endpoints. A premium
 * app's files are buttons of one license form: it posts the license key and
 * service ID to the download token exchange, which redirects to the signed
 * download URL (theme.js does the same without leaving the page, and shows
 * errors inline).
 *
 * @author Callistus Nwachukwu
 * @var list<array{slug: string, label: string, plural: string, url: string, count: int}> $types
 * @var array{slug: string, label: string, plural: string, url: string, count: int} $type
 * @var array{type: string, slug: string, name: string, url: string, icon: string, summary: string, version: string, author: string, updated: DateTimeImmutable} $card
 * @var list<array{name: string, label: string, size: string, main: bool, url: string, artifact: string}> $files
 * @var bool $premium Whether the app is monetized.
 * @var string $exchange_url REST route exchanging a license for a signed download URL.
 * @var list<array{id: int, name: string, term_label: string, max_sites: int, features: list<string>, price: string, checkout_url: string}> $pricing
 * @var SmartLicenseServer\Environments\Application\Theming\View $view
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.repository.downloads.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

?>
<nav class="crumbs" aria-label="<?php smliser_esc_attr_e( 'Breadcrumb' ); ?>">
	<a href="<?php echo escUrl( $this->urls()->repository_url()->url() ); ?>"><?php smliser_esc_html_e( 'Repository' ); ?></a>
	<span aria-hidden="true">/</span>
	<a href="<?php echo escUrl( $type['url'] ); ?>"><?php echo escHtml( $type['plural'] ); ?></a>
	<span aria-hidden="true">/</span>
	<a href="<?php echo escUrl( $card['url'] ); ?>"><?php echo escHtml( $card['name'] ); ?></a>
</nav>

<header class="app-hero">
	<img class="app-icon app-icon-large" src="<?php echo escUrl( $card['icon'] ); ?>" alt="" width="96" height="96">

	<div class="app-hero-copy">
		<h1><?php echo escHtml( sprintf( /* translators: %s: app name. */ smliser__( 'Download %s' ), $card['name'] ) ); ?></h1>

		<?php if ( '' !== $card['summary'] ) : ?>
			<p class="app-summary"><?php echo escHtml( $card['summary'] ); ?></p>
		<?php endif; ?>

		<div class="actions">
			<?php if ( $premium ) : ?>
				<span class="badge"><?php smliser_esc_html_e( 'Premium' ); ?></span>
				<?php if ( [] !== $pricing ) : ?>
					<a class="btn btn-accent" href="#pricing"><?php smliser_esc_html_e( 'Buy a license' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
			<a class="btn" href="<?php echo escUrl( $card['url'] ); ?>"><?php smliser_esc_html_e( 'App details' ); ?></a>
		</div>
	</div>
</header>

<section class="app-section">
	<h2><?php smliser_esc_html_e( 'Files' ); ?></h2>

	<?php if ( [] === $files ) : ?>
		<p class="muted"><?php smliser_esc_html_e( 'This app has no files to download yet.' ); ?></p>
	<?php elseif ( $premium ) : ?>
		<form class="download-license" method="post" action="<?php echo escUrl( $exchange_url ); ?>" data-download-license>
			<p class="muted"><?php smliser_esc_html_e( 'This app requires a license. Enter the license key and service ID you received with your purchase, then choose a file.' ); ?></p>

			<div class="download-license-fields">
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'License key' ); ?></span>
					<input type="text" name="license_key" required autocomplete="off" spellcheck="false">
				</label>
				<label class="field">
					<span class="field-label"><?php smliser_esc_html_e( 'Service ID' ); ?></span>
					<input type="text" name="service_id" required autocomplete="off" spellcheck="false">
				</label>
			</div>

			<p class="notice" data-state="error" role="alert" hidden data-download-license-error></p>

			<ul class="download-files">
				<?php foreach ( $files as $file ) : ?>
					<li class="download-file">
						<div class="download-file-info">
							<strong><?php echo escHtml( $file['name'] ); ?></strong>
							<span class="muted"><?php echo escHtml( $file['label'] ); ?> &middot; <?php echo escHtml( $file['size'] ); ?></span>
						</div>
						<button type="submit" class="btn<?php echo $file['main'] ? ' btn-accent' : ''; ?>" name="artifact" value="<?php echo escAttr( $file['artifact'] ); ?>"><?php smliser_esc_html_e( 'Download' ); ?></button>
					</li>
				<?php endforeach; ?>
			</ul>
		</form>
	<?php else : ?>
		<ul class="download-files">
			<?php foreach ( $files as $file ) : ?>
				<li class="download-file">
					<div class="download-file-info">
						<strong><?php echo escHtml( $file['name'] ); ?></strong>
						<span class="muted"><?php echo escHtml( $file['label'] ); ?> &middot; <?php echo escHtml( $file['size'] ); ?></span>
					</div>
					<a class="btn<?php echo $file['main'] ? ' btn-accent' : ''; ?>" href="<?php echo escUrl( $file['url'] ); ?>" rel="nofollow"><?php smliser_esc_html_e( 'Download' ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>

<?php if ( [] !== $pricing ) : ?>
	<?php $this->partial( 'repository.pricing', [ 'tiers' => $pricing ] ); ?>
<?php endif; ?>
<?php $this->slot( 'pages.repository.downloads.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
