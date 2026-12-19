<?php
/**
 * Answers
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup;

use SugarCommerce\IpLookup\Models\Answer;
use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Support\Address;
use SugarCommerce\Network\IP;
use Throwable;
use WP_Error;

/**
 * Answers kept between requests, privately: a provider asked about an
 * address once, and only an Answer kept -- never the address.
 *
 * A provider's own cache keeps its whole Result for an hour, for code that
 * reads all of it. This keeps less, for longer, for code that acts on an
 * address while a visitor waits -- a checkout, a sign-in:
 *
 *  - Once an address: each answer is a transient (a day by default),
 *    named by a hash of the provider, its key and the address keyed with
 *    the site's salt -- so the name gives nothing away -- and holding only
 *    an Answer, which has no address in it. Within a request each is asked
 *    once, however often the question is. An IPv6 address is its /64: a
 *    visitor is handed all of one, and could spend the plan one address
 *    at a time.
 *  - A failure is the service's, and is kept (a minute by default) under
 *    the provider alone, whoever was asked about: an outage costs one
 *    visitor the wait, not every visitor. A service's error is kept with
 *    the address taken out of it.
 *  - No answer is an Answer too, with nothing in it: unavailable, skipped
 *    or not asked, so a rule reading it matches nothing.
 *
 * Give the provider its cache switched off (`'cache' => false`): this is
 * its cache, and two would keep the address after all.
 *
 *     $answers = new Answers( 'myplugin_ipl_' );
 *     $answer  = $answers->ask( $provider, $ip );
 *     if ( in_array( 'vpn', $answer->connections(), true ) ) { ... }
 *
 * @since 1.0.0
 */
final class Answers {

	/**
	 * Answers given this request, by transient name: every Answers with
	 * the same prefix shares them.
	 *
	 * @var array<string, Answer>
	 */
	private static array $asked = array();

	/**
	 * Answers kept under this prefix.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prefix      The start of every transient's name: the
	 *                            caller's own, such as `myplugin_ipl_`.
	 * @param int    $ttl         How long an answer is kept, in seconds.
	 * @param int    $failure_ttl How long a provider's failure is kept.
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly int $ttl = DAY_IN_SECONDS,
		private readonly int $failure_ttl = MINUTE_IN_SECONDS,
	) {}

	/**
	 * What the provider says about an address: kept, or asked now.
	 *
	 * @since 1.0.0
	 *
	 * @param Provider      $provider The provider.
	 * @param string        $ip       The address, in any spelling.
	 * @param callable|null $may_send Asked before a request is sent, with
	 *                                nothing kept to answer from: false
	 *                                and nothing is sent (a limit of the
	 *                                caller's spent). Null to always send.
	 *
	 * @return Answer
	 */
	public function ask( Provider $provider, string $ip, ?callable $may_send = null ): Answer {
		return $this->answer( $provider, $ip, true, $may_send );
	}

	/**
	 * What was kept about an address, sending nothing: not asked when
	 * nothing was.
	 *
	 * @since 1.0.0
	 *
	 * @param Provider $provider The provider.
	 * @param string   $ip       The address.
	 *
	 * @return Answer
	 */
	public function kept( Provider $provider, string $ip ): Answer {
		return $this->answer( $provider, $ip, false, null );
	}

	/**
	 * Forget what this request was told; what is kept stays.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$asked = array();
	}

	/**
	 * The answer, kept or asked.
	 *
	 * @param Provider      $provider The provider.
	 * @param string        $ip       The address.
	 * @param bool          $live     Whether a request may be sent.
	 * @param callable|null $may_send See ask().
	 *
	 * @return Answer
	 * @since 1.0.0
	 */
	private function answer( Provider $provider, string $ip, bool $live, ?callable $may_send ): Answer {
		$id = $provider->get_id();

		if ( null === IP::canonical( $ip ) ) {
			return Answer::skipped( $id, __( 'There was no IP address to look up.', 'sugarcommerce' ) );
		}

		$address = Address::canonical( $ip );

		if ( null === $address ) {
			return Answer::skipped( $id, __( 'The IP address is a private or local one, which no service knows about.', 'sugarcommerce' ) );
		}

		$key = $this->key( $provider, $address );

		if ( isset( self::$asked[ $key ] ) ) {
			return self::$asked[ $key ];
		}

		$answer = Answer::from_array( get_transient( $key ) );

		if ( null === $answer && ! $live ) {
			return Answer::not_asked( $id );
		}

		// Nobody waits for a service that failed somebody a moment ago.
		$down     = $this->key( $provider );
		$answer ??= Answer::from_array( get_transient( $down ) );

		if ( null === $answer && null !== $may_send && ! $may_send() ) {
			return Answer::not_asked( $id );
		}

		if ( null === $answer ) {
			$answer = $this->lookup( $provider, $ip, $address );

			if ( $answer->ok() ) {
				set_transient( $key, $answer->to_array(), max( 1, $this->ttl ) );
			} else {
				set_transient( $down, $answer->to_array(), max( 1, $this->failure_ttl ) );
			}
		}

		self::$asked[ $key ] = $answer;

		return $answer;
	}

	/**
	 * Ask the provider now.
	 *
	 * @param Provider $provider The provider.
	 * @param string   $ip       The address as it was given.
	 * @param string   $address  The address as it is asked about.
	 *
	 * @return Answer
	 * @since 1.0.0
	 */
	private function lookup( Provider $provider, string $ip, string $address ): Answer {
		try {
			$result = $provider->lookup( $address );
		} catch ( Throwable $exception ) {
			$result = new WP_Error( 'iplookup_failed', $exception->getMessage() );
		}

		if ( $result instanceof Result ) {
			return Answer::from_result( $result );
		}

		$why = is_wp_error( $result )
			? $result->get_error_message()
			/* translators: %s: a service's name, such as ProxyCheck. */
			: sprintf( __( '%s did not answer.', 'sugarcommerce' ), $provider->get_name() );

		// What is kept never names the address, even where a service's own
		// error did.
		return Answer::unavailable( $provider->get_id(), str_replace( array_unique( array( $ip, $address ) ), __( 'the address', 'sugarcommerce' ), $why ) );
	}

	/**
	 * The transient an answer is kept in: the provider's failures alone
	 * without an address.
	 *
	 * Keyed with the site's salt. A plain hash of an IPv4 address is
	 * undone by hashing all four billion; this is not, without the salt.
	 * The key is in it because two plans answer differently.
	 *
	 * @param Provider $provider The provider.
	 * @param string   $address  The address; '' for the provider's failures.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function key( Provider $provider, string $address = '' ): string {
		$api_key = method_exists( $provider, 'get_api_key' ) ? (string) $provider->get_api_key() : '';
		$block   = '' === $address ? '' : (string) IP::block( $address );

		return $this->prefix . substr( hash_hmac( 'sha256', $provider->get_id() . '|' . $api_key . '|' . $block, wp_salt( 'auth' ) ), 0, 32 );
	}
}
