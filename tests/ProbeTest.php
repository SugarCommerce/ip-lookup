<?php
/**
 * Probe tests.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCommerce\IpLookup\Models\Answer;
use SugarCommerce\IpLookup\Probe;
use SugarCommerce\IpLookup\Tests\Support\FakeProvider;
use WP_Error;

/**
 * Checking a provider's key.
 */
final class ProbeTest extends TestCase {

	/**
	 * It asks about the probe's address and says what came back, and how
	 * quickly.
	 *
	 * @return void
	 */
	public function test_it_asks_about_the_probe_address(): void {
		$provider = new FakeProvider( 'ipinfo' );
		$probe    = Probe::run( $provider );

		$this->assertSame( array( '8.8.8.8' ), $provider->asked );
		$this->assertTrue( $probe['answer']->ok() );
		$this->assertSame( 'AS2856', $probe['answer']->said()['network'] );
		$this->assertGreaterThanOrEqual( 0.0, $probe['seconds'] );
	}

	/**
	 * A refusal, or a throw, is unavailable with the service's reason.
	 *
	 * @return void
	 */
	public function test_a_failure_says_why(): void {
		$refused = Probe::run( ( new FakeProvider( 'ipqualityscore' ) )->then( new WP_Error( 'key', 'Invalid API key.' ) ) )['answer'];
		$thrown  = Probe::run( ( new FakeProvider() )->then( new RuntimeException( 'Could not resolve host' ) ) )['answer'];

		$this->assertSame( Answer::UNAVAILABLE, $refused->status );
		$this->assertSame( 'ipqualityscore', $refused->provider );
		$this->assertSame( 'Invalid API key.', $refused->reason );
		$this->assertSame( 'Could not resolve host', $thrown->reason );
	}
}
