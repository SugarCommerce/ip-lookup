<?php
/**
 * A provider that answers what it is told to.
 *
 * @package SugarCommerce\IpLookup
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Tests\Support;

use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Provider;
use Throwable;
use WP_Error;

/**
 * Answers from a queue -- a Result, an error, or an exception to throw --
 * and a network in Britain once the queue is empty; remembers every
 * address it was asked about.
 */
final class FakeProvider implements Provider {

	/**
	 * Every address asked about, in order.
	 *
	 * @var string[]
	 */
	public array $asked = array();

	/**
	 * What to answer next.
	 *
	 * @var array<int, Result|WP_Error|Throwable>
	 */
	private array $queue = array();

	/**
	 * A provider.
	 *
	 * @param string $id  Its id.
	 * @param string $key Its key: two keys are two plans.
	 */
	public function __construct( private readonly string $id = 'fake', private readonly string $key = '' ) {}

	/**
	 * Answer this next.
	 *
	 * @param Result|WP_Error|Throwable $answer The answer, or what to throw.
	 *
	 * @return self
	 */
	public function then( Result|WP_Error|Throwable $answer ): self {
		$this->queue[] = $answer;

		return $this;
	}

	/**
	 * @return string
	 */
	public function get_id(): string {
		return $this->id;
	}

	/**
	 * @return string
	 */
	public function get_name(): string {
		return 'Fake';
	}

	/**
	 * @return string
	 */
	public function get_api_key(): string {
		return $this->key;
	}

	/**
	 * @param string $ip The address.
	 *
	 * @return Result|WP_Error
	 * @throws Throwable When told to.
	 */
	public function lookup( string $ip ): Result|WP_Error {
		$this->asked[] = $ip;
		$next          = array_shift( $this->queue ) ?? self::british( $this->id, $ip );

		if ( $next instanceof Throwable ) {
			throw $next;
		}

		return $next;
	}

	/**
	 * A home broadband address in Britain.
	 *
	 * @param string $provider The provider.
	 * @param string $ip       The address.
	 *
	 * @return Result
	 */
	public static function british( string $provider, string $ip ): Result {
		return new Result(
			$provider,
			$ip,
			array(
				'asn'          => 'AS2856',
				'isp'          => 'British Telecommunications PLC',
				'country_code' => 'gb',
				'city'         => 'Leeds',
				'latitude'     => 53.8,
				'is_vpn'       => false,
				'is_proxy'     => true,
				'risk_score'   => 40,
			)
		);
	}
}
