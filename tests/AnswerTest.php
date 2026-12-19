<?php
/**
 * Answer tests.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\IpLookup\Capabilities;
use SugarCommerce\IpLookup\Models\Answer;
use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Tests\Support\FakeProvider;
use WP_Error;

/**
 * What is kept of a lookup.
 */
final class AnswerTest extends TestCase {

	/**
	 * The network, who runs it, the country, the connections and the
	 * score are kept -- and nothing that places the person.
	 *
	 * @return void
	 */
	public function test_it_keeps_what_rules_read_and_not_the_address(): void {
		$answer = Answer::from_result( FakeProvider::british( 'ipinfo', '81.2.69.142' ) );

		$this->assertTrue( $answer->ok() );
		$this->assertSame( 'ipinfo', $answer->provider );
		$this->assertSame( 'AS2856', $answer->asn );
		$this->assertSame( 'British Telecommunications PLC', $answer->isp );
		$this->assertSame( 'GB', $answer->country );
		$this->assertSame( 40, $answer->risk );

		$kept = serialize( $answer->to_array() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- what would be stored.

		$this->assertStringNotContainsString( '81.2.69.142', $kept );
		$this->assertStringNotContainsString( 'Leeds', $kept );
		$this->assertStringNotContainsString( '53.8', $kept );
	}

	/**
	 * A kind of connection the service did not mention is not said, and
	 * only a yes is a connection.
	 *
	 * @return void
	 */
	public function test_a_connection_not_said_is_null(): void {
		$answer = Answer::from_result( FakeProvider::british( 'ipinfo', '81.2.69.142' ) );

		$this->assertSame(
			array(
				'vpn'     => false,
				'proxy'   => true,
				'tor'     => null,
				'hosting' => null,
			),
			$answer->flags
		);
		$this->assertSame( array( 'proxy' ), $answer->connections() );
	}

	/**
	 * Who runs the network is the organisation where the service names no
	 * ISP, and is cut to a length.
	 *
	 * @return void
	 */
	public function test_the_organisation_stands_in_for_the_isp(): void {
		$answer = Answer::from_result( new Result( 'x', '8.8.8.8', array( 'organisation' => str_repeat( 'Google ', 30 ) ) ) );

		$this->assertStringStartsWith( 'Google Google', $answer->isp );
		$this->assertSame( 100, mb_strlen( $answer->isp ) );
	}

	/**
	 * What was kept comes back as it went.
	 *
	 * @return void
	 */
	public function test_it_comes_back_as_it_was_kept(): void {
		$answer = Answer::from_result( FakeProvider::british( 'ipinfo', '81.2.69.142' ) );

		$this->assertEquals( $answer, Answer::from_array( $answer->to_array() ) );
		$this->assertEquals( Answer::not_asked( 'proxycheck' ), Answer::from_array( Answer::not_asked( 'proxycheck' )->to_array() ) );
	}

	/**
	 * What was kept is checked again on the way out: anybody with the
	 * database could have changed it.
	 *
	 * @return void
	 */
	public function test_what_was_kept_is_checked_again(): void {
		$this->assertNull( Answer::from_array( 'ok' ) );
		$this->assertNull( Answer::from_array( array( 'status' => 'yes' ) ) );

		$answer = Answer::from_array(
			array(
				'status'   => 'ok',
				'provider' => 'IP Info!',
				'reason'   => '',
				'asn'      => 'AS0015169',
				'isp'      => '<b>Google</b>',
				'country'  => 'XX',
				'flags'    => array(
					'vpn'   => 'yes',
					'proxy' => true,
				),
				'risk'     => 500,
			)
		);

		$this->assertSame( 'ipinfo', $answer->provider );
		$this->assertSame( 'AS15169', $answer->asn );
		$this->assertSame( 'Google', $answer->isp );
		$this->assertSame( '', $answer->country, 'No country has that code.' );
		$this->assertNull( $answer->flags['vpn'], 'Only true or false is an answer.' );
		$this->assertTrue( $answer->flags['proxy'] );
		$this->assertSame( 100, $answer->risk );

		$this->assertSame( '', Answer::from_array( array(
			'status' => 'ok',
			'asn' => 'AS1; DROP',
		) )->asn );
	}

	/**
	 * No answer has a reason and nothing else, the reason plain and short.
	 *
	 * @return void
	 */
	public function test_no_answer_has_a_reason(): void {
		$down = Answer::unavailable( 'ipinfo', new WP_Error( 'x', '<img src=x onerror=alert(1)>Bad gateway' ) );

		$this->assertSame( Answer::UNAVAILABLE, $down->status );
		$this->assertSame( 'Bad gateway', $down->reason );
		$this->assertFalse( $down->ok() );
		$this->assertSame( '', $down->asn );
		$this->assertSame( array(), $down->connections() );
		$this->assertSame( 200, mb_strlen( Answer::skipped( 'ipinfo', str_repeat( 'é', 300 ) )->reason ) );
		$this->assertSame( Answer::NOT_ASKED, Answer::not_asked()->status );
	}

	/**
	 * Each question Capabilities asks, answered or not.
	 *
	 * @return void
	 */
	public function test_said_answers_each_question(): void {
		$said = Answer::from_result( FakeProvider::british( 'ipinfo', '81.2.69.142' ) )->said();

		$this->assertSame( array_keys( Capabilities::labels() ), array_keys( $said ) );
		$this->assertSame( 'AS2856', $said[ Capabilities::NETWORK ] );
		$this->assertTrue( $said[ Capabilities::PROXY ] );
		$this->assertNull( $said[ Capabilities::TOR ] );
		$this->assertSame( 40, $said[ Capabilities::RISK ] );
		$this->assertSame( 'GB', $said[ Capabilities::COUNTRY ] );
		$this->assertSame( array( null ), array_values( array_unique( Answer::not_asked()->said() ) ) );
	}

	/**
	 * The kinds of connection have the names Capabilities gives them.
	 *
	 * @return void
	 */
	public function test_connection_names(): void {
		$this->assertSame( Answer::CONNECTIONS, array_keys( Answer::connection_names() ) );
		$this->assertSame( 'Data centre', Answer::connection_names()['hosting'] );
	}
}
