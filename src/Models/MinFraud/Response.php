<?php
/**
 * minFraud response
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Models\MinFraud;

use SugarCommerce\IpLookup\Support\Field;
use SugarCommerce\Network\Models\Remote\Response as Base;

/**
 * What minFraud said about one transaction, read field by field.
 *
 * Score answers the risk score and the address's risk and nothing else;
 * Insights adds what MaxMind knows about the address, the email, the
 * billing address and the card; Factors adds the reasons behind the
 * score. A field the tier asked does not carry is null, not "no".
 *
 * @since 1.0.0
 */
final class Response extends Base {

	/**
	 * The transaction's id at MaxMind, for looking it up there later.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function get_id(): ?string {
		return Field::text( $this->data['id'] ?? null );
	}

	/**
	 * The risk score: MaxMind's estimate, in per cent, that the
	 * transaction is fraudulent. 0.01 to 99.
	 *
	 * @since 1.0.0
	 *
	 * @return float|null
	 */
	public function get_risk_score(): ?float {
		return Field::float( $this->data['risk_score'] ?? null );
	}

	/**
	 * The address's own risk, in per cent. 0.01 to 99.
	 *
	 * @since 1.0.0
	 *
	 * @return float|null
	 */
	public function get_ip_risk(): ?float {
		return Field::float( $this->path( 'ip_address', 'risk' ) );
	}

	/**
	 * What the account has left, in US dollars.
	 *
	 * @since 1.0.0
	 *
	 * @return float|null
	 */
	public function get_funds_remaining(): ?float {
		return Field::float( $this->data['funds_remaining'] ?? null );
	}

	/**
	 * How many more queries the funds pay for, at this tier.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function get_queries_remaining(): ?int {
		return Field::int( $this->data['queries_remaining'] ?? null );
	}

	/**
	 * The address's country, ISO 3166-1 alpha-2 (Insights and Factors).
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function get_ip_country(): ?string {
		$code = Field::text( $this->path( 'ip_address', 'country', 'iso_code' ) );

		return null === $code ? null : strtoupper( $code );
	}

	/**
	 * One of the address's traits: `is_anonymous`, `is_anonymous_vpn`,
	 * `is_hosting_provider`, `is_public_proxy`, `is_residential_proxy`,
	 * `is_tor_exit_node` (Insights and Factors).
	 *
	 * MaxMind leaves a trait out when it is false, so on a tier that sends
	 * traits at all a missing one is no, and on Score -- which sends none --
	 * it is null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $trait The trait.
	 *
	 * @return bool|null
	 */
	public function ip_trait( string $trait ): ?bool {
		$traits = Field::map( $this->path( 'ip_address', 'traits' ) );

		if ( null === $traits ) {
			return null;
		}

		return (bool) ( $traits[ $trait ] ?? false );
	}

	/**
	 * Whether the address is a proxy: a public one or a residential one.
	 *
	 * @since 1.0.0
	 *
	 * @return bool|null
	 */
	public function is_proxy(): ?bool {
		$public      = $this->ip_trait( 'is_public_proxy' );
		$residential = $this->ip_trait( 'is_residential_proxy' );

		return null === $public ? null : ( $public || (bool) $residential );
	}

	/**
	 * One of the address's network facts: `isp`, `organization`,
	 * `user_type`, `autonomous_system_number`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $field The field.
	 *
	 * @return string|null
	 */
	public function ip_network( string $field ): ?string {
		return Field::text( $this->path( 'ip_address', 'traits', $field ) );
	}

	/**
	 * One of the email's flags: `is_disposable`, `is_free`, `is_high_risk`
	 * (Insights and Factors, when an email was sent).
	 *
	 * @since 1.0.0
	 *
	 * @param string $flag The flag.
	 *
	 * @return bool|null
	 */
	public function email_flag( string $flag ): ?bool {
		$value = $this->path( 'email', $flag );

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * When MaxMind first saw the email address, `YYYY-MM-DD`.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function get_email_first_seen(): ?string {
		return Field::text( $this->path( 'email', 'first_seen' ) );
	}

	/**
	 * Whether the billing address is in the address's country (Insights
	 * and Factors, when a billing country was sent).
	 *
	 * @since 1.0.0
	 *
	 * @return bool|null
	 */
	public function is_billing_in_ip_country(): ?bool {
		$value = $this->path( 'billing_address', 'is_in_ip_country' );

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * How far the billing address is from where the address is, in
	 * kilometres.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function get_billing_distance_to_ip(): ?int {
		return Field::int( $this->path( 'billing_address', 'distance_to_ip_location' ) );
	}

	/**
	 * One of the card's flags: `is_prepaid`, `is_virtual`, `is_business`
	 * (Insights and Factors, when a card's issuer number was sent).
	 *
	 * @since 1.0.0
	 *
	 * @param string $flag The flag.
	 *
	 * @return bool|null
	 */
	public function card_flag( string $flag ): ?bool {
		$value = $this->path( 'credit_card', $flag );

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * The card's issuing country, ISO 3166-1 alpha-2.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function get_card_country(): ?string {
		$code = Field::text( $this->path( 'credit_card', 'country' ) );

		return null === $code ? null : strtoupper( $code );
	}

	/**
	 * How sure MaxMind is that it has seen this device before, 0 to 100.
	 *
	 * @since 1.0.0
	 *
	 * @return float|null
	 */
	public function get_device_confidence(): ?float {
		return Field::float( $this->path( 'device', 'confidence' ) );
	}

	/**
	 * The reasons behind the score, as MaxMind's codes (Factors).
	 *
	 * @since 1.0.0
	 *
	 * @return string[]|null Null on a tier that gives none.
	 */
	public function get_risk_reason_codes(): ?array {
		$groups = Field::map( $this->data['risk_score_reasons'] ?? null );

		if ( null === $groups ) {
			return null;
		}

		$codes = array();

		foreach ( $groups as $group ) {
			foreach ( (array) ( Field::map( $group['reasons'] ?? null ) ?? array() ) as $reason ) {
				$code = Field::text( is_array( $reason ) ? ( $reason['code'] ?? null ) : null );

				if ( null !== $code ) {
					$codes[] = $code;
				}
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * What MaxMind warned about the request -- a field it could not read,
	 * say -- as its codes.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function get_warning_codes(): array {
		$codes = array();

		foreach ( (array) ( Field::map( $this->data['warnings'] ?? null ) ?? array() ) as $warning ) {
			$code = Field::text( is_array( $warning ) ? ( $warning['code'] ?? null ) : null );

			if ( null !== $code ) {
				$codes[] = $code;
			}
		}

		return $codes;
	}

	/**
	 * A value some levels down, or null when any level is missing.
	 *
	 * @param string ...$keys The keys, outermost first.
	 *
	 * @return mixed
	 */
	private function path( string ...$keys ): mixed {
		$value = $this->data;

		foreach ( $keys as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}

			$value = $value[ $key ];
		}

		return $value;
	}
}
