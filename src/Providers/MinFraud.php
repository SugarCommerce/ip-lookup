<?php
/**
 * MinFraud
 *
 * @package   SugarCommerce\IpLookup
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\IpLookup\Providers;

use SugarCommerce\IpLookup\Models\MinFraud\Response;
use SugarCommerce\IpLookup\Models\Result;
use SugarCommerce\IpLookup\Provider;
use SugarCommerce\IpLookup\Support\Address;
use SugarCommerce\IpLookup\Support\Field;
use SugarCommerce\IpLookup\Traits\MinFraud\Transaction;
use SugarCommerce\Network\Remote\Service;
use WP_Error;

/**
 * MaxMind's minFraud (https://dev.maxmind.com/minfraud/): a transaction
 * scored as a whole -- the address, the email, the billing address, the
 * amount -- rather than an address on its own. Three tiers, each a
 * different price per query: Score gives the risk score; Insights adds
 * what MaxMind knows about each part; Factors adds the reasons behind the
 * score.
 *
 * assess() scores a checkout; lookup() scores an address alone, for the
 * common answer. A paid service with no free allowance: it answers nothing
 * without an account id and a licence key.
 *
 * @since 1.0.0
 */
class MinFraud extends Service implements Provider {

	use Transaction;

	/**
	 * The provider's id: part of its cache keys, and the start of its
	 * error codes.
	 */
	protected const string ID = 'minfraud';

	/**
	 * The provider's name, for error messages.
	 */
	protected const string NAME = 'MaxMind minFraud';

	/**
	 * The family whose cache keys its answers are kept under, shared by
	 * every IP lookup provider.
	 */
	protected const string CACHE_GROUP = 'iplookup';

	/**
	 * A day: one checkout asked about twice -- before and after payment --
	 * is one query.
	 */
	protected const int CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * The API, before the tier.
	 */
	private const string ENDPOINT = 'https://minfraud.maxmind.com/minfraud/v2.0/';

	/**
	 * The risk score alone.
	 */
	public const string SCORE = 'score';

	/**
	 * The score, and what MaxMind knows about each part.
	 */
	public const string INSIGHTS = 'insights';

	/**
	 * Insights, and the reasons behind the score.
	 */
	public const string FACTORS = 'factors';

	/**
	 * The account the licence key belongs to.
	 *
	 * @var string
	 */
	private string $account_id;

	/**
	 * Which tier to ask.
	 *
	 * @var string
	 */
	private string $tier = self::SCORE;

	/**
	 * Build the client.
	 *
	 * @since 1.0.0
	 *
	 * @param string $account_id  The MaxMind account id.
	 * @param string $license_key The licence key, from the account page.
	 * @param array  $args        The settings every provider takes
	 *                            (`cache`, `cache_ttl`, `failure_ttl`,
	 *                            `timeout`), and `tier` -- `score`
	 *                            (default), `insights` or `factors`.
	 */
	public function __construct( string $account_id = '', #[\SensitiveParameter] string $license_key = '', array $args = array() ) {
		parent::__construct( $license_key, $args );

		$this->account_id = trim( $account_id );

		if ( isset( $args['tier'] ) ) {
			$this->set_tier( (string) $args['tier'] );
		}
	}

	/**
	 * The tiers, named for people.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public static function tiers(): array {
		return array(
			self::SCORE    => __( 'Score', 'sugarcommerce' ),
			self::INSIGHTS => __( 'Insights', 'sugarcommerce' ),
			self::FACTORS  => __( 'Factors', 'sugarcommerce' ),
		);
	}

	/**
	 * Ask another tier. One this does not know is Score.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tier `score`, `insights` or `factors`.
	 *
	 * @return static
	 */
	public function set_tier( string $tier ): static {
		$tier       = strtolower( trim( $tier ) );
		$this->tier = isset( self::tiers()[ $tier ] ) ? $tier : self::SCORE;

		return $this;
	}

	/**
	 * The tier asked.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_tier(): string {
		return $this->tier;
	}

	/**
	 * The account id.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_account_id(): string {
		return $this->account_id;
	}

	/**
	 * Score a transaction.
	 *
	 * The answer is kept for the cache lifetime under the request it
	 * answered, so the same checkout asked again costs nothing; a failure
	 * is remembered for a minute, so an outage costs one timeout, not one
	 * per customer.
	 *
	 * @since 1.0.0
	 *
	 * @param array $transaction What the shop knows: see transaction_body().
	 *
	 * @return Response|WP_Error
	 */
	public function assess( array $transaction ): Response|WP_Error {
		if ( '' === $this->account_id || '' === $this->api_key ) {
			return $this->error( 'missing_key', __( 'MaxMind minFraud needs an account ID and a licence key.', 'sugarcommerce' ) );
		}

		$body = self::transaction_body( $transaction );

		$data = $this->remember(
			$this->tier . '|' . $this->account_id . '|' . (string) wp_json_encode( $body ),
			fn () => $this->fetch( $body )
		);

		return is_wp_error( $data ) ? $data : new Response( $data );
	}

	/**
	 * Score an address alone, answered the common way.
	 *
	 * The address's own risk is the risk score. On Insights and Factors the
	 * answer also says proxy, VPN, Tor, hosting, country and network; on
	 * Score it says nothing else.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ip The address.
	 *
	 * @return Result|WP_Error
	 */
	#[\Override]
	public function lookup( string $ip ): Result|WP_Error {
		$address = Address::canonical( $ip );

		if ( null === $address ) {
			return $this->invalid_ip( trim( $ip ) );
		}

		$response = $this->assess( array( 'ip' => $address ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$risk = $response->get_ip_risk();

		return new Result(
			self::ID,
			$address,
			array(
				'risk_score'      => null === $risk ? null : (int) round( $risk ),
				'is_proxy'        => $response->is_proxy(),
				'is_vpn'          => $response->ip_trait( 'is_anonymous_vpn' ),
				'is_tor'          => $response->ip_trait( 'is_tor_exit_node' ),
				'is_hosting'      => $response->ip_trait( 'is_hosting_provider' ),
				'country_code'    => $response->get_ip_country(),
				'asn'             => $response->ip_network( 'autonomous_system_number' ),
				'isp'             => $response->ip_network( 'isp' ),
				'organisation'    => $response->ip_network( 'organization' ),
				'connection_type' => $response->ip_network( 'user_type' ),
			),
			$response
		);
	}

	/**
	 * What a minFraud error body says: its `error`, with its `code` kept.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data The decoded error body.
	 *
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	#[\Override]
	protected function explain( array $data ): array {
		$code = is_scalar( $data['code'] ?? null ) ? (string) $data['code'] : '';

		return array(
			Field::message( $data['error'] ?? null, '' ),
			'' === $code ? array() : array( 'code' => $code ),
		);
	}

	/**
	 * Ask the API.
	 *
	 * @param array $body The request body.
	 *
	 * @return array|WP_Error The decoded answer.
	 * @since 1.0.0
	 */
	private function fetch( array $body ): array|WP_Error {
		$data = $this->reply(
			$this->request(
				'POST',
				self::ENDPOINT . $this->tier,
				array(
					'headers' => array(
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic credentials, not obfuscation.
						'Authorization' => 'Basic ' . base64_encode( $this->account_id . ':' . $this->api_key ),
						'Content-Type'  => 'application/json',
					),
					'body'    => (string) wp_json_encode( $body ),
					'timeout' => 10,
				)
			)
		);

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( ! isset( $data['risk_score'] ) ) {
			return $this->error( 'bad_response', __( 'MaxMind minFraud returned a response that could not be read.', 'sugarcommerce' ) );
		}

		return $data;
	}
}
