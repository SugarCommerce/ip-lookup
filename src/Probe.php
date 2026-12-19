<?php
/**
 * Probe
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
use Throwable;
use WP_Error;

/**
 * Whether a provider answers with the key it was given, and what its plan
 * really says: for a "Check connection" button.
 *
 * It asks about an address nobody minds being asked about -- Google's
 * public DNS -- and gives the Answer and how long it took. The Answer's
 * said() is each question Capabilities asks, null where the plan did not
 * answer, and Capabilities::describe() says why it might not.
 *
 * Give it the provider with its cache switched off, or it may be told
 * what the cache kept rather than what the service says now.
 *
 * @since 1.0.0
 */
final class Probe {

	/**
	 * The address asked about.
	 *
	 * @since 1.0.0
	 */
	public const string ADDRESS = '8.8.8.8';

	/**
	 * Ask the provider about the probe's address.
	 *
	 * @since 1.0.0
	 *
	 * @param Provider $provider The provider, with the key to check.
	 *
	 * @return array{answer: Answer, seconds: float} Unavailable, with the
	 *                                               service's reason, when
	 *                                               it did not answer.
	 */
	public static function run( Provider $provider ): array {
		$started = microtime( true );

		try {
			$result = $provider->lookup( self::ADDRESS );
		} catch ( Throwable $exception ) {
			$result = new WP_Error( 'iplookup_failed', $exception->getMessage() );
		}

		$seconds = microtime( true ) - $started;

		if ( $result instanceof Result ) {
			$answer = Answer::from_result( $result );
		} else {
			$answer = Answer::unavailable(
				$provider->get_id(),
				is_wp_error( $result )
					? $result
					/* translators: %s: a service's name, such as ProxyCheck. */
					: sprintf( __( '%s did not answer.', 'sugarcommerce' ), $provider->get_name() )
			);
		}

		return array(
			'answer'  => $answer,
			'seconds' => $seconds,
		);
	}
}
