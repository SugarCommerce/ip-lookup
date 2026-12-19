<?php
/**
 * Answer
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Models;

use SugarCommerce\Geo\Countries;
use SugarCommerce\IpLookup\Capabilities;
use WP_Error;

/**
 * What a lookup said about an address, without the address: the part of a
 * Result worth keeping, in a cache between requests or on an order.
 *
 * The network and who runs it, the country, the four kinds of hidden
 * connection and a risk score, and whether there was an answer at all.
 * Nothing else of the Result is kept: not the address, not the city or
 * the coordinates, and not the provider's own response. A shop that
 * shortens the addresses it keeps is not undone by what it kept of a
 * lookup.
 *
 * Every part can be empty, and empty means the service did not say -- on
 * its plan, or at all. A connection kind not said is null: never read it
 * as "no", and never as "yes".
 *
 * @since 1.0.0
 */
final class Answer {

	/**
	 * The service answered.
	 *
	 * @since 1.0.0
	 */
	public const string OK = 'ok';

	/**
	 * The service was asked and did not answer: down, slow, out of
	 * lookups, or refusing the key.
	 *
	 * @since 1.0.0
	 */
	public const string UNAVAILABLE = 'unavailable';

	/**
	 * There was nothing to ask: no address, or one no service knows (a
	 * private or local one).
	 *
	 * @since 1.0.0
	 */
	public const string SKIPPED = 'skipped';

	/**
	 * Not asked, and nothing kept: the caller only wanted what was kept,
	 * or would not have a request sent just then.
	 *
	 * @since 1.0.0
	 */
	public const string NOT_ASKED = 'not_asked';

	/**
	 * The kinds of hidden connection, as Capabilities names the questions.
	 *
	 * @since 1.0.0
	 */
	public const array CONNECTIONS = array( Capabilities::VPN, Capabilities::PROXY, Capabilities::TOR, Capabilities::HOSTING );

	/**
	 * Each kind of hidden connection, not said.
	 *
	 * @since 1.0.0
	 */
	public const array NOT_SAID = array(
		Capabilities::VPN     => null,
		Capabilities::PROXY   => null,
		Capabilities::TOR     => null,
		Capabilities::HOSTING => null,
	);

	/**
	 * The longest name of who runs a network that is kept.
	 *
	 * @since 1.0.0
	 */
	private const int ISP_LENGTH = 100;

	/**
	 * The longest reason that is kept.
	 *
	 * @since 1.0.0
	 */
	private const int REASON_LENGTH = 200;

	/**
	 * An answer.
	 *
	 * @since 1.0.0
	 *
	 * @param string                    $status   One of the statuses above.
	 * @param string                    $provider The service's id, such as `ipinfo`.
	 * @param string                    $reason   Why there is no answer; '' when there is one.
	 * @param string                    $asn      The network, `AS` and its number; '' when not said.
	 * @param string                    $isp      Who runs it; '' when not said.
	 * @param string                    $country  The address's country code; '' when not said.
	 * @param array<string, bool|null>  $flags    Each kind of hidden connection: true, false, or null for not said.
	 * @param int|null                  $risk     The service's risk score, 0 to 100; null when not said.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $provider = '',
		public readonly string $reason = '',
		public readonly string $asn = '',
		public readonly string $isp = '',
		public readonly string $country = '',
		public readonly array $flags = self::NOT_SAID,
		public readonly ?int $risk = null,
	) {}

	/**
	 * What is worth keeping of a provider's Result.
	 *
	 * @since 1.0.0
	 *
	 * @param Result $result The answer.
	 *
	 * @return self
	 */
	public static function from_result( Result $result ): self {
		$flags = array(
			Capabilities::VPN     => $result->is_vpn(),
			Capabilities::PROXY   => $result->is_proxy(),
			Capabilities::TOR     => $result->is_tor(),
			Capabilities::HOSTING => $result->is_hosting(),
		);

		return new self(
			self::OK,
			sanitize_key( $result->get_provider() ),
			'',
			self::network( $result->get_asn() ),
			self::clip( (string) ( $result->get_isp() ?? $result->get_organisation() ?? '' ), self::ISP_LENGTH ),
			self::country( $result->get_country_code() ),
			$flags,
			$result->get_risk_score()
		);
	}

	/**
	 * A service that did not answer.
	 *
	 * @since 1.0.0
	 *
	 * @param string          $provider The service's id.
	 * @param WP_Error|string $why      What went wrong.
	 *
	 * @return self
	 */
	public static function unavailable( string $provider, WP_Error|string $why ): self {
		return new self( self::UNAVAILABLE, sanitize_key( $provider ), self::clip( $why instanceof WP_Error ? $why->get_error_message() : $why, self::REASON_LENGTH ) );
	}

	/**
	 * Nothing to ask about.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider The service's id.
	 * @param string $why      Why not.
	 *
	 * @return self
	 */
	public static function skipped( string $provider, string $why ): self {
		return new self( self::SKIPPED, sanitize_key( $provider ), self::clip( $why, self::REASON_LENGTH ) );
	}

	/**
	 * Not asked, and nothing kept.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider The service's id, when there is one.
	 *
	 * @return self
	 */
	public static function not_asked( string $provider = '' ): self {
		return new self( self::NOT_ASKED, sanitize_key( $provider ) );
	}

	/**
	 * An answer as it was kept, checked again: it has been in the
	 * database, where anybody with access could have changed it.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $kept What to_array() gave.
	 *
	 * @return self|null Null for anything that is not one.
	 */
	public static function from_array( mixed $kept ): ?self {
		if ( ! is_array( $kept ) || ! in_array( $kept['status'] ?? '', array( self::OK, self::UNAVAILABLE, self::SKIPPED, self::NOT_ASKED ), true ) ) {
			return null;
		}

		$flags = array();

		foreach ( self::CONNECTIONS as $kind ) {
			$flag           = $kept['flags'][ $kind ] ?? null;
			$flags[ $kind ] = is_bool( $flag ) ? $flag : null;
		}

		return new self(
			(string) $kept['status'],
			sanitize_key( (string) ( $kept['provider'] ?? '' ) ),
			self::clip( (string) ( $kept['reason'] ?? '' ), self::REASON_LENGTH ),
			self::network( $kept['asn'] ?? null ),
			self::clip( (string) ( $kept['isp'] ?? '' ), self::ISP_LENGTH ),
			self::country( $kept['country'] ?? null ),
			$flags,
			is_numeric( $kept['risk'] ?? null ) ? max( 0, min( 100, (int) $kept['risk'] ) ) : null
		);
	}

	/**
	 * The answer as plain values, to keep.
	 *
	 * @since 1.0.0
	 *
	 * @return array{status: string, provider: string, reason: string, asn: string, isp: string, country: string, flags: array<string, bool|null>, risk: int|null}
	 */
	public function to_array(): array {
		return array(
			'status'   => $this->status,
			'provider' => $this->provider,
			'reason'   => $this->reason,
			'asn'      => $this->asn,
			'isp'      => $this->isp,
			'country'  => $this->country,
			'flags'    => $this->flags,
			'risk'     => $this->risk,
		);
	}

	/**
	 * Whether the service answered.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function ok(): bool {
		return self::OK === $this->status;
	}

	/**
	 * The kinds of hidden connection the service said yes to.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Of CONNECTIONS.
	 */
	public function connections(): array {
		return array_values( array_filter( self::CONNECTIONS, fn( string $kind ): bool => true === ( $this->flags[ $kind ] ?? null ) ) );
	}

	/**
	 * What it said to each question Capabilities asks, by question.
	 *
	 * The network is `AS` and its number, the risk score a number, the
	 * country its code, a connection kind true or false; null wherever the
	 * service did not say.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string|int|bool|null>
	 */
	public function said(): array {
		return array(
			Capabilities::NETWORK => '' !== $this->asn ? $this->asn : null,
			Capabilities::VPN     => $this->flags[ Capabilities::VPN ] ?? null,
			Capabilities::PROXY   => $this->flags[ Capabilities::PROXY ] ?? null,
			Capabilities::TOR     => $this->flags[ Capabilities::TOR ] ?? null,
			Capabilities::HOSTING => $this->flags[ Capabilities::HOSTING ] ?? null,
			Capabilities::RISK    => $this->risk,
			Capabilities::COUNTRY => '' !== $this->country ? $this->country : null,
		);
	}

	/**
	 * Each kind of hidden connection, named.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> By kind.
	 */
	public static function connection_names(): array {
		return array_intersect_key( Capabilities::labels(), array_flip( self::CONNECTIONS ) );
	}

	/**
	 * A network written one way, `AS` and its number, or ''.
	 *
	 * @param mixed $asn As a Result or a kept answer has it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function network( mixed $asn ): string {
		return is_string( $asn ) && 1 === preg_match( '/^AS(\d{1,10})$/D', $asn, $match ) ? 'AS' . (int) $match[1] : '';
	}

	/**
	 * A country code there is a country for, or ''.
	 *
	 * @param mixed $code As a Result or a kept answer has it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function country( mixed $code ): string {
		return is_string( $code ) && '' !== $code ? (string) Countries::sanitize( $code ) : '';
	}

	/**
	 * Text made plain and cut to a length.
	 *
	 * @param string $text   The text.
	 * @param int    $length The most characters.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function clip( string $text, int $length ): string {
		return mb_substr( sanitize_text_field( $text ), 0, $length );
	}
}
