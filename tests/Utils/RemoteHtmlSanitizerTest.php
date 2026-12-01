<?php
/**
 * HtmlSanitizer::sanitize_remote_html() tests.
 *
 * The admin shows a marketplace module's description (readme HTML from
 * another server) as HTML, so only a strict allowlist of elements and
 * attributes may survive.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Utils;

use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Utils\HtmlSanitizer;

final class RemoteHtmlSanitizerTest extends TestCase {

	private function clean( string $html ) : string {
		return new HtmlSanitizer()->sanitize_remote_html( $html );
	}

	public function test_keeps_readme_markup() : void {
		$html = '<h2>Install</h2><p>Run <code>composer</code>, <strong>then</strong> <em>enjoy</em>.</p>'
			. '<ul><li>One</li></ul><ol start="3"><li>Three</li></ol><blockquote><p>Quote</p></blockquote>'
			. '<table><thead><tr><th scope="col">A</th></tr></thead><tbody><tr><td colspan="2">B</td></tr></tbody></table>';

		$this->assertSame( $html, $this->clean( $html ) );
	}

	public function test_keeps_code_blocks_as_text() : void {
		$clean = $this->clean( "<pre><code class=\"language-php\">&lt;?php\n\techo '&lt;b&gt;';\n</code></pre>" );

		$this->assertSame( "<pre><code>&lt;?php\n\techo &#039;&lt;b&gt;&#039;;\n</code></pre>", $clean );
	}

	public function test_drops_scripts_and_embedded_content_with_their_contents() : void {
		$clean = $this->clean(
			'<p>a</p><script>alert(1)</script><style>p{}</style><iframe src="https://x.test"></iframe>'
			. '<object data="x"></object><embed src="x"><form action="https://x.test"><input name="q"><button>Go</button></form>'
			. '<svg><script>alert(2)</script></svg><template><p>t</p></template><noscript>n</noscript>'
		);

		$this->assertSame( '<p>a</p>', $clean );
	}

	public function test_drops_event_handlers_style_class_and_id() : void {
		$clean = $this->clean( '<p id="x" class="y" style="position:fixed" onclick="alert(1)" onmouseover="alert(2)">Hi</p>' );

		$this->assertSame( '<p>Hi</p>', $clean );
	}

	public function test_unwraps_unknown_elements_and_keeps_their_text() : void {
		$this->assertSame( '<p>a b</p>', $this->clean( '<div class="x"><p>a <span style="color:red">b</span></p></div>' ) );
	}

	public function test_links_keep_http_and_mailto_only_and_open_safely() : void {
		$clean = $this->clean(
			'<a href="https://example.com/a" target="_self" onclick="x()">ok</a>'
			. '<a href="javascript:alert(1)">js</a><a href="data:text/html,x">data</a>'
			. '<a href="/relative">rel</a><a href="mailto:me@example.com">mail</a>'
		);

		$this->assertStringContainsString( '<a href="https://example.com/a" rel="noopener noreferrer nofollow" target="_blank">ok</a>', $clean );
		$this->assertStringNotContainsString( 'javascript:', $clean );
		$this->assertStringNotContainsString( 'data:', $clean );
		$this->assertStringNotContainsString( '/relative', $clean );
		$this->assertStringNotContainsString( 'onclick', $clean );
		$this->assertStringNotContainsString( '_self', $clean );
		$this->assertStringContainsString( 'href="mailto:', $clean );
		$this->assertSame( 5, substr_count( $clean, 'rel="noopener noreferrer nofollow" target="_blank"' ) );
	}

	public function test_images_keep_http_sources_only() : void {
		$clean = $this->clean(
			'<img src="https://example.com/a.png" alt="A" onerror="x()" style="width:1px">'
			. '<img src="data:image/png;base64,AAAA" alt="B"><img src="javascript:alert(1)"><img src="/local.png">'
		);

		$this->assertStringContainsString( '<img src="https://example.com/a.png" alt="A" />', $clean );
		$this->assertStringNotContainsString( 'data:', $clean );
		$this->assertStringNotContainsString( 'javascript:', $clean );
		$this->assertStringNotContainsString( '/local.png', $clean );
		$this->assertStringNotContainsString( 'onerror', $clean );
		$this->assertStringNotContainsString( 'style', $clean );
	}

	public function test_long_descriptions_are_not_truncated() : void {
		$html = '<p>' . str_repeat( 'a', 50000 ) . '</p>';

		$this->assertSame( $html, $this->clean( $html ) );
	}
}
