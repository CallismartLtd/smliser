<?php
/**
 * The client dashboard's app transfers page offers only the answers the user may give.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\ClientDashboard;

use PHPUnit\Framework\TestCase;

final class TransfersTemplateTest extends TestCase {

	private const TEMPLATE = __DIR__ . '/../../themes/default/templates/pages/client/transfers.php';

	/**
	 * @param array<string, mixed> $vars
	 */
	private function render( array $vars ) : string {
		$vars += [
			'incoming' => [],
			'outgoing' => [],
			'link'     => null,
			'actions'  => [ 'accept' => 'ACC', 'decline' => 'DEC', 'cancel' => 'CAN', 'switch' => 'SW' ],
		];

		$template = self::TEMPLATE;
		$theme = new class {
			/** @param array<string, mixed> $context */
			public function slot( string $name, array $context = [] ) : void {}

			public function view() : object {
				return new class {
					/** @return array<string, mixed> */
					public function get_data() : array {
						return [];
					}
				};
			}
		};

		return ( function () use ( $template, $vars ) : string {
			extract( $vars );
			ob_start();
			require $template;

			return (string) ob_get_clean();
		} )->call( $theme );
	}

	private static function incoming( bool $can_respond ) : array {
		return [ 'id' => 7, 'app_name' => 'Demo <b>', 'app_type' => 'Plugin', 'from' => 'Jane <i>', 'to' => 'Acme', 'expires' => 'soon', 'can_respond' => $can_respond, 'highlight' => true ];
	}

	public function test_the_recipient_can_accept_or_decline() : void {
		$html = $this->render( [ 'incoming' => [ self::incoming( true ) ] ] );

		$this->assertStringContainsString( 'action="ACC"', $html );
		$this->assertStringContainsString( 'action="DEC"', $html );
		$this->assertStringContainsString( 'name="transfer_id" value="7"', $html );
		$this->assertStringNotContainsString( 'Demo <b>', $html );
		$this->assertStringNotContainsString( 'Jane <i>', $html );
	}

	public function test_a_member_without_the_capability_only_sees_the_offer() : void {
		$html = $this->render( [ 'incoming' => [ self::incoming( false ) ] ] );

		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'Demo &lt;b&gt;', $html );
	}

	public function test_a_link_for_another_context_offers_to_switch() : void {
		$html = $this->render( [ 'link' => [ 'state' => 'switch', 'context' => 'organization:20', 'name' => 'Acme' ] ] );

		$this->assertStringContainsString( 'action="SW"', $html );
		$this->assertStringContainsString( 'value="organization:20"', $html );

		$this->assertStringNotContainsString( 'action="SW"', $this->render( [ 'link' => [ 'state' => 'invalid' ] ] ) );
	}

	public function test_the_sender_can_cancel() : void {
		$outgoing = [ 'id' => 9, 'app_name' => 'Demo', 'app_type' => 'Plugin', 'to' => 'Acme', 'expires' => 'soon', 'app_url' => 'https://example.test/app', 'can_cancel' => true ];

		$this->assertStringContainsString( 'action="CAN"', $this->render( [ 'outgoing' => [ $outgoing ] ] ) );
		$this->assertStringNotContainsString( 'action="CAN"', $this->render( [ 'outgoing' => [ [ 'can_cancel' => false ] + $outgoing ] ] ) );
	}
}
