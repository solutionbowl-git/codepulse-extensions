<?php
/**
 * The Code Pulse extension API.
 *
 * Three calls, exactly as the server defines them. The key only ever appears in an
 * Authorization header — never in a URL, never in an error message, never in the page.
 *
 * @package CodePulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CodePulse_Client {

	/** The four refusals the server documents. Their messages are shown to the admin verbatim. */
	const REFUSALS = array( 'invalid_key', 'revoked', 'account_suspended', 'no_active_subscription' );

	/** @var string */
	protected $key;

	/** @var string */
	protected $base_url;

	/** @var string */
	protected $project;

	/**
	 * @param string $key      Extension key.
	 * @param string $base_url Code Pulse base URL.
	 * @param string $project  Project name reported to Code Pulse.
	 */
	public function __construct( $key, $base_url, $project ) {
		$this->key      = (string) $key;
		$this->base_url = untrailingslashit( (string) $base_url );
		$this->project  = (string) $project;
	}

	/**
	 * Hosts where plain http is a developer running the platform on their own machine,
	 * not a mistake that would put the key on the wire in cleartext.
	 *
	 * @var array
	 */
	protected static $local_hosts = array( 'localhost', '127.0.0.1', '::1', '0.0.0.0', 'host.docker.internal' );

	/**
	 * Refuse to send the key over plain http to anything but a local machine.
	 *
	 * @param string $base_url Base URL to check.
	 * @return true|WP_Error
	 */
	public static function require_tls( $base_url ) {
		$scheme = strtolower( (string) wp_parse_url( $base_url, PHP_URL_SCHEME ) );
		if ( 'https' === $scheme || '' === $scheme ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $base_url, PHP_URL_HOST ) );
		if ( 'http' === $scheme && ( in_array( $host, self::$local_hosts, true ) || substr( $host, -10 ) === '.localhost' ) ) {
			return true;
		}

		return new WP_Error(
			'codepulse_insecure_url',
			sprintf(
				/* translators: 1: URL scheme, 2: host name. */
				__( 'Refusing to send your Code Pulse key over %1$s:// to %2$s. Use an https:// URL — plain http would put the key on the wire in cleartext.', 'code-pulse' ),
				$scheme ? $scheme : '?',
				$host ? $host : $base_url
			)
		);
	}

	/**
	 * @param string $method POST or GET.
	 * @param string $path   Path below /papi/ext.
	 * @param array  $body   Request body, or null.
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error The `data` object on success.
	 */
	protected function request( $method, $path, $body = null, $timeout = 120 ) {
		$tls = self::require_tls( $this->base_url );
		if ( is_wp_error( $tls ) ) {
			return $tls;
		}
		$url  = $this->base_url . '/papi/ext' . $path;
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				// The only place the key ever appears.
				'Authorization' => 'Bearer ' . $this->key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = ( 'GET' === $method ) ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'codepulse_network',
				sprintf(
					/* translators: 1: host, 2: error message */
					__( 'Could not reach Code Pulse at %1$s: %2$s', 'code-pulse' ),
					$this->base_url,
					CodePulse_Redactor::scrub( $response->get_error_message() )
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$parsed = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			if ( ! is_array( $parsed ) || empty( $parsed['status'] ) ) {
				return new WP_Error( 'codepulse_bad_response', __( 'Code Pulse returned an unexpected response.', 'code-pulse' ) );
			}
			return isset( $parsed['data'] ) ? $parsed['data'] : array();
		}

		$code = is_array( $parsed ) && isset( $parsed['code'] ) ? $parsed['code'] : '';
		$message = is_array( $parsed ) && isset( $parsed['message'] )
			? CodePulse_Redactor::scrub( $parsed['message'] )
			: sprintf(
				/* translators: %d: HTTP status code */
				__( 'Code Pulse refused the request (HTTP %d).', 'code-pulse' ),
				$status
			);

		if ( in_array( $code, self::REFUSALS, true ) ) {
			// The server's own wording, which tells the admin what to do about it.
			return new WP_Error( 'codepulse_refused_' . $code, $message, array( 'refusal' => $code ) );
		}
		if ( 429 === $status ) {
			return new WP_Error( 'codepulse_rate_limited', __( 'Too many requests for this key (the limit is 30 a minute). Wait a minute and try again.', 'code-pulse' ) );
		}
		if ( 413 === $status ) {
			return new WP_Error( 'codepulse_too_large', $message );
		}
		return new WP_Error( 'codepulse_http_' . $status, $message );
	}

	/**
	 * Called before any work is done. Fails with the server's message if the key is refused.
	 *
	 * @return array|WP_Error
	 */
	public function activate() {
		return $this->request(
			'POST',
			'/activate',
			array(
				'project_name'      => $this->project,
				'extension_version' => CODEPULSE_VERSION,
			),
			30
		);
	}

	/**
	 * @param array $files Each: array( 'path' => ..., 'content' => ... ).
	 * @return array|WP_Error
	 */
	public function scan( $files ) {
		return $this->request(
			'POST',
			'/scan',
			array(
				'project_name'      => $this->project,
				'extension_version' => CODEPULSE_VERSION,
				'files'             => $files,
			),
			180
		);
	}

	/**
	 * @param int $id Scan id.
	 * @return array|WP_Error
	 */
	public function get_scan( $id ) {
		return $this->request( 'GET', '/scan/' . rawurlencode( (string) (int) $id ), null, 30 );
	}
}
