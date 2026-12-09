<?php
/**
 * Capabilities
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup;

/**
 * What each service can say about an address, in words a shop owner reads
 * when choosing one: which network it is on, whether it is a VPN, a proxy,
 * a Tor exit or a data centre, a risk score, and the country -- and, for
 * each, whether the service says it on every plan, only on a paid one, or
 * not at all. Also whether it answers without a key, and what its score
 * means.
 *
 * Read from what each provider's lookup() fills in, so the two agree:
 * IPinfo's privacy answers come only on its Business plan and AbuseIPDB
 * knows nothing about VPNs. A provider of your own is not here, and every
 * question about it is answered "not known" (`unknown`).
 *
 * @since 1.0.0
 */
final class Capabilities {

	/**
	 * The network an address is on: `AS15169`.
	 */
	public const string NETWORK = 'network';

	/**
	 * Whether it is a VPN.
	 */
	public const string VPN = 'vpn';

	/**
	 * Whether it is a proxy.
	 */
	public const string PROXY = 'proxy';

	/**
	 * Whether it is a Tor exit.
	 */
	public const string TOR = 'tor';

	/**
	 * Whether it is a hosting company's or data centre's.
	 */
	public const string HOSTING = 'hosting';

	/**
	 * A risk score, 0 to 100.
	 */
	public const string RISK = 'risk';

	/**
	 * The country it is in.
	 */
	public const string COUNTRY = 'country';

	/**
	 * Said on every plan, the free one included.
	 */
	public const string YES = 'yes';

	/**
	 * Said only on a paid plan.
	 */
	public const string PAID = 'paid';

	/**
	 * Never said.
	 */
	public const string NO = 'no';

	/**
	 * A service this does not know.
	 */
	public const string UNKNOWN = 'unknown';

	/**
	 * Each service's answers, by its id.
	 */
	private const array OFFERS = array(
		'ipinfo'         => array(
			self::NETWORK => self::YES,
			self::VPN     => self::PAID,
			self::PROXY   => self::PAID,
			self::TOR     => self::PAID,
			self::HOSTING => self::PAID,
			self::RISK    => self::NO,
			self::COUNTRY => self::YES,
		),
		'ipqualityscore' => array(
			self::NETWORK => self::YES,
			self::VPN     => self::YES,
			self::PROXY   => self::YES,
			self::TOR     => self::YES,
			self::HOSTING => self::YES,
			self::RISK    => self::YES,
			self::COUNTRY => self::YES,
		),
		'proxycheck'     => array(
			self::NETWORK => self::YES,
			self::VPN     => self::YES,
			self::PROXY   => self::YES,
			self::TOR     => self::YES,
			self::HOSTING => self::YES,
			self::RISK    => self::YES,
			self::COUNTRY => self::YES,
		),
		'abuseipdb'      => array(
			self::NETWORK => self::NO,
			self::VPN     => self::NO,
			self::PROXY   => self::NO,
			self::TOR     => self::YES,
			self::HOSTING => self::YES,
			self::RISK    => self::YES,
			self::COUNTRY => self::YES,
		),
		'minfraud'       => array(
			self::NETWORK => self::PAID,
			self::VPN     => self::PAID,
			self::PROXY   => self::PAID,
			self::TOR     => self::PAID,
			self::HOSTING => self::PAID,
			self::RISK    => self::YES,
			self::COUNTRY => self::PAID,
		),
	);

	/**
	 * The services that answer nothing without a key.
	 */
	private const array NEEDS_KEY = array( 'ipqualityscore', 'abuseipdb', 'minfraud' );

	/**
	 * Every question, named for a person.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::NETWORK => __( 'Network (ASN)', 'sugarcommerce' ),
			self::VPN     => __( 'VPN', 'sugarcommerce' ),
			self::PROXY   => __( 'Proxy', 'sugarcommerce' ),
			self::TOR     => __( 'Tor', 'sugarcommerce' ),
			self::HOSTING => __( 'Data centre', 'sugarcommerce' ),
			self::RISK    => __( 'Risk score', 'sugarcommerce' ),
			self::COUNTRY => __( 'Country', 'sugarcommerce' ),
		);
	}

	/**
	 * The services this knows, by id, named.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function services(): array {
		return array(
			'ipinfo'         => 'IPinfo',
			'ipqualityscore' => 'IPQualityScore',
			'proxycheck'     => 'ProxyCheck',
			'abuseipdb'      => 'AbuseIPDB',
			'minfraud'       => 'MaxMind minFraud',
		);
	}

	/**
	 * What a service says, question by question.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 *
	 * @return array<string, string> Question => `yes`, `paid`, `no`, or
	 *                               `unknown` for a service this does not
	 *                               know.
	 */
	public static function of( string|Provider $provider ): array {
		$id = self::id( $provider );

		return self::OFFERS[ $id ] ?? array_fill_keys( array_keys( self::labels() ), self::UNKNOWN );
	}

	/**
	 * Whether a service can answer a question at all, on some plan.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 * @param string          $question One of the constants.
	 *
	 * @return bool
	 */
	public static function offers( string|Provider $provider, string $question ): bool {
		return in_array( self::of( $provider )[ $question ] ?? self::NO, array( self::YES, self::PAID ), true );
	}

	/**
	 * Whether a service answers nothing without a key.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 *
	 * @return bool
	 */
	public static function needs_key( string|Provider $provider ): bool {
		return in_array( self::id( $provider ), self::NEEDS_KEY, true );
	}

	/**
	 * What a service says about one question, in a sentence.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 * @param string          $question One of the constants.
	 *
	 * @return string
	 */
	public static function describe( string|Provider $provider, string $question ): string {
		$name = self::services()[ self::id( $provider ) ] ?? ( $provider instanceof Provider ? $provider->get_name() : $provider );

		return match ( self::of( $provider )[ $question ] ?? self::UNKNOWN ) {
			/* translators: %s: a service's name, such as IPinfo. */
			self::YES  => sprintf( __( 'Every %s plan, the free one included.', 'sugarcommerce' ), $name ),
			self::PAID => 'minfraud' === self::id( $provider )
				? __( 'Only on the Insights and Factors tiers of MaxMind minFraud.', 'sugarcommerce' )
				/* translators: %s: a service's name, such as IPinfo. */
				: sprintf( __( 'Only on a paid %s plan.', 'sugarcommerce' ), $name ),
			/* translators: %s: a service's name, such as AbuseIPDB. */
			self::NO   => sprintf( __( '%s does not say.', 'sugarcommerce' ), $name ),
			default    => __( 'Not known for this service.', 'sugarcommerce' ),
		};
	}

	/**
	 * What a service's key is, and whether it needs one, in a sentence.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 *
	 * @return string '' for a service this does not know.
	 */
	public static function key_note( string|Provider $provider ): string {
		return match ( self::id( $provider ) ) {
			'ipinfo'         => __( 'Optional. Without a token IPinfo answers a limited number of lookups.', 'sugarcommerce' ),
			'proxycheck'     => __( 'Optional. Without a key ProxyCheck answers a small number of lookups a day; a free key gives more.', 'sugarcommerce' ),
			'ipqualityscore' => __( 'Needed. IPQualityScore answers nothing without one; a free account has one.', 'sugarcommerce' ),
			'abuseipdb'      => __( 'Needed. AbuseIPDB answers nothing without one; a free account has one.', 'sugarcommerce' ),
			'minfraud'       => __( 'Needed: an account ID and a licence key. MaxMind minFraud is paid per query, with no free allowance.', 'sugarcommerce' ),
			default          => '',
		};
	}

	/**
	 * What a service's risk score measures, in a sentence: each scores in
	 * its own way, so a threshold set for one is not the same for another.
	 *
	 * @since 1.0.0
	 *
	 * @param string|Provider $provider The service, or its id.
	 *
	 * @return string '' for one with no score.
	 */
	public static function score_note( string|Provider $provider ): string {
		return match ( self::id( $provider ) ) {
			'ipqualityscore' => __( 'IPQualityScore’s fraud score. It calls 75 and up suspicious and 90 and up high risk.', 'sugarcommerce' ),
			'proxycheck'     => __( 'ProxyCheck’s risk score. The higher it is, the more the address has been seen doing harm.', 'sugarcommerce' ),
			'abuseipdb'      => __( 'AbuseIPDB’s abuse confidence: how sure it is the address has been used for abuse lately.', 'sugarcommerce' ),
			'minfraud'       => __( 'MaxMind’s estimate, in per cent, that an order is fraudulent; for an address alone, the address’s own risk.', 'sugarcommerce' ),
			default          => '',
		};
	}

	/**
	 * A service's id.
	 *
	 * @param string|Provider $provider The service, or its id.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function id( string|Provider $provider ): string {
		return $provider instanceof Provider ? $provider->get_id() : strtolower( trim( $provider ) );
	}
}
