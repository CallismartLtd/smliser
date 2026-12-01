<?php
/**
 * Sitemap page class file.
 *
 * @author  Callistus Nwachukwu
 * @package SmartLicenseServer\Sitemap
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Sitemap;

use DateTimeInterface;

/**
 * The sitemap as an HTML page, for people opening it in a browser.
 *
 * Browsers no longer apply XSL stylesheets reliably (Chrome removed XSLT),
 * so the readable view is rendered here instead. Crawlers keep getting the
 * XML; see SitemapController::wants_html().
 */
final class SitemapPage {

	/**
	 * Renders the page.
	 *
	 * @param bool   $is_index Whether this is the index (a list of sitemaps).
	 * @param array<int, array{loc: string, lastmod?: DateTimeInterface|null}> $entries
	 * @param string $home     Home page URL.
	 * @param string $index    Sitemap index URL.
	 * @param string $raw      URL of this sitemap as XML.
	 * @return string
	 */
	public static function render( bool $is_index, array $entries, string $home, string $index, string $raw ) : string {
		$rows = '';
		$n    = 0;

		foreach ( $entries as $entry ) {
			$loc     = (string) ( $entry['loc'] ?? '' );
			$lastmod = $entry['lastmod'] ?? null;

			if ( ! SitemapXml::is_valid_loc( $loc ) ) {
				continue;
			}

			$rows .= sprintf(
				'<tr><td class="num">%d</td><td class="loc"><a href="%s">%s</a></td><td class="date">%s</td></tr>',
				++$n,
				escUrl( $loc ),
				escHtml( $loc ),
				$lastmod instanceof DateTimeInterface ? escHtml( $lastmod->format( 'Y-m-d H:i' ) ) : ''
			);
		}

		$title = smliser_esc_html__( 'XML Sitemap' );
		$intro = $is_index
			? smliser_esc_html__( 'This index lists every sitemap of this site. Search engines read the XML; this view is for people.' )
			: smliser_esc_html__( 'The pages in this sitemap. Search engines read the XML; this view is for people.' );
		$stat  = $is_index ? smliser_esc_html__( 'Sitemaps' ) : smliser_esc_html__( 'URLs' );
		$col   = $is_index ? smliser_esc_html__( 'Sitemap' ) : smliser_esc_html__( 'URL' );
		$nav   = $is_index ? '' : sprintf( '<a href="%s">%s</a>', escUrl( $index ), smliser_esc_html__( 'All sitemaps' ) );
		$nav .= sprintf(
			'<a href="%s">%s</a><a href="%s">%s</a>',
			escUrl( $raw ),
			smliser_esc_html__( 'View XML' ),
			escUrl( $home ),
			smliser_esc_html__( 'Home' )
		);
		$modified = smliser_esc_html__( 'Last modified' );
		$sort     = smliser_esc_html__( 'Select a column heading to sort by it.' );

		return <<<HTML
<!doctype html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, follow">
<title>{$title}</title>
<style>
:root { --bg:#f6f7fb; --card:#fff; --text:#1d2330; --muted:#667085; --line:#e4e7ec; --accent:#3b5bdb; --accent-soft:#edf1ff; }
@media (prefers-color-scheme: dark) { :root { --bg:#0f1218; --card:#171b24; --text:#e6e8ee; --muted:#98a2b3; --line:#262c38; --accent:#8ea2ff; --accent-soft:#1d2440; } }
* { box-sizing:border-box; }
body { margin:0; background:var(--bg); color:var(--text); font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
.wrap { max-width:1100px; margin:0 auto; padding:40px 20px 64px; }
header { display:flex; flex-wrap:wrap; gap:16px; align-items:flex-end; justify-content:space-between; margin-bottom:24px; }
h1 { margin:0 0 6px; font-size:28px; letter-spacing:-.01em; }
p.intro { margin:0; color:var(--muted); max-width:640px; }
.side { display:flex; flex-wrap:wrap; gap:16px; align-items:center; }
a { color:var(--accent); text-decoration:none; }
a:hover { text-decoration:underline; }
.stat { display:inline-flex; gap:8px; align-items:baseline; background:var(--accent-soft); color:var(--accent); border-radius:999px; padding:6px 14px; font-weight:600; }
.card { background:var(--card); border:1px solid var(--line); border-radius:14px; overflow:hidden; }
table { width:100%; border-collapse:collapse; }
th, td { text-align:left; padding:12px 18px; border-bottom:1px solid var(--line); }
tbody tr:last-child td { border-bottom:0; }
th { font-size:12px; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); cursor:pointer; user-select:none; white-space:nowrap; }
th[aria-sort="ascending"]::after { content:" \\2191"; }
th[aria-sort="descending"]::after { content:" \\2193"; }
tbody tr:hover { background:var(--accent-soft); }
td.num { color:var(--muted); width:56px; font-variant-numeric:tabular-nums; }
td.date { color:var(--muted); white-space:nowrap; width:200px; font-variant-numeric:tabular-nums; }
td.loc { word-break:break-all; }
.hint { color:var(--muted); font-size:13px; margin:12px 2px 0; }
</style>
</head>
<body>
<div class="wrap">
<header>
<div><h1>{$title}</h1><p class="intro">{$intro}</p></div>
<div class="side"><span class="stat">{$stat} {$n}</span>{$nav}</div>
</header>
<div class="card">
<table id="sitemap">
<thead><tr><th data-type="num">#</th><th>{$col}</th><th>{$modified}</th></tr></thead>
<tbody>{$rows}</tbody>
</table>
</div>
<p class="hint">{$sort}</p>
</div>
<script>
(function () {
	var table = document.getElementById('sitemap');
	var heads = table.tHead.rows[0].cells;
	Array.prototype.forEach.call(heads, function (th, col) {
		th.tabIndex = 0;
		function sort() {
			var dir = 'ascending' === th.getAttribute('aria-sort') ? 'descending' : 'ascending';
			Array.prototype.forEach.call(heads, function (h) { h.removeAttribute('aria-sort'); });
			th.setAttribute('aria-sort', dir);
			var body = table.tBodies[0];
			var rows = Array.prototype.slice.call(body.rows);
			var num = 'num' === th.getAttribute('data-type');
			rows.sort(function (a, b) {
				var x = a.cells[col].textContent.trim(), y = b.cells[col].textContent.trim();
				var r = num ? x - y : x.localeCompare(y);
				return 'ascending' === dir ? r : -r;
			});
			rows.forEach(function (r) { body.appendChild(r); });
		}
		th.addEventListener('click', sort);
		th.addEventListener('keydown', function (e) { if ('Enter' === e.key || ' ' === e.key) { e.preventDefault(); sort(); } });
	});
})();
</script>
</body>
</html>
HTML;
	}
}
