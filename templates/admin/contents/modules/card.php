<?php
/**
 * A module card: one installed or published module (a theme or an extension).
 *
 * The same markup for every kind of module and every Modules page, so they
 * look and behave alike. Its main action (activate, enable, install) is the
 * primary button; removing is a quiet danger button at the far end. Included by the Modules templates for each card.
 * modules.js posts an action button to admin/json/<kind>s/<action> with the
 * card's slug.
 *
 * The Marketplace page does not use this file: modules.js draws its cards in
 * the browser from admin/json/<kind>s/marketplace, with buildCard(), which
 * mirrors this markup. Change one, change the other.
 *
 * @author Callistus Nwachukwu
 * @var array{
 *     slug: string, name: string, kind: string, version: string, description: string, image: string,
 *     badges: list<array{0: string, 1: string}>, meta: list<array{0: string, 1: string}>,
 *     actions: list<array{action: string, label: string, icon: string, confirm: string, danger: bool}>,
 *     links: list<array{0: string, 1: string}>, highlight: bool, manage?: bool,
 *     automatic_updates?: bool, paid?: bool, saved_credentials?: bool
 * } $card See ModulesPage::card().
 */
$this->slot( 'admin.contents.modules.card.before-content', [ 'card' => $card ] + $data );

?>
<article class="smliser-module-card<?php echo $card['highlight'] ? ' is-highlighted' : ''; ?>" data-module-card data-module-kind="<?php echo escAttr( $card['kind'] ); ?>" data-slug="<?php echo escAttr( $card['slug'] ); ?>" data-module-paid="<?php echo ! empty( $card['paid'] ) ? '1' : '0'; ?>" data-saved-credentials="<?php echo ! empty( $card['saved_credentials'] ) ? '1' : '0'; ?>" data-auto-updates="<?php echo ! empty( $card['automatic_updates'] ) ? '1' : '0'; ?>"<?php if ( ! empty( $card['manage'] ) ) : ?> data-module-actions="<?php echo escAttr( (string) json_encode( $card['actions'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE ) ); ?>"<?php endif; ?>>
	<div class="smliser-module-card-media">
		<?php if ( '' !== $card['image'] ) : ?>
			<img src="<?php echo escUrl( $card['image'] ); ?>" alt="" loading="lazy">
		<?php else : ?>
			<span class="smliser-module-card-initial" aria-hidden="true"><?php echo escHtml( strtoupper( mb_substr( $card['name'], 0, 1 ) ) ); ?></span>
		<?php endif; ?>
	</div>

	<div class="smliser-module-card-body">
		<header class="smliser-module-card-header">
			<h3 class="smliser-module-card-title"><?php echo escHtml( $card['name'] ); ?></h3>
			<?php if ( '' !== $card['version'] ) : ?>
				<code class="smliser-module-card-version"><?php echo escHtml( $card['version'] ); ?></code>
			<?php endif; ?>
		</header>

		<code class="smliser-module-card-slug"><?php echo escHtml( $card['slug'] ); ?></code>

		<?php if ( [] !== $card['badges'] ) : ?>
			<ul class="smliser-module-card-badges">
				<?php foreach ( $card['badges'] as [ $label, $tone ] ) : ?>
					<li class="smliser-module-badge smliser-module-badge--<?php echo escAttr( $tone ); ?>"><?php echo escHtml( $label ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php if ( '' !== $card['description'] ) : ?>
			<p class="smliser-module-card-description"><?php echo escHtml( $card['description'] ); ?></p>
		<?php endif; ?>

		<?php if ( [] !== $card['meta'] ) : ?>
			<ul class="smliser-module-card-meta">
				<?php foreach ( $card['meta'] as [ $icon, $text ] ) : ?>
					<li><i class="<?php echo escAttr( $icon ); ?>"></i> <?php echo escHtml( $text ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<p class="smliser-module-card-status" data-module-status hidden></p>
	</div>

	<?php if ( ! empty( $card['manage'] ) ) : ?>
		<footer class="smliser-module-card-actions">
			<button type="button" class="smliser-btn smliser-btn-sm" data-module-action="manage"><i class="ti ti-settings"></i> <?php smliser_esc_html_e( 'Manage' ); ?></button>
		</footer>
	<?php elseif ( [] !== $card['actions'] || [] !== $card['links'] ) : ?>
		<footer class="smliser-module-card-actions">
			<?php foreach ( $card['actions'] as $action ) :
				// The main action stands out; removing is quiet and set apart (modules.js actionClass() mirrors this).
				$action_class = $action['danger'] ? ' smliser-btn-danger' : ( in_array( $action['action'], [ 'activate', 'enable', 'install' ], true ) ? ' smliser-btn-primary' : '' );
				?>
				<button
					type="button"
					class="smliser-btn smliser-btn-sm<?php echo escAttr( $action_class ); ?>"
					data-module-action="<?php echo escAttr( $action['action'] ); ?>"
					<?php if ( '' !== $action['confirm'] ) : ?>data-confirm="<?php echo escAttr( $action['confirm'] ); ?>"<?php endif; ?>
					<?php if ( $action['danger'] ) : ?>data-danger="1"<?php endif; ?>
				><i class="<?php echo escAttr( $action['icon'] ); ?>"></i> <?php echo escHtml( $action['label'] ); ?></button>
			<?php endforeach; ?>

			<?php foreach ( $card['links'] as [ $label, $url ] ) : ?>
				<a class="smliser-module-card-link" href="<?php echo escUrl( $url ); ?>" target="_blank" rel="noopener"><?php echo escHtml( $label ); ?> <i class="ti ti-external-link"></i></a>
			<?php endforeach; ?>
		</footer>
	<?php endif; ?>
</article>
<?php $this->slot( 'admin.contents.modules.card.after-content', [ 'card' => $card ] + $data ); ?>
