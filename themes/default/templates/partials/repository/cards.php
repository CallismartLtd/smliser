<?php
/**
 * A grid of app cards.
 *
 * @author Callistus Nwachukwu
 * @var list<array{type: string, slug: string, name: string, url: string, icon: string, summary: string, version: string, author: string, updated: DateTimeImmutable, rating: float, num_ratings: int}> $apps
 * @var string $empty What to say when there are no apps; empty to say nothing.
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'partials.repository.cards.before-content', [ 'view' => $this->view(), 'apps' => $apps ?? [], 'empty' => $empty ?? '' ] + $this->view()->get_data() );

?>
<?php if ( [] === $apps ) : ?>
	<?php if ( '' !== $empty ) : ?>
		<p class="muted"><?php echo escHtml( $empty ); ?></p>
	<?php endif; ?>
<?php else : ?>
	<ul class="app-grid">
		<?php foreach ( $apps as $card ) : ?>
			<li class="app-card">
				<img class="app-icon" src="<?php echo escUrl( $card['icon'] ); ?>" alt="" width="56" height="56" loading="lazy">

				<div class="app-card-copy">
					<h3><a href="<?php echo escUrl( $card['url'] ); ?>"><?php echo escHtml( $card['name'] ); ?></a></h3>

					<?php if ( '' !== $card['summary'] ) : ?>
						<p><?php echo escHtml( $card['summary'] ); ?></p>
					<?php endif; ?>

					<p class="app-meta">
						<?php if ( '' !== $card['version'] ) : ?>
							<code><?php echo escHtml( $card['version'] ); ?></code>
						<?php endif; ?>
						<?php if ( '' !== $card['author'] ) : ?>
							<span><?php echo escHtml( $card['author'] ); ?></span>
						<?php endif; ?>
					</p>

					<?php if ( $card['num_ratings'] > 0 ) : ?>
						<?php
						/* translators: 1: average rating, 2: number of ratings. */
						$rating_label = sprintf( smliser_n( '%1$s out of 5 from %2$s rating', '%1$s out of 5 from %2$s ratings', $card['num_ratings'] ), number_format( $card['rating'], 1 ), number_format( $card['num_ratings'] ) );
						$card_rounded = round( $card['rating'] * 2 ) / 2;
						$card_full    = (int) floor( $card_rounded );
						$card_half    = $card_rounded - $card_full >= 0.5;
						?>
						<div class="app-card-rating">
							<span class="app-reviews_stars" role="img" aria-label="<?php echo escAttr( $rating_label ); ?>">
								<?php
								for ( $star = 1; $star <= 5; $star++ ) {
									$class = $star <= $card_full ? ' is-full' : ( $card_half && $star === $card_full + 1 ? ' is-half' : '' );
									echo '<span class="app-star' . $class . '" aria-hidden="true">&#9733;</span>'; // phpcs:ignore -- fixed markup.
								}
						?>
							</span>
							<span class="app-card-rating-value" aria-hidden="true"><?php echo escHtml( number_format( $card['rating'], 1 ) ); ?> <span>(<?php echo escHtml( number_format( $card['num_ratings'] ) ); ?>)</span></span>
						</div>
					<?php endif; ?>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>
<?php $this->slot( 'partials.repository.cards.after-content', [ 'view' => $this->view(), 'apps' => $apps ?? [], 'empty' => $empty ?? '' ] + $this->view()->get_data() ); ?>
