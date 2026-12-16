<?php
/**
 * MaxMind minFraud tests.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests\Providers;

use PHPUnit\Framework\TestCase;
use SugarCommerce\IpLookup\Models\MinFraud\Response;
use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Providers\MinFraud;
use SugarCommerce\IpLookup\Tests\Support\FakeHttp;

/**
 * The request a checkout makes, the answers each tier gives, caching, and
 * failures.
 */
final class MinFraudTest extends TestCase {

	/**
	 * @return void
	 */
	protected function setUp(): void {
		ipl_reset();
	}

	/**
	 * An Insights answer, shaped as MaxMind documents it.
	 *
	 * @return array
	 */
	private static function insights(): array {
		return array(
			'id'                => '5bc5d6c2-b2c8-40af-87f4-6d61af86b6ae',
			'risk_score'        => 42.5,
			'funds_remaining'   => 25.0,
			'queries_remaining' => 5000,
			'ip_address'        => array(
				'risk'    => 61.0,
				'country' => array( 'iso_code' => 'nl' ),
				'traits'  => array(
					'is_anonymous'             => true,
					'is_anonymous_vpn'         => true,
					'is_hosting_provider'      => true,
					'autonomous_system_number' => 60781,
					'isp'                      => 'LeaseWeb',
					'organization'             => 'LeaseWeb Netherlands',
					'user_type'                => 'hosting',
				),
			),
			'email'             => array(
				'is_disposable' => true,
				'is_free'       => false,
				'is_high_risk'  => true,
				'first_seen'    => '2026-11-30',
			),
			'billing_address'   => array(
				'is_in_ip_country'        => false,
				'distance_to_ip_location' => 5465,
			),
			'credit_card'       => array(
				'is_prepaid' => true,
				'country'    => 'us',
			),
			'warnings'          => array(
				array(
					'code'    => 'INPUT_INVALID',
					'warning' => 'Encountered value at /billing/postal that does not meet the required constraints',
				),
			),
		);
	}

	/**
	 * The request sends only what is there, the email hashed and the card
	 * as its issuer number.
	 *
	 * @return void
	 */
	public function test_the_request_is_the_smallest_minfraud_will_score(): void {
		FakeHttp::json( self::insights() );

		$client = new MinFraud( '123456', 'licence', array( 'tier' => 'insights' ) );
		$client->assess(
			array(
				'ip'              => '8.8.8.8',
				'user_agent'      => 'Mozilla/5.0',
				'accept_language' => 'en-GB,en;q=0.9',
				'email'           => ' Jo.Smith+shop@GMail.com ',
				'billing_country' => 'gb',
				'billing_postal'  => 'SW1A 1AA',
				'amount'          => 49.989,
				'currency'        => 'gbp',
				'card_bin'        => '411111',
				'first_name'      => 'Jo',
			)
		);

		$request = FakeHttp::last();
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'https://minfraud.maxmind.com/minfraud/v2.0/insights', $request['url'] );
		$this->assertSame( 'Basic ' . base64_encode( '123456:licence' ), $request['args']['headers']['Authorization'] );
		$this->assertSame( 'application/json', $request['args']['headers']['Content-Type'] );

		$this->assertSame(
			array(
				'device'      => array(
					'ip_address'      => '8.8.8.8',
					'user_agent'      => 'Mozilla/5.0',
					'accept_language' => 'en-GB,en;q=0.9',
				),
				'event'       => array( 'type' => 'purchase' ),
				'email'       => array(
					'address' => md5( 'josmith@gmail.com' ),
					'domain'  => 'gmail.com',
				),
				'billing'     => array(
					'country' => 'GB',
					'postal'  => 'SW1A 1AA',
				),
				'order'       => array(
					'amount'   => 49.99,
					'currency' => 'GBP',
				),
				'credit_card' => array( 'issuer_id_number' => '411111' ),
			),
			json_decode( $request['args']['body'], true )
		);

		$this->assertStringNotContainsString( 'mith', $request['args']['body'], 'The address itself is never sent.' );
		$this->assertStringNotContainsString( 'Jo', $request['args']['body'], 'Nothing past the minimal fields.' );
	}

	/**
	 * What is missing or not worth sending is left out: a private address,
	 * a card number longer than an issuer number, an empty email.
	 *
	 * @return void
	 */
	public function test_empty_and_unsafe_fields_are_left_out(): void {
		$this->assertSame(
			array( 'event' => array( 'type' => 'purchase' ) ),
			MinFraud::transaction_body(
				array(
					'ip'       => '192.168.1.10',
					'email'    => 'not an address',
					'card_bin' => '4111111111111111',
					'currency' => 'pounds',
				)
			)
		);
	}

	/**
	 * Aliases and dots go before the hash, as MaxMind's own clients do it.
	 *
	 * @return void
	 */
	public function test_email_hash_is_canonical(): void {
		$this->assertSame( md5( 'jo@yahoo.com' ), MinFraud::email_fields( 'Jo-shop@Yahoo.com' )['address'] );
		$this->assertSame( md5( 'jo-shop@example.com' ), MinFraud::email_fields( 'jo-shop+x@example.com.' )['address'] );
		$this->assertSame( 'example.com', MinFraud::email_fields( 'jo-shop+x@example.com.' )['domain'] );
		$this->assertSame( md5( 'josmith@gmail.com' ), MinFraud::email_fields( 'jo.smith@googlemail.com' )['address'] );
		$this->assertNull( MinFraud::email_fields( '@example.com' ) );
	}

	/**
	 * Insights, read field by field.
	 *
	 * @return void
	 */
	public function test_insights_answer(): void {
		FakeHttp::json( self::insights() );

		$answer = ( new MinFraud( '123456', 'licence', array( 'tier' => 'insights' ) ) )->assess( array( 'ip' => '8.8.8.8' ) );

		$this->assertInstanceOf( Response::class, $answer );
		$this->assertSame( 42.5, $answer->get_risk_score() );
		$this->assertSame( 61.0, $answer->get_ip_risk() );
		$this->assertSame( 'NL', $answer->get_ip_country() );
		$this->assertTrue( $answer->ip_trait( 'is_anonymous_vpn' ) );
		$this->assertFalse( $answer->ip_trait( 'is_tor_exit_node' ), 'Left out means no, on a tier that sends traits.' );
		$this->assertFalse( $answer->is_proxy() );
		$this->assertTrue( $answer->email_flag( 'is_disposable' ) );
		$this->assertFalse( $answer->email_flag( 'is_free' ) );
		$this->assertSame( '2026-11-30', $answer->get_email_first_seen() );
		$this->assertFalse( $answer->is_billing_in_ip_country() );
		$this->assertSame( 5465, $answer->get_billing_distance_to_ip() );
		$this->assertTrue( $answer->card_flag( 'is_prepaid' ) );
		$this->assertSame( 'US', $answer->get_card_country() );
		$this->assertSame( array( 'INPUT_INVALID' ), $answer->get_warning_codes() );
		$this->assertNull( $answer->get_risk_reason_codes(), 'Reasons are Factors only.' );
		$this->assertSame( 5000, $answer->get_queries_remaining() );
	}

	/**
	 * Score says the score and the address's risk; everything else is no
	 * answer, not "no".
	 *
	 * @return void
	 */
	public function test_score_answer_is_null_beyond_the_score(): void {
		FakeHttp::json(
			array(
				'id'         => 'abc',
				'risk_score' => 0.01,
				'ip_address' => array( 'risk' => 0.01 ),
			)
		);

		$client = new MinFraud( '123456', 'licence', array( 'tier' => 'nonsense' ) );
		$answer = $client->assess( array( 'ip' => '8.8.8.8' ) );

		$this->assertSame( 'score', $client->get_tier(), 'An unknown tier is Score.' );
		$this->assertStringEndsWith( '/score', FakeHttp::last()['url'] );
		$this->assertSame( 0.01, $answer->get_risk_score() );
		$this->assertNull( $answer->ip_trait( 'is_anonymous' ) );
		$this->assertNull( $answer->is_proxy() );
		$this->assertNull( $answer->email_flag( 'is_disposable' ) );
		$this->assertNull( $answer->is_billing_in_ip_country() );
	}

	/**
	 * Factors' reasons, as codes.
	 *
	 * @return void
	 */
	public function test_factors_reason_codes(): void {
		FakeHttp::json(
			array(
				'risk_score'         => 80,
				'risk_score_reasons' => array(
					array(
						'multiplier' => 45,
						'reasons'    => array(
							array(
								'code'   => 'ANONYMOUS_IP',
								'reason' => 'Risk due to IP being an Anonymous IP',
							),
						),
					),
					array(
						'multiplier' => 1.2,
						'reasons'    => array(
							array( 'code' => 'EMAIL_ADDRESS_NEW' ),
							array( 'code' => 'ANONYMOUS_IP' ),
							'not a reason',
						),
					),
				),
			)
		);

		$answer = ( new MinFraud( '1', 'k', array( 'tier' => 'factors' ) ) )->assess( array( 'ip' => '8.8.8.8' ) );

		$this->assertSame( array( 'ANONYMOUS_IP', 'EMAIL_ADDRESS_NEW' ), $answer->get_risk_reason_codes() );
	}

	/**
	 * The same checkout asked twice is one query; a different one is
	 * another. Two tiers never share an answer.
	 *
	 * @return void
	 */
	public function test_answers_are_cached_per_request(): void {
		FakeHttp::json( self::insights() );
		FakeHttp::json( self::insights() );
		FakeHttp::json( self::insights() );

		$client = new MinFraud( '1', 'k' );
		$order  = array(
			'ip'     => '8.8.8.8',
			'amount' => 10,
		);

		$client->assess( $order );
		$client->assess( $order );
		$this->assertSame( 1, FakeHttp::count() );

		$client->assess( array( 'amount' => 11 ) + $order );
		$this->assertSame( 2, FakeHttp::count() );

		$client->set_tier( MinFraud::INSIGHTS )->assess( $order );
		$this->assertSame( 3, FakeHttp::count() );
	}

	/**
	 * Without credentials nothing is asked.
	 *
	 * @return void
	 */
	public function test_missing_credentials(): void {
		$this->assertSame( 'minfraud_missing_key', ( new MinFraud( '1', '' ) )->assess( array() )->get_error_code() );
		$this->assertSame( 'minfraud_missing_key', ( new MinFraud( '', 'k' ) )->assess( array() )->get_error_code() );
		$this->assertSame( 0, FakeHttp::count() );
	}

	/**
	 * MaxMind's error says what went wrong and keeps its code, the key
	 * stays out of it, and the failure is remembered.
	 *
	 * @return void
	 */
	public function test_api_error_is_explained_and_remembered(): void {
		FakeHttp::json(
			array(
				'code'  => 'INSUFFICIENT_FUNDS',
				'error' => 'The license key you have provided is out of queries.',
			),
			402
		);

		$client = new MinFraud( '1', 'secret-licence' );
		$error  = $client->assess( array( 'ip' => '8.8.8.8' ) );

		$this->assertSame( 'minfraud_failed', $error->get_error_code() );
		$this->assertSame( 'MaxMind minFraud said: The license key you have provided is out of queries.', $error->get_error_message() );
		$this->assertSame( 'INSUFFICIENT_FUNDS', MinFraud::detail( $error, 'code' ) );
		$this->assertStringNotContainsString( 'secret-licence', serialize( $error ) );

		$again = $client->assess( array( 'ip' => '8.8.8.8' ) );
		$this->assertSame( 'minfraud_recent_failure', $again->get_error_code() );
		$this->assertSame( 1, FakeHttp::count(), 'An outage costs one request, not one per checkout.' );
	}

	/**
	 * What MaxMind says is put on an admin screen: plain text, one line,
	 * and no longer than a message is.
	 *
	 * @return void
	 */
	public function test_api_error_is_plain_text_on_one_line(): void {
		FakeHttp::json( array( 'error' => "<b>Refused</b>\n\n" . str_repeat( 'x', 5000 ) ), 400 );

		$message = ( new MinFraud( '1', 'k' ) )->assess( array() )->get_error_message();

		$this->assertStringStartsWith( 'MaxMind minFraud said: Refused xxx', $message );
		$this->assertStringEndsWith( 'x…', $message );
	}

	/**
	 * A timeout and an unreadable answer are errors, not answers.
	 *
	 * @return void
	 */
	public function test_timeout_and_unreadable_answers(): void {
		FakeHttp::fail();
		$this->assertSame( 'minfraud_http_error', ( new MinFraud( '1', 'k', array( 'failure_ttl' => 0 ) ) )->assess( array() )->get_error_code() );

		FakeHttp::json( array( 'something' => 'else' ) );
		$this->assertSame( 'minfraud_bad_response', ( new MinFraud( '1', 'k', array( 'failure_ttl' => 0 ) ) )->assess( array() )->get_error_code() );
	}

	/**
	 * The timeout setting holds the request to it.
	 *
	 * @return void
	 */
	public function test_timeout_is_a_ceiling(): void {
		FakeHttp::json( self::insights() );

		( new MinFraud( '1', 'k', array( 'timeout' => 3 ) ) )->assess( array() );

		$this->assertSame( 3, FakeHttp::last()['args']['timeout'] );
	}

	/**
	 * An address alone, answered the common way.
	 *
	 * @return void
	 */
	public function test_lookup_answers_the_common_way(): void {
		FakeHttp::json( self::insights() );

		$result = ( new MinFraud( '1', 'k', array( 'tier' => 'insights' ) ) )->lookup( '8.8.8.8' );

		$this->assertInstanceOf( Result::class, $result );
		$this->assertSame( 'minfraud', $result->get_provider() );
		$this->assertSame( 61, $result->get_risk_score() );
		$this->assertTrue( $result->is_vpn() );
		$this->assertTrue( $result->is_hosting() );
		$this->assertFalse( $result->is_tor() );
		$this->assertSame( 'NL', $result->get_country_code() );
		$this->assertSame( 'AS60781', $result->get_asn() );
		$this->assertSame( 'LeaseWeb', $result->get_isp() );
		$this->assertSame( array( 'device' => array( 'ip_address' => '8.8.8.8' ), 'event' => array( 'type' => 'purchase' ) ), json_decode( FakeHttp::last()['args']['body'], true ) );

		$this->assertSame( 'minfraud_invalid_ip', ( new MinFraud( '1', 'k' ) )->lookup( '10.0.0.1' )->get_error_code() );
		$this->assertSame( 1, FakeHttp::count() );
	}
}
