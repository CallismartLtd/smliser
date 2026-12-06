<?php
/**
 * The default sender address is valid for every site host.
 */

declare( strict_types = 1 );

namespace SmartLicenseServer\Tests\Email;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SmartLicenseServer\Email\EmailProvidersRegistry;

final class DefaultSenderTest extends TestCase {

	public static function hosts() : array {
		return [
			'domain'         => [ 'licenses.example.com', 'smliser@licenses.example.com' ],
			'upper case'     => [ 'Licenses.Example.COM', 'smliser@licenses.example.com' ],
			'ipv4'           => [ '127.0.0.1', 'smliser@[127.0.0.1]' ],
			'ipv6'           => [ '::1', 'smliser@[IPv6:::1]' ],
			'bracketed ipv6' => [ '[2001:db8::1]', 'smliser@[IPv6:2001:db8::1]' ],
			'localhost'      => [ 'localhost', 'smliser@localhost.localdomain' ],
			'intranet name'  => [ 'licenses', 'smliser@licenses.localdomain' ],
			'empty'          => [ '', 'smliser@localhost.localdomain' ],
		];
	}

	#[DataProvider( 'hosts' )]
	public function test_the_sender_for_a_host( string $host, string $expected ) : void {
		$sender = EmailProvidersRegistry::sender_for_host( $host );

		$this->assertSame( $expected, $sender );
		$this->assertNotFalse( filter_var( $sender, FILTER_VALIDATE_EMAIL ), $sender . ' is not a valid address.' );
	}
}
