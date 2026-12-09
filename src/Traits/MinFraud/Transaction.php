<?php
/**
 * minFraud transaction
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Traits\MinFraud;

use SugarCommerce\IpLookup\Support\Address;
use SugarCommerce\IpLookup\Support\Field;

/**
 * Turning a checkout into the smallest request minFraud will score: the
 * fields a shop already has, each only when it is there, and the email
 * address as MaxMind's hash of it rather than the address.
 *
 * @since 1.0.0
 */
trait Transaction {

	/**
	 * The domains whose mailboxes take `-` for an alias rather than `+`.
	 */
	private const DASH_ALIAS_DOMAINS = array(
		'yahoo.com'       => true,
		'yahoo.co.uk'     => true,
		'yahoo.ca'        => true,
		'yahoo.de'        => true,
		'yahoo.fr'        => true,
		'yahoo.com.au'    => true,
		'ymail.com'       => true,
		'rocketmail.com'  => true,
		'yahoo.co.jp'    => true,
		'yahoo.co.in'    => true,
		'yahoo.com.br'   => true,
		'yahoo.es'       => true,
		'yahoo.it'       => true,
	);

	/**
	 * The minFraud request for a checkout.
	 *
	 * Takes what a shop knows, in its own words, and sends only what is
	 * there: an empty field is left out rather than sent empty. The email
	 * address goes as MaxMind's MD5 of it (see email_fields()) with its
	 * domain; a card goes as its issuer number (the first six or eight
	 * digits) and nothing else.
	 *
	 * @since 1.0.0
	 *
	 * @param array $transaction {
	 *     What the shop knows. Every key is optional.
	 *
	 *     @type string     $ip              The customer's address. Left out unless public.
	 *     @type string     $user_agent      The browser's user agent.
	 *     @type string     $accept_language The browser's Accept-Language header.
	 *     @type string     $email           The email address. Sent hashed.
	 *     @type string     $billing_country The billing country, ISO 3166-1 alpha-2.
	 *     @type string     $billing_postal  The billing postcode.
	 *     @type float|int  $amount          The order total.
	 *     @type string     $currency        The order currency, ISO 4217.
	 *     @type string     $card_bin        The card's issuer number. Left out unless 6 or 8 digits.
	 *     @type string     $event_type      What is being scored. Default `purchase`.
	 * }
	 *
	 * @return array The request body.
	 */
	public static function transaction_body( array $transaction ): array {
		$text = static fn( string $key ): string => trim( (string) ( Field::text( $transaction[ $key ] ?? null ) ?? '' ) );
		$body = array();

		$ip = Address::canonical( $text( 'ip' ) );

		$device = array_filter(
			array(
				'ip_address'      => $ip,
				'user_agent'      => substr( $text( 'user_agent' ), 0, 512 ),
				'accept_language' => substr( $text( 'accept_language' ), 0, 255 ),
			),
			static fn( $value ): bool => null !== $value && '' !== $value
		);

		if ( array() !== $device ) {
			$body['device'] = $device;
		}

		$body['event'] = array( 'type' => '' !== $text( 'event_type' ) ? $text( 'event_type' ) : 'purchase' );

		$email = self::email_fields( $text( 'email' ) );

		if ( null !== $email ) {
			$body['email'] = $email;
		}

		$country = strtoupper( $text( 'billing_country' ) );
		$billing = array_filter(
			array(
				'country' => 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '',
				'postal'  => substr( $text( 'billing_postal' ), 0, 255 ),
			)
		);

		if ( array() !== $billing ) {
			$body['billing'] = $billing;
		}

		$amount   = Field::float( $transaction['amount'] ?? null );
		$currency = strtoupper( $text( 'currency' ) );

		if ( null !== $amount && $amount >= 0 ) {
			$body['order'] = array( 'amount' => round( $amount, 2 ) );

			if ( 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				$body['order']['currency'] = $currency;
			}
		}

		$bin = preg_replace( '/\D/', '', $text( 'card_bin' ) );

		if ( 6 === strlen( (string) $bin ) || 8 === strlen( (string) $bin ) ) {
			$body['credit_card'] = array( 'issuer_id_number' => $bin );
		}

		return $body;
	}

	/**
	 * An email address the way minFraud takes it hashed: the MD5 of the
	 * address made canonical, and its domain in the clear.
	 *
	 * Canonical as MaxMind's own clients make it, for the common cases:
	 * trimmed and lower-cased, the domain without a trailing dot, an alias
	 * dropped (`+tag`, or `-tag` at Yahoo), and Gmail's ignored dots taken
	 * out -- so `Jo.Smith+shop@GMail.com` and `josmith@gmail.com`, one
	 * mailbox, hash the same.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email The address.
	 *
	 * @return array{address: string, domain: string}|null Null for
	 *         something that is not an address.
	 */
	public static function email_fields( string $email ): ?array {
		$email = strtolower( trim( $email ) );
		$at    = strrpos( $email, '@' );

		if ( false === $at || 0 === $at ) {
			return null;
		}

		$local  = substr( $email, 0, $at );
		$domain = rtrim( substr( $email, $at + 1 ), '.' );

		if ( '' === $domain || ! str_contains( $domain, '.' ) ) {
			return null;
		}

		if ( 'googlemail.com' === $domain ) {
			$domain = 'gmail.com';
		}

		$divider = isset( self::DASH_ALIAS_DOMAINS[ $domain ] ) ? '-' : '+';
		$alias   = strpos( $local, $divider );

		if ( false !== $alias && $alias > 0 ) {
			$local = substr( $local, 0, $alias );
		}

		if ( 'gmail.com' === $domain ) {
			$local = str_replace( '.', '', $local );
		}

		return array(
			'address' => md5( $local . '@' . $domain ),
			'domain'  => $domain,
		);
	}
}
