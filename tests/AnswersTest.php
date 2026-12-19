<?php
/**
 * Answers tests.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCommerce\IpLookup\Answers;
use SugarCommerce\IpLookup\Models\Answer;
use SugarCommerce\IpLookup\Tests\Support\FakeProvider;
use WP_Error;

/**
 * Answers kept between requests, without the address.
 */
final class AnswersTest extends TestCase {

	/**
	 * A home broadband address.
	 */
	private const string IP = '81.2.69.142';

	/**
	 * @return void
	 */
	protected function setUp(): void {
		ipl_reset();
		Answers::reset();
	}

	/**
	 * Asked once a request, and once a day.
	 *
	 * @return void
	 */
	public function test_an_address_is_asked_about_once(): void {
		$provider = new FakeProvider();
		$answers  = new Answers( 'test_' );

		$this->assertSame( 'AS2856', $answers->ask( $provider, self::IP )->asn );
		$answers->ask( $provider, self::IP );
		Answers::reset();
		$this->assertSame( 'AS2856', $answers->ask( $provider, self::IP )->asn, 'Kept for the next request.' );

		$this->assertSame( array( self::IP ), $provider->asked );

		ipl_advance( DAY_IN_SECONDS );
		Answers::reset();
		$answers->ask( $provider, self::IP );

		$this->assertCount( 2, $provider->asked, 'Asked again once the day is over.' );
	}

	/**
	 * Neither the transient's name nor what it holds gives the address
	 * away -- not even as a plain hash of it.
	 *
	 * @return void
	 */
	public function test_nothing_kept_gives_the_address_away(): void {
		( new Answers( 'test_' ) )->ask( new FakeProvider(), self::IP );

		$this->assertCount( 1, $GLOBALS['ipl_transients'] );

		$name = (string) array_key_first( $GLOBALS['ipl_transients'] );
		$kept = serialize( $GLOBALS['ipl_transients'][ $name ]['value'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- what is stored.

		$this->assertStringStartsWith( 'test_', $name );
		$this->assertStringNotContainsString( self::IP, $name . $kept );

		foreach ( array( 'md5', 'sha1', 'sha256' ) as $algorithm ) {
			$this->assertStringNotContainsString( substr( hash( $algorithm, self::IP ), 0, 12 ), $name );
			$this->assertStringNotContainsString( substr( hash( $algorithm, 'fake||' . self::IP ), 0, 12 ), $name );
		}
	}

	/**
	 * An IPv6 visitor is their /64.
	 *
	 * @return void
	 */
	public function test_an_ipv6_visitor_is_their_slash_64(): void {
		$provider = new FakeProvider();
		$answers  = new Answers( 'test_' );

		$answers->ask( $provider, '2a00:1450:4009:820::1' );
		Answers::reset();
		$this->assertTrue( $answers->ask( $provider, '2a00:1450:4009:820::2' )->ok() );
		$this->assertCount( 1, $provider->asked, 'The same /64.' );

		$answers->ask( $provider, '2a00:1450:4009:821::1' );
		$this->assertCount( 2, $provider->asked, 'Another /64.' );
	}

	/**
	 * A failure is the service's: kept a minute whoever was asked about,
	 * then asked again.
	 *
	 * @return void
	 */
	public function test_a_failure_is_kept_for_the_service(): void {
		$provider = ( new FakeProvider() )->then( new WP_Error( 'down', 'Bad gateway' ) );
		$answers  = new Answers( 'test_' );

		$this->assertSame( Answer::UNAVAILABLE, $answers->ask( $provider, self::IP )->status );

		Answers::reset();
		$next = $answers->ask( $provider, '1.1.1.1' );

		$this->assertSame( Answer::UNAVAILABLE, $next->status );
		$this->assertSame( 'Bad gateway', $next->reason );
		$this->assertCount( 1, $provider->asked, 'Nobody waits on a service that just failed.' );

		ipl_advance( MINUTE_IN_SECONDS );
		Answers::reset();

		$this->assertTrue( $answers->ask( $provider, '1.1.1.1' )->ok() );
		$this->assertTrue( $answers->ask( $provider, self::IP )->ok() );
		$this->assertCount( 3, $provider->asked );
	}

	/**
	 * A service that names the address in its error is kept without it;
	 * one that throws is a failure too.
	 *
	 * @return void
	 */
	public function test_an_error_is_kept_without_the_address(): void {
		$provider = ( new FakeProvider() )
			->then( new WP_Error( 'x', 'No lookups left for ' . self::IP . ' today.' ) )
			->then( new RuntimeException( 'Timed out asking about 1.1.1.1' ) );
		$answers  = new Answers( 'test_' );

		$this->assertSame( 'No lookups left for the address today.', $answers->ask( $provider, self::IP )->reason );

		ipl_advance( MINUTE_IN_SECONDS );
		Answers::reset();
		$thrown = $answers->ask( $provider, '1.1.1.1' );

		$this->assertSame( Answer::UNAVAILABLE, $thrown->status );
		$this->assertSame( 'Timed out asking about the address', $thrown->reason );
		$this->assertStringNotContainsString( '1.1.1.1', serialize( $GLOBALS['ipl_transients'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- what is stored.
	}

	/**
	 * kept() sends nothing: what was kept, or not asked.
	 *
	 * @return void
	 */
	public function test_kept_sends_nothing(): void {
		$provider = new FakeProvider();
		$answers  = new Answers( 'test_' );

		$this->assertSame( Answer::NOT_ASKED, $answers->kept( $provider, self::IP )->status );
		$this->assertSame( array(), $provider->asked );

		$answers->ask( $provider, self::IP );
		Answers::reset();

		$this->assertSame( 'AS2856', $answers->kept( $provider, self::IP )->asn );
		$this->assertCount( 1, $provider->asked );
	}

	/**
	 * The caller can stop a request -- a limit of its own spent -- and
	 * nothing is kept for it.
	 *
	 * @return void
	 */
	public function test_the_caller_can_hold_a_request_back(): void {
		$provider = new FakeProvider();
		$answers  = new Answers( 'test_' );

		$this->assertSame( Answer::NOT_ASKED, $answers->ask( $provider, self::IP, static fn(): bool => false )->status );
		$this->assertSame( array(), $provider->asked );
		$this->assertSame( array(), $GLOBALS['ipl_transients'] );

		$this->assertTrue( $answers->ask( $provider, self::IP, static fn(): bool => true )->ok() );

		Answers::reset();
		$this->assertTrue( $answers->ask( $provider, self::IP, static fn(): bool => false )->ok(), 'What was kept needs no request.' );
	}

	/**
	 * No address, or one no service knows, is skipped without a request.
	 *
	 * @return void
	 */
	public function test_nothing_to_ask_about(): void {
		$provider = new FakeProvider();
		$answers  = new Answers( 'test_' );

		$this->assertSame( 'There was no IP address to look up.', $answers->ask( $provider, '' )->reason );
		$this->assertSame( 'There was no IP address to look up.', $answers->ask( $provider, 'not an address' )->reason );
		$this->assertSame( Answer::SKIPPED, $answers->ask( $provider, '192.168.1.10' )->status );
		$this->assertSame( Answer::SKIPPED, $answers->ask( $provider, '::1' )->status );
		$this->assertSame( array(), $provider->asked );
	}

	/**
	 * Two plans, or two callers, do not share answers.
	 *
	 * @return void
	 */
	public function test_keys_and_prefixes_keep_apart(): void {
		$free = new FakeProvider( 'ipinfo' );
		$paid = new FakeProvider( 'ipinfo', 'secret' );

		( new Answers( 'one_' ) )->ask( $free, self::IP );
		( new Answers( 'one_' ) )->ask( $paid, self::IP );
		( new Answers( 'two_' ) )->ask( $free, self::IP );

		$this->assertCount( 2, $free->asked );
		$this->assertCount( 1, $paid->asked );
	}
}
