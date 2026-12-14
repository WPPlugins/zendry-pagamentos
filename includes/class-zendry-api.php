<?php
/**
 * Zendry public API client.
 *
 * Docs: https://finance.zendry.co/docs — authentication with the account's API key (Bearer). The environment
 * (production or test) comes from the key itself: a test key only creates test charges.
 *
 * @package ZendryPagamentos
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over wp_remote_request. Every method returns the decoded body or a WP_Error.
 * The API key never goes to logs.
 */
class Zendry_API {

	const BASE_URL = 'https://finance.zendry.co/api/public/v1';

	/**
	 * Account API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Constructor.
	 *
	 * @param string $api_key Account API key.
	 */
	public function __construct( $api_key ) {
		$this->api_key = trim( (string) $api_key );
	}

	/**
	 * Base URL of the API (filterable, for development).
	 *
	 * @return string
	 */
	public static function base_url() {
		return untrailingslashit( apply_filters( 'zendry_pagamentos_api_base_url', self::BASE_URL ) );
	}

	/**
	 * Creates a Pix charge (dynamic QR Code).
	 *
	 * @param int    $amount_cents Amount in cents.
	 * @param string $description  Text shown to the payer and in the Zendry panel (max 140).
	 * @param string $external_id  Our reference: the WooCommerce order key.
	 * @param int    $expires_in   QR Code validity in seconds (60 to 86400).
	 * @return array|WP_Error {id, status, amount_cents, description, external_id, pix_code, created_at}
	 */
	public function create_pix_charge( $amount_cents, $description, $external_id, $expires_in ) {
		return $this->request(
			'POST',
			'/charges',
			array(
				'amount_cents' => (int) $amount_cents,
				'description'  => self::limit( $description, 140 ),
				'external_id'  => self::limit( $external_id, 140 ),
				'expires_in'   => max( 60, min( 86400, (int) $expires_in ) ),
			)
		);
	}

	/**
	 * Reads a Pix charge. Zendry answers once a minute for the same charge and key; before that it answers 429
	 * (code too_many_requests) — see is_rate_limited() and find_charge().
	 *
	 * @param string $charge_id Charge id.
	 * @return array|WP_Error {id, status: pending|paid|expired, paid_at, end_to_end_id, environment, payer, ...}
	 */
	public function get_charge( $charge_id ) {
		return $this->request( 'GET', '/charges/' . rawurlencode( $charge_id ) );
	}

	/**
	 * Lists the newest Pix charges of the key's environment (no per-charge limit).
	 *
	 * @param string $status pending|paid|expired, or '' for all.
	 * @param int    $limit  1 to 100.
	 * @return array|WP_Error {charges: [{id, status, amount_cents, external_id, environment, payer, ...}]}
	 */
	public function list_charges( $status = '', $limit = 100 ) {
		$query = array( 'limit' => max( 1, min( 100, (int) $limit ) ) );
		if ( '' !== $status ) {
			$query['status'] = $status;
		}
		return $this->request( 'GET', '/charges?' . http_build_query( $query ) );
	}

	/**
	 * Looks for one charge among the newest ones of a status. Used when the charge itself was read less than a
	 * minute ago: a charge that has just been paid is at the top of the paid list.
	 *
	 * @param string $charge_id Charge id.
	 * @param string $status    pending|paid|expired, or '' for all.
	 * @return array|null|WP_Error The charge, null when it is not among the newest ones, or the error.
	 */
	public function find_charge( $charge_id, $status = '' ) {
		$list = $this->list_charges( $status, 100 );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		foreach ( isset( $list['charges'] ) && is_array( $list['charges'] ) ? $list['charges'] : array() as $charge ) {
			if ( is_array( $charge ) && isset( $charge['id'] ) && (string) $charge['id'] === (string) $charge_id ) {
				return $charge;
			}
		}
		return null;
	}

	/**
	 * Is this error Zendry's "read this charge again in a minute"?
	 *
	 * @param mixed $error Result of a call.
	 * @return bool
	 */
	public static function is_rate_limited( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data = $error->get_error_data();
		return is_array( $data ) && ( 429 === (int) ( $data['status'] ?? 0 ) || 'too_many_requests' === ( $data['code'] ?? '' ) );
	}

	/**
	 * Test environment only: marks the charge as paid, as if the payer had paid it.
	 *
	 * @param string $charge_id Charge id.
	 * @return array|WP_Error
	 */
	public function simulate_payment( $charge_id ) {
		return $this->request( 'POST', '/charges/' . rawurlencode( $charge_id ) . '/simulate_payment', array() );
	}

	/**
	 * Creates a card payment link: the customer pays on the Zendry page and comes back to `return_url`.
	 *
	 * @param int    $amount_cents     Amount in cents.
	 * @param string $description      Text shown on the page and in the Zendry panel (max 140).
	 * @param string $external_id      Our reference: the WooCommerce order key (comes back in the card.approved notice).
	 * @param int    $max_installments 1 to 21.
	 * @param bool   $pass_fee         The customer pays the installment interest.
	 * @param int    $expires_in       Validity in seconds (300 to 2592000).
	 * @param string $return_url       Where the page sends the customer after paying.
	 * @return array|WP_Error {id, url, state, amount_cents, external_id, methods, max_installments, expires_at, ...}
	 */
	public function create_payment_link( $amount_cents, $description, $external_id, $max_installments, $pass_fee, $expires_in, $return_url ) {
		return $this->request(
			'POST',
			'/payment_links',
			array(
				'amount_cents'         => (int) $amount_cents,
				'description'          => self::limit( $description, 140 ),
				'external_id'          => self::limit( $external_id, 140 ),
				'methods'              => array( 'card' ),
				'max_installments'     => max( 1, min( 21, (int) $max_installments ) ),
				'pass_fee_to_customer' => (bool) $pass_fee,
				'expires_in'           => max( 300, min( 30 * 86400, (int) $expires_in ) ),
				'return_url'           => (string) $return_url,
			)
		);
	}

	/**
	 * Reads a payment link: its state and, once paid, how it was paid.
	 *
	 * @param string $link_id Link id.
	 * @return array|WP_Error {id, state: active|paid|expired|canceled, amount_cents, external_id, payment: {method,
	 *                        paid_at, installments, amount_cents}|null, ...}
	 */
	public function get_payment_link( $link_id ) {
		return $this->request( 'GET', '/payment_links/' . rawurlencode( $link_id ) );
	}

	/**
	 * Lists the account's webhook endpoints.
	 *
	 * @return array|WP_Error {endpoints: [{id, url, events, active, ...}]}
	 */
	public function list_webhook_endpoints() {
		return $this->request( 'GET', '/webhook_endpoints' );
	}

	/**
	 * Registers a webhook endpoint. Zendry answers with the endpoint's own `signing_secret`, the key of the
	 * X-Zendry-Signature of every notice sent to it — only in this answer.
	 *
	 * @param string   $url    Store address that receives the notices.
	 * @param string[] $events Events.
	 * @param string   $label  Name shown in the Zendry panel.
	 * @return array|WP_Error {id, url, events, active, ..., signing_secret}
	 */
	public function create_webhook_endpoint( $url, array $events, $label ) {
		return $this->request(
			'POST',
			'/webhook_endpoints',
			array(
				'url'    => $url,
				'events' => array_values( $events ),
				'label'  => self::limit( $label, 80 ),
			)
		);
	}

	/**
	 * Updates a webhook endpoint.
	 *
	 * @param string $id     Endpoint id.
	 * @param array  $fields Fields to change (events, active, label).
	 * @return array|WP_Error
	 */
	public function update_webhook_endpoint( $id, array $fields ) {
		return $this->request( 'PATCH', '/webhook_endpoints/' . rawurlencode( $id ), $fields );
	}

	/**
	 * Removes a webhook endpoint.
	 *
	 * @param string $id Endpoint id.
	 * @return array|WP_Error
	 */
	public function delete_webhook_endpoint( $id ) {
		return $this->request( 'DELETE', '/webhook_endpoints/' . rawurlencode( $id ) );
	}

	/**
	 * Performs the request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path after the base URL.
	 * @param array|null $body   JSON body.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null ) {
		if ( '' === $this->api_key ) {
			return new WP_Error( 'zendry_no_key', __( 'Zendry API key not configured.', 'zendry-pagamentos' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'User-Agent'    => self::user_agent(),
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( empty( $body ) ? new stdClass() : $body );
		}

		$response = wp_remote_request( self::base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'zendry_network',
				__( 'Could not reach Zendry. Please try again in a few moments.', 'zendry-pagamentos' ),
				array( 'detail' => $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 ) {
			// 204 (removal) has no body.
			return is_array( $json ) ? $json : array();
		}

		$message = is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] )
			? $json['error']
			: sprintf( 'HTTP %d', $status );

		return new WP_Error(
			'zendry_api',
			$message,
			array(
				'status' => $status,
				'code'   => is_array( $json ) && isset( $json['code'] ) ? (string) $json['code'] : '',
			)
		);
	}

	/**
	 * User-Agent identifying the plugin (helps Zendry support).
	 *
	 * @return string
	 */
	private static function user_agent() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : '?';
		return sprintf( 'ZendryPagamentos/%s WordPress/%s WooCommerce/%s', ZENDRY_PAGAMENTOS_VERSION, get_bloginfo( 'version' ), $wc );
	}

	/**
	 * Cuts a text to the API limit.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private static function limit( $text, $limit ) {
		$text = trim( wp_strip_all_tags( (string) $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
