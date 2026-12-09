<?php
/**
 * Capabilities tests.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\IpLookup\Capabilities;
use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Provider;
use SugarCommerce\IpLookup\Providers\AbuseIPDB;
use SugarCommerce\IpLookup\Providers\IPInfo;
use SugarCommerce\IpLookup\Providers\IPQualityScore;
use SugarCommerce\IpLookup\Providers\MinFraud;
use SugarCommerce\IpLookup\Providers\ProxyCheck;
use SugarCommerce\IpLookup\Tests\Support\FakeHttp;
use WP_Error;

/**
 * What each service says, in words -- and that it agrees with what each
 * provider's lookup() really fills in.
 */
final class CapabilitiesTest extends TestCase {

	/**
	 * @return void
	 */
	protected function setUp(): void {
		ipl_reset();
	}

	/**
	 * Each question a Result answers, by the capability it is.
	 *
	 * @param Result $result The answer.
	 *
	 * @return array<string, mixed>
	 */
	private static function answers( Result $result ): array {
		return array(
			Capabilities::NETWORK => $result->get_asn(),
			Capabilities::VPN     => $result->is_vpn(),
			Capabilities::PROXY   => $result->is_proxy(),
			Capabilities::TOR     => $result->is_tor(),
			Capabilities::HOSTING => $result->is_hosting(),
			Capabilities::RISK    => $result->get_risk_score(),
			Capabilities::COUNTRY => $result->get_country_code(),
		);
	}

	/**
	 * Every service is named, and says something about every question.
	 *
	 * @return void
	 */
	public function test_every_service_answers_every_question(): void {
		$this->assertSame( array( 'ipinfo', 'ipqualityscore', 'proxycheck', 'abuseipdb', 'minfraud' ), array_keys( Capabilities::services() ) );

		foreach ( array_keys( Capabilities::services() ) as $id ) {
			$this->assertSame( array_keys( Capabilities::labels() ), array_keys( Capabilities::of( $id ) ), $id );
			$this->assertNotSame( '', Capabilities::key_note( $id ), $id );

			foreach ( array_keys( Capabilities::labels() ) as $question ) {
				$this->assertNotSame( '', Capabilities::describe( $id, $question ) );
			}
		}
	}

	/**
	 * Who says what, and who needs a key.
	 *
	 * @return void
	 */
	public function test_who_says_what(): void {
		$this->assertTrue( Capabilities::offers( 'ipinfo', Capabilities::NETWORK ) );
		$this->assertTrue( Capabilities::offers( 'ipinfo', Capabilities::VPN ), 'On a paid plan.' );
		$this->assertFalse( Capabilities::offers( 'ipinfo', Capabilities::RISK ) );
		$this->assertFalse( Capabilities::offers( 'abuseipdb', Capabilities::NETWORK ) );
		$this->assertFalse( Capabilities::offers( 'abuseipdb', Capabilities::VPN ) );
		$this->assertTrue( Capabilities::offers( new ProxyCheck(), Capabilities::RISK ) );

		$this->assertStringContainsString( 'paid', Capabilities::describe( 'ipinfo', Capabilities::VPN ) );
		$this->assertStringContainsString( 'does not say', Capabilities::describe( 'abuseipdb', Capabilities::VPN ) );
		$this->assertStringContainsString( 'free one included', Capabilities::describe( 'proxycheck', Capabilities::TOR ) );

		$this->assertTrue( Capabilities::needs_key( 'ipqualityscore' ) );
		$this->assertTrue( Capabilities::needs_key( new AbuseIPDB() ) );
		$this->assertFalse( Capabilities::needs_key( 'ipinfo' ) );
		$this->assertFalse( Capabilities::needs_key( 'proxycheck' ) );

		$this->assertSame( '', Capabilities::score_note( 'ipinfo' ), 'No score, nothing to explain.' );
		$this->assertNotSame( '', Capabilities::score_note( 'ipqualityscore' ) );
	}

	/**
	 * A service of somebody's own is not known, rather than guessed at.
	 *
	 * @return void
	 */
	public function test_a_service_of_your_own_is_unknown(): void {
		$own = new class() implements Provider {

			public function get_id(): string {
				return 'mine';
			}

			public function get_name(): string {
				return 'Mine';
			}

			public function lookup( string $ip ): Result|WP_Error {
				return new Result( 'mine', $ip );
			}
		};

		$this->assertSame( array( Capabilities::UNKNOWN ), array_values( array_unique( Capabilities::of( $own ) ) ) );
		$this->assertFalse( Capabilities::offers( $own, Capabilities::NETWORK ) );
		$this->assertFalse( Capabilities::needs_key( $own ) );
		$this->assertSame( '', Capabilities::key_note( $own ) );
		$this->assertSame( 'Not known for this service.', Capabilities::describe( $own, Capabilities::VPN ) );
	}

	/**
	 * What is said is what the lookups do: a question a service never
	 * answers stays empty in its fullest answer, and one it answers on
	 * every plan is there in a free one.
	 *
	 * @return void
	 */
	public function test_it_agrees_with_the_lookups(): void {
		// IPinfo's free answer: the network and the country, nothing private.
		FakeHttp::json(
			array(
				'ip'      => '8.8.8.8',
				'org'     => 'AS15169 Google LLC',
				'country' => 'US',
			)
		);
		$this->assertAgrees( 'ipinfo', ( new IPInfo( 'token' ) )->lookup( '8.8.8.8' ), true );

		FakeHttp::json(
			array(
				'success'         => true,
				'fraud_score'     => 90,
				'proxy'           => true,
				'vpn'             => false,
				'tor'             => false,
				'country_code'    => 'NL',
				'ASN'             => 60781,
				'connection_type' => 'Data Center',
			)
		);
		$this->assertAgrees( 'ipqualityscore', ( new IPQualityScore( 'k' ) )->lookup( '8.8.8.8' ) );

		FakeHttp::json(
			array(
				'status'  => 'ok',
				'8.8.8.8' => array(
					'proxy'   => 'yes',
					'type'    => 'VPN',
					'risk'    => 66,
					'asn'     => 'AS16276',
					'country' => 'France',
					'isocode' => 'FR',
					'network' => array( 'type' => 'Hosting' ),
				),
			)
		);
		$this->assertAgrees( 'proxycheck', ( new ProxyCheck( 'k' ) )->lookup( '8.8.8.8' ) );

		FakeHttp::json(
			array(
				'data' => array(
					'abuseConfidenceScore' => 75,
					'countryCode'          => 'DE',
					'usageType'            => 'Data Center/Web Hosting/Transit',
					'isTor'                => false,
					'isp'                  => 'Hetzner',
				),
			)
		);
		$this->assertAgrees( 'abuseipdb', ( new AbuseIPDB( 'key' ) )->lookup( '8.8.8.8' ) );

		// minFraud's Score tier: the risk, nothing the dearer tiers say.
		FakeHttp::json(
			array(
				'risk_score' => 12.5,
				'ip_address' => array( 'risk' => 20 ),
			)
		);
		$this->assertAgrees( 'minfraud', ( new MinFraud( '1', 'k' ) )->lookup( '8.8.8.8' ), true );

		FakeHttp::json(
			array(
				'risk_score' => 12.5,
				'ip_address' => array(
					'risk'    => 20,
					'country' => array( 'iso_code' => 'DE' ),
					'traits'  => array( 'autonomous_system_number' => 24940 ),
				),
			)
		);
		$this->assertAgrees( 'minfraud', ( new MinFraud( '1', 'k', array( 'tier' => 'insights' ) ) )->lookup( '8.8.8.8' ) );
		$this->assertSame( 'Only on the Insights and Factors tiers of MaxMind minFraud.', Capabilities::describe( 'minfraud', Capabilities::VPN ) );
		$this->assertTrue( Capabilities::needs_key( 'minfraud' ) );
	}

	/**
	 * Assert a lookup answers what its capabilities say.
	 *
	 * @param string          $id   The service.
	 * @param Result|WP_Error $said What it answered.
	 * @param bool            $free Whether the answer was a free plan's,
	 *                              which has no `paid` answer.
	 *
	 * @return void
	 */
	private function assertAgrees( string $id, Result|WP_Error $said, bool $free = false ): void {
		$this->assertInstanceOf( Result::class, $said, $id );

		$answers = self::answers( $said );

		foreach ( Capabilities::of( $id ) as $question => $level ) {
			if ( Capabilities::NO === $level || ( $free && Capabilities::PAID === $level ) ) {
				$this->assertNull( $answers[ $question ], $id . ' never says ' . $question );
			}

			if ( Capabilities::YES === $level ) {
				$this->assertNotNull( $answers[ $question ], $id . ' says ' . $question . ' on every plan' );
			}
		}
	}
}
