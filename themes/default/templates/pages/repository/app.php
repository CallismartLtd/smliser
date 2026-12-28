<?php
/**
 * One app.
 *
 * What only the app's type has (e.g. a plugin's requirements) comes from the
 * optional partial 'repository.details-<type>', so a new app type renders
 * here as it is, and gets its own details by adding that partial.
 *
 * @author Callistus Nwachukwu
 * @var list<array{slug: string, label: string, plural: string, url: string, count: int}> $types
 * @var array{slug: string, label: string, plural: string, url: string, count: int} $type
 * @var array{type: string, slug: string, name: string, url: string, icon: string, summary: string, version: string, author: string, updated: DateTimeImmutable} $card
 * @var SmartLicenseServer\HostedApps\AbstractHostedApp $app
 * @var list<array{key: string, label: string, url: string, current: bool}> $tabs
 *      The page's tabs, in display order, with the URL that switches to each
 *      one (?tab=) and which is currently shown.
 * @var string $active_tab The key of the tab currently shown; defaults to
 *      'description'.
 * @var list<array{heading: string, html: string}> $sections The app's
 *      non-empty readme sections, section key => heading and HTML. The HTML
 *      comes from the app's readme: print it through sanitize_html().
 * @var list<array{src: string, caption: string}> $screenshots
 * @var array{url: string, monetized: bool} $download
 * @var string $downloads_url The app's downloads page.
 * @var list<array{id: int, name: string, term_label: string, max_sites: int, features: list<string>, price: string, checkout_url: string}> $pricing
 *      Active pricing tiers; empty when the app is not for sale.
 * @var array{homepage: string, support: string, author: string} $links
 * @var list<string> $tags
 * @var array{license: string, license_uri: string} $license
 * @var array{
 *     summary: array{total: int, average: float, ratings: array{5: int, 4: int, 3: int, 2: int, 1: int}, pending: int, replied: int},
 *     items: list<array{author: string, rating: int, title: string, content: string,
 *         date: DateTimeImmutable|null, reply: array{content: string, date: DateTimeImmutable|null}|null}>,
 *     pagination: array{page: int, total_pages: int, total: int, previous_url: string, next_url: string},
 *     form: array{can_submit: bool, guest: bool, action: string, signin_url: string,
 *         own: array{rating: int, title: string, content: string, pending: bool}|null}
 * } $reviews See \SmartLicenseServer\HostedApps\ContentHandlers\RepositoryPages::review_data().
 * @var SmartLicenseServer\Environments\Application\Theming\View $view
 * @var SmartLicenseServer\Environments\Application\Theming\ThemeContext $this
 */
$this->slot( 'pages.repository.app.before-content', [ 'view' => $this->view() ] + $this->view()->get_data() );

$details_partial = 'repository.details-' . $type['slug'];

/**
 * A rating as a row of star icons.
 *
 * @param float $rating 1 to 5, rounded to the nearest half star.
 * @return string HTML.
 */
$stars = static function ( float $rating ) : string {
	$rounded = round( $rating * 2 ) / 2;
	$full    = (int) floor( $rounded );
	$half    = $rounded - $full >= 0.5;
	$html    = '';

	for ( $i = 1; $i <= 5; $i++ ) {
		// Plain characters: the public theme does not load the icon font.
		$class = $i <= $full ? ' is-full' : ( $half && $i === $full + 1 ? ' is-half' : '' );
		$html .= '<span class="app-star' . $class . '" aria-hidden="true">&#9733;</span>';
	}

	return $html;
};

$review_summary = $reviews['summary'];
$review_form    = $reviews['form'];
$review_own     = $review_form['own'];
$review_total   = max( 1, (int) $review_summary['total'] );
?>
<nav class="crumbs" aria-label="<?php smliser_esc_attr_e( 'Breadcrumb' ); ?>">
	<a href="<?php echo escUrl( $this->urls()->repository_url()->url() ); ?>"><?php smliser_esc_html_e( 'Repository' ); ?></a>
	<span aria-hidden="true">/</span>
	<a href="<?php echo escUrl( $type['url'] ); ?>"><?php echo escHtml( $type['plural'] ); ?></a>
</nav>

<header class="app-hero">
	<img class="app-icon app-icon-large" src="<?php echo escUrl( $card['icon'] ); ?>" alt="" width="96" height="96">

	<div class="app-hero-copy">
		<h1><?php echo escHtml( $card['name'] ); ?></h1>

		<?php if ( '' !== $card['author'] ) : ?>
			<p class="app-author">
				<?php smliser_esc_html_e( 'By' ); ?>
				<?php if ( '' !== $links['author'] ) : ?>
					<a href="<?php echo escUrl( $links['author'] ); ?>" rel="nofollow noopener"><?php echo escHtml( $card['author'] ); ?></a>
				<?php else : ?>
					<?php echo escHtml( $card['author'] ); ?>
				<?php endif; ?>
			</p>
		<?php endif; ?>

		<?php if ( '' !== $card['summary'] ) : ?>
			<p class="app-summary"><?php echo escHtml( $card['summary'] ); ?></p>
		<?php endif; ?>

		<div class="actions">
			<?php if ( $download['monetized'] ) : ?>
				<span class="badge"><?php smliser_esc_html_e( 'Requires a license' ); ?></span>
				<?php if ( [] !== $pricing ) : ?>
					<a class="btn btn-accent" href="<?php echo escUrl( \SmartLicenseServer\Core\URL::from( $card['url'] )->add_query_params( [ 'tab' => 'licenses' ] )->url() ); ?>"><?php smliser_esc_html_e( 'See pricing' ); ?></a>
				<?php endif; ?>
			<?php else : ?>
				<a class="btn btn-accent" href="<?php echo escUrl( $download['url'] ); ?>"><?php echo escHtml( '' !== $card['version'] ? sprintf( smliser__( 'Download %s' ), $card['version'] ) : 'Download' ); ?></a>
			<?php endif; ?>

			<a class="btn" href="<?php echo escUrl( $downloads_url ); ?>"><?php smliser_esc_html_e( 'All downloads' ); ?></a>

			<?php if ( '' !== $links['homepage'] && $links['homepage'] !== $card['url'] ) : ?>
				<a class="btn" href="<?php echo escUrl( $links['homepage'] ); ?>" rel="noopener"><?php smliser_esc_html_e( 'Homepage' ); ?></a>
			<?php endif; ?>

			<?php if ( '' !== $links['support'] ) : ?>
				<a class="btn" href="<?php echo escUrl( $links['support'] ); ?>" rel="noopener"><?php smliser_esc_html_e( 'Support' ); ?></a>
			<?php endif; ?>
		</div>
	</div>
</header>

<div class="app-layout">
	<div class="app-main">
		<nav class="app-tabs" aria-label="<?php smliser_esc_attr_e( 'Sections' ); ?>">
			<?php foreach ( $tabs as $tab ) : ?>
				<a href="<?php echo escUrl( $tab['url'] ); ?>" class="app-tab<?php echo $tab['current'] ? ' app-tab--current' : ''; ?>"<?php echo $tab['current'] ? ' aria-current="page"' : ''; ?>>
					<?php echo escHtml( $tab['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<?php switch ( $active_tab ) : ?>
<?php case 'description': ?>
			<section class="app-section" id="description" aria-labelledby="description-title">
				<h2 id="description-title"><?php smliser_esc_html_e( 'Description' ); ?></h2>
				<?php $has_description = false; ?>
				<?php foreach ( $sections as $key => $section ) : ?>
					<?php if ( 'changelog' === $key || 'faq' === $key ) : ?>
						<?php continue; ?>
					<?php endif; ?>
					<?php $has_description = true; ?>
					<div class="prose"><?php echo sanitize_html( $section['html'] ); // phpcs:ignore -- sanitized readme HTML. ?></div>
				<?php endforeach; ?>
				<?php if ( ! $has_description ) : ?>
					<p class="muted"><?php smliser_esc_html_e( 'This app has no description yet.' ); ?></p>
				<?php endif; ?>
			</section>
<?php break; ?>

<?php case 'licenses': ?>
			<?php if ( [] !== $pricing ) : ?>
				<?php $this->partial( 'repository.pricing', [ 'tiers' => $pricing ] ); ?>
			<?php else : ?>
				<section class="app-section" id="licenses" aria-labelledby="licenses-title">
					<h2 id="licenses-title"><?php smliser_esc_html_e( 'Licenses' ); ?></h2>
					<p class="muted"><?php smliser_esc_html_e( 'This app is free to download and use.' ); ?></p>
				</section>
			<?php endif; ?>
<?php break; ?>

<?php case 'screenshots': ?>
			<section class="app-section" id="screenshots" aria-labelledby="screenshots-title">
				<h2 id="screenshots-title"><?php smliser_esc_html_e( 'Screenshots' ); ?></h2>
				<?php if ( [] !== $screenshots ) : ?>
					<ul class="shots">
						<?php foreach ( $screenshots as $shot ) : ?>
							<li>
								<a href="<?php echo escUrl( $shot['src'] ); ?>"><img src="<?php echo escUrl( $shot['src'] ); ?>" alt="<?php echo escAttr( $shot['caption'] ); ?>" loading="lazy"></a>
								<?php if ( '' !== $shot['caption'] ) : ?>
									<span><?php echo escHtml( $shot['caption'] ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="muted"><?php smliser_esc_html_e( 'This app has no screenshots yet.' ); ?></p>
				<?php endif; ?>
			</section>
<?php break; ?>

<?php case 'changelog': ?>
			<section class="app-section" id="changelog" aria-labelledby="changelog-title">
				<h2 id="changelog-title"><?php smliser_esc_html_e( 'Changelog' ); ?></h2>
				<?php if ( isset( $sections['changelog'] ) ) : ?>
					<div class="prose"><?php echo sanitize_html( $sections['changelog']['html'] ); // phpcs:ignore -- sanitized readme HTML. ?></div>
				<?php else : ?>
					<p class="muted"><?php smliser_esc_html_e( 'This app has no changelog yet.' ); ?></p>
				<?php endif; ?>
			</section>
<?php break; ?>

<?php case 'faq': ?>
			<section class="app-section app-section--faq" id="faq" aria-labelledby="faq-title">
				<h2 id="faq-title"><?php smliser_esc_html_e( 'Frequently Asked Questions' ); ?></h2>
				<?php if ( isset( $sections['faq'] ) ) : ?>
					<div class="prose app-faq"><?php echo sanitize_html( $sections['faq']['html'] ); // phpcs:ignore -- sanitized readme HTML. ?></div>
				<?php else : ?>
					<p class="muted"><?php smliser_esc_html_e( 'This app has no faq yet.' ); ?></p>
				<?php endif; ?>
			</section>
<?php break; ?>

<?php case 'reviews': ?>
			<section class="app-section app-reviews" id="reviews" aria-labelledby="app-reviews-title">
				<h2 id="app-reviews-title"><?php smliser_esc_html_e( 'Ratings & Reviews' ); ?></h2>

			<div class="app-reviews_summary">
				<div class="app-reviews_average">
					<?php if ( $review_summary['total'] > 0 ) : ?>
						<strong class="app-reviews_average-value"><?php echo escHtml( number_format( (float) $review_summary['average'], 1 ) ); ?></strong>
						<span class="app-reviews_stars" role="img" aria-label="<?php echo escAttr( sprintf( smliser__( '%s out of 5' ), number_format( (float) $review_summary['average'], 1 ) ) ); ?>">
							<?php echo $stars( (float) $review_summary['average'] ); // phpcs:ignore -- built from fixed icon names. ?>
						</span>
						<?php
						/* translators: %s: number of reviews. */
						$reviews_label = sprintf( smliser_n( 'Based on %s review', 'Based on %s reviews', (int) $review_summary['total'] ), number_format( (int) $review_summary['total'] ) );
						?>
						<span class="app-reviews_count"><?php echo escHtml( $reviews_label ); ?></span>
					<?php else : ?>
						<span class="app-reviews_count"><?php smliser_esc_html_e( 'No reviews yet' ); ?></span>
					<?php endif; ?>
				</div>

				<?php if ( $review_summary['total'] > 0 ) : ?>
					<ol class="app-reviews_bars">
						<?php foreach ( [ 5, 4, 3, 2, 1 ] as $star ) : ?>
							<?php $count = (int) $review_summary['ratings'][ $star ]; ?>
							<li>
								<span class="app-reviews_bar-label"><?php echo escHtml( (string) $star ); ?><span class="app-star is-full" aria-hidden="true">&#9733;</span></span>
								<span class="app-reviews_bar" aria-hidden="true"><span style="width: <?php echo escAttr( number_format( $count / $review_total * 100, 2, '.', '' ) ); ?>%"></span></span>
								<span class="app-reviews_bar-value"><?php echo escHtml( number_format( $count ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</div>

			<?php if ( [] === $reviews['items'] ) : ?>
				<p class="muted"><?php smliser_esc_html_e( 'No reviews yet. Be the first to share your thoughts about this app.' ); ?></p>
			<?php else : ?>
				<ol class="app-reviews_list" role="list">
					<?php foreach ( $reviews['items'] as $review ) : ?>
						<li class="app-review">
							<header class="app-review_head">
								<span class="app-review_author"><?php echo escHtml( $review['author'] ); ?></span>
								<span class="app-reviews_stars" role="img" aria-label="<?php echo escAttr( sprintf( smliser__( '%d out of 5' ), (int) $review['rating'] ) ); ?>">
									<?php echo $stars( (float) $review['rating'] ); // phpcs:ignore -- built from fixed icon names. ?>
								</span>
								<?php if ( null !== $review['date'] ) : ?>
									<time class="app-review_date" datetime="<?php echo escAttr( $review['date']->format( DATE_ATOM ) ); ?>"><?php echo escHtml( $review['date']->format( 'M j, Y' ) ); ?></time>
								<?php endif; ?>
							</header>

							<?php if ( '' !== $review['title'] ) : ?>
								<h3 class="app-review_title"><?php echo escHtml( $review['title'] ); ?></h3>
							<?php endif; ?>

							<?php if ( '' !== $review['content'] ) : ?>
								<div class="app-review_content"><?php echo $review['content']; // phpcs:ignore -- sanitized on submission (sanitize_editor), printed as HTML. ?></div>
							<?php endif; ?>

							<?php if ( null !== $review['reply'] ) : ?>
								<blockquote class="app-review_reply">
									<strong><?php smliser_esc_html_e( 'Reply from the author' ); ?></strong>
									<p><?php echo escHtml( $review['reply']['content'] ); // phpcs:ignore -- plain text, escaped on print. ?></p>
									<?php if ( null !== $review['reply']['date'] ) : ?>
										<time datetime="<?php echo escAttr( $review['reply']['date']->format( DATE_ATOM ) ); ?>"><?php echo escHtml( $review['reply']['date']->format( 'M j, Y' ) ); ?></time>
									<?php endif; ?>
								</blockquote>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>

				<?php if ( $reviews['pagination']['total_pages'] > 1 ) : ?>
					<nav class="app-reviews_pagination" aria-label="<?php smliser_esc_attr_e( 'Reviews' ); ?>">
						<?php if ( '' !== $reviews['pagination']['previous_url'] ) : ?>
							<a class="btn btn-sm" href="<?php echo escUrl( $reviews['pagination']['previous_url'] ); ?>">&laquo; <?php smliser_esc_html_e( 'Newer' ); ?></a>
						<?php endif; ?>
						<?php if ( '' !== $reviews['pagination']['next_url'] ) : ?>
							<a class="btn btn-sm" href="<?php echo escUrl( $reviews['pagination']['next_url'] ); ?>"><?php smliser_esc_html_e( 'Older' ); ?> &raquo;</a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $review_form['can_submit'] ) : ?>
				<form class="app-review-form" method="post" action="<?php echo escUrl( $review_form['action'] ); ?>" data-smliser-form>
					<div class="notice" data-smliser-form-message hidden></div>

					<h3><?php echo null !== $review_own ? escHtml( smliser__( 'Update your review' ) ) : smliser_esc_html__( 'Write a review' ); ?></h3>

					<?php if ( null !== $review_own && $review_own['pending'] ) : ?>
						<p class="muted"><?php smliser_esc_html_e( 'Your review is waiting to be approved. Submitting again updates it.' ); ?></p>
					<?php endif; ?>

					<div class="app-review-form_field">
						<span class="app-review-form_label"><?php smliser_esc_html_e( 'Your rating' ); ?></span>
						<div class="app-review-form_stars">
							<?php for ( $star = 5; $star >= 1; $star-- ) : ?>
								<input type="radio" id="review-rating-<?php echo escAttr( (string) $star ); ?>" name="rating" value="<?php echo escAttr( (string) $star ); ?>"<?php checked( $star, (int) ( $review_own['rating'] ?? 0 ), true ); ?> required>
								<label for="review-rating-<?php echo escAttr( (string) $star ); ?>" title="<?php echo escAttr( sprintf( smliser__( '%d stars' ), $star ) ); ?>">
									<span class="app-star" aria-hidden="true">&#9733;</span>
									<span class="screen-reader-text"><?php echo escHtml( sprintf( smliser__( '%d stars' ), $star ) ); ?></span>
								</label>
							<?php endfor; ?>
						</div>
					</div>

					<p class="app-review-form_field">
						<label for="review-title"><?php smliser_esc_html_e( 'Title' ); ?> <span class="muted">(<?php smliser_esc_html_e( 'optional' ); ?>)</span></label>
						<input type="text" id="review-title" name="title" maxlength="200" value="<?php echo escAttr( (string) ( $review_own['title'] ?? '' ) ); ?>">
					</p>

					<p class="app-review-form_field">
						<label for="review-content"><?php smliser_esc_html_e( 'Your review' ); ?> <span class="muted">(<?php smliser_esc_html_e( 'optional' ); ?>)</span></label>
						<textarea id="review-content" name="content" rows="5" maxlength="5000"><?php echo (string) ( $review_own['content'] ?? '' ); // phpcs:ignore -- sanitized HTML, the editor consumes it raw. ?></textarea>
					</p>

					<?php if ( $review_form['guest'] ) : ?>
						<p class="app-review-form_field">
							<label for="review-author-name"><?php smliser_esc_html_e( 'Your name' ); ?></label>
							<input type="text" id="review-author-name" name="author_name" maxlength="100" required>
						</p>
						<p class="app-review-form_field">
							<label for="review-author-email"><?php smliser_esc_html_e( 'Your email' ); ?></label>
							<input type="email" id="review-author-email" name="author_email" maxlength="190" required>
							<small class="muted"><?php smliser_esc_html_e( 'Only a scrambled version of your address is stored, to keep one review per person. It is never shown publicly.' ); ?></small>
						</p>
					<?php endif; ?>

					<p>
						<button type="submit" class="btn btn-accent"><?php echo null !== $review_own ? escHtml( smliser__( 'Update review' ) ) : smliser_esc_html__( 'Submit review' ); ?></button>
					</p>
				</form>
			<?php else : ?>
				<p class="muted">
					<?php smliser_esc_html_e( 'Sign in to review this app.' ); ?>
					<a href="<?php echo escUrl( $review_form['signin_url'] ); ?>"><?php smliser_esc_html_e( 'Sign in' ); ?></a>
				</p>
			<?php endif; ?>
		</section>
<?php break; ?>
<?php endswitch; ?>
	</div>

	<aside class="app-aside">
		<dl class="facts">
			<div><dt><?php smliser_esc_html_e( 'Type' ); ?></dt><dd><a href="<?php echo escUrl( $type['url'] ); ?>"><?php echo escHtml( $type['label'] ); ?></a></dd></div>

			<?php if ( '' !== $card['version'] ) : ?>
				<div><dt><?php smliser_esc_html_e( 'Version' ); ?></dt><dd><code><?php echo escHtml( $card['version'] ); ?></code></dd></div>
			<?php endif; ?>

			<div><dt><?php smliser_esc_html_e( 'Updated' ); ?></dt><dd><time datetime="<?php echo escAttr( $card['updated']->format( DATE_ATOM ) ); ?>"><?php echo escHtml( $card['updated']->format( 'M j, Y' ) ); ?></time></dd></div>

			<?php if ( $this->has_partial( $details_partial ) ) : ?>
				<?php $this->partial( $details_partial, [ 'app' => $app ] ); ?>
			<?php endif; ?>

			<?php if ( '' !== $license['license'] ) : ?>
				<div>
					<dt><?php smliser_esc_html_e( 'License' ); ?></dt>
					<dd>
						<?php if ( '' !== $license['license_uri'] ) : ?>
							<a href="<?php echo escUrl( $license['license_uri'] ); ?>" rel="noopener"><?php echo escHtml( $license['license'] ); ?></a>
						<?php else : ?>
							<?php echo escHtml( $license['license'] ); ?>
						<?php endif; ?>
					</dd>
				</div>
			<?php endif; ?>
		</dl>

		<?php if ( [] !== $tags ) : ?>
			<ul class="tags" aria-label="<?php smliser_esc_attr_e( 'Tags' ); ?>">
				<?php foreach ( $tags as $tag ) : ?>
					<li><?php echo escHtml( $tag ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</aside>
</div>
<?php $this->slot( 'pages.repository.app.after-content', [ 'view' => $this->view() ] + $this->view()->get_data() ); ?>
