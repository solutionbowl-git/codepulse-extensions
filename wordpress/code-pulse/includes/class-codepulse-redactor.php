<?php
/**
 * Redaction of credential-shaped strings, applied to every file before it is uploaded.
 *
 * This mirrors extensions/npm/src/redact.js rule for rule. It is a safety net: files that
 * are *about* secrets (wp-config.php, .env, *.pem, id_rsa) are excluded wholesale by the
 * collector and never reach here.
 *
 * @package CodePulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CodePulse_Redactor {

	/**
	 * Values that look like a secret but carry no risk; redacting them would only make the
	 * analysis worse.
	 */
	const PLACEHOLDER = '/^(?:x+|y+|\*+|\.+|-+|changeme|change[-_]me|placeholder|your[-_ ][\w -]*|my[-_ ][\w -]*|todo|example|example[-_][\w-]*|null|none|undefined|false|true|secret|password|test|dummy|\$\{[^}]*\}|\$[A-Z_]+|\{\{[^}]*\}\}|<[^>]*>|%[A-Za-z_]+%|put your unique phrase here)$/i';

	/**
	 * The rules, in order. Each one replaces only the secret itself.
	 *
	 * @return array
	 */
	public static function rules() {
		return array(
			// Our own key: the one thing we must never send back to ourselves.
			array(
				'name' => 'codepulse-key',
				're'   => '/cp_ext_[A-Za-z0-9_-]{20,}/',
			),
			array(
				'name' => 'private-key-block',
				're'   => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----[\s\S]*?-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----/',
			),
			array(
				'name' => 'aws-access-key-id',
				're'   => '/\b(?:AKIA|ASIA|AGPA|AIDA|AROA|ANPA|ANVA)[0-9A-Z]{16}\b/',
			),
			array(
				'name' => 'github-token',
				're'   => '/\bgh[pousr]_[A-Za-z0-9]{36,}\b/',
			),
			array(
				'name' => 'slack-token',
				're'   => '/\bxox[abposr]-[A-Za-z0-9-]{10,}\b/',
			),
			array(
				'name' => 'stripe-key',
				're'   => '/\b[sr]k_(?:live|test)_[A-Za-z0-9]{16,}\b/',
			),
			array(
				'name' => 'razorpay-key',
				're'   => '/\brzp_(?:live|test)_[A-Za-z0-9]{10,}\b/',
			),
			array(
				'name' => 'google-api-key',
				're'   => '/\bAIza[0-9A-Za-z_-]{35}\b/',
			),
			array(
				'name' => 'openai-key',
				're'   => '/\bsk-(?:proj-)?[A-Za-z0-9_-]{20,}\b/',
			),
			array(
				'name' => 'jwt',
				're'   => '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/',
			),
			array(
				'name'        => 'bearer-token',
				're'          => '/\b([Bb]earer|BEARER)\s+([A-Za-z0-9._~+\/=-]{16,})/',
				'replacement' => '$1 [REDACTED:bearer-token]',
				'value_group' => 2,
			),
			array(
				'name'        => 'url-credentials',
				're'          => '/\b([a-z][a-z0-9+.-]*:\/\/)[^\s:\/@\'"]+:[^\s:\/@\'"]+@/i',
				'replacement' => '$1[REDACTED:url-credentials]@',
				'value_group' => 0,
			),
			// define( 'DB_PASSWORD', '...' ) — how WordPress itself stores credentials and salts.
			array(
				'name'        => 'php-define-secret',
				're'          => '/(\bdefine\s*\(\s*[\'"][A-Za-z0-9_]*(?:PASS|PASSWORD|SECRET|TOKEN|KEY|SALT|NONCE|AUTH|USER)[A-Za-z0-9_]*[\'"]\s*,\s*)([\'"])([^\'"\n]{6,})\2/i',
				'replacement' => '$1$2[REDACTED:php-define-secret]$2',
				'value_group' => 3,
			),
			// $api_key = '...' / 'secret' => '...'
			array(
				'name'        => 'assigned-secret',
				're'          => '/\b([A-Za-z0-9_.$-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth|salt|nonce)[A-Za-z0-9_.$-]*)([\'"]?\s*(?:=>|[:=])\s*)([\'"])([^\'"\n]{6,})\3/i',
				'replacement' => '$1$2$3[REDACTED:assigned-secret]$3',
				'value_group' => 4,
			),
			// Unquoted values, one per line: docker-compose, YAML, INI and Makefile style.
			//   POSTGRES_PASSWORD: s3cret-value
			// The value may hold no whitespace and no bracket, so prose and calls such as
			// `$password = get_password( $user )` are left alone.
			array(
				'name'        => 'assigned-secret',
				're'          => '/^([ \t]*(?:-[ \t]+)?[\'"]?)([A-Za-z0-9_.$-]*(?:passwd|password|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|auth|salt|nonce)[A-Za-z0-9_.$-]*)([\'"]?[ \t]*(?:=>|[:=])[ \t]*)([^\s\'"#=\n][^\s#\n]{4,})[ \t]*$/im',
				'replacement' => '$1$2$3[REDACTED:assigned-secret]',
				'value_group' => 4,
				'skip_if'     => '/[()]/',
			),
		);
	}

	/**
	 * Redact credential-shaped substrings.
	 *
	 * @param string $content File contents.
	 * @return array {content: string, redactions: array<string,int>}
	 */
	public static function redact( $content ) {
		$out    = (string) $content;
		$counts = array();

		foreach ( self::rules() as $rule ) {
			$name        = $rule['name'];
			$replacement = isset( $rule['replacement'] ) ? $rule['replacement'] : '[REDACTED:' . $name . ']';
			$value_group = isset( $rule['value_group'] ) ? $rule['value_group'] : 0;
			$skip_if     = isset( $rule['skip_if'] ) ? $rule['skip_if'] : '';

			$out = preg_replace_callback(
				$rule['re'],
				function ( $m ) use ( $name, $replacement, $value_group, $skip_if, &$counts ) {
					$value = isset( $m[ $value_group ] ) ? $m[ $value_group ] : $m[0];
					if ( preg_match( self::PLACEHOLDER, trim( $value ) ) ) {
						return $m[0];
					}
					// An earlier rule already took this one out; redacting it again would only
					// throw away the hint about what kind of secret it was.
					if ( false !== strpos( $value, '[REDACTED:' ) ) {
						return $m[0];
					}
					// A rule can refuse a value that is really code, not a credential.
					if ( $skip_if && preg_match( $skip_if, $value ) ) {
						return $m[0];
					}
					$counts[ $name ] = isset( $counts[ $name ] ) ? $counts[ $name ] + 1 : 1;

					$result = $replacement;
					for ( $i = count( $m ) - 1; $i >= 1; $i-- ) {
						$result = str_replace( '$' . $i, $m[ $i ], $result );
					}
					return $result;
				},
				$out
			);
		}

		return array(
			'content'    => $out,
			'redactions' => $counts,
		);
	}

	/**
	 * Strip anything key-shaped out of text we are about to display or log.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function scrub( $text ) {
		return preg_replace( '/cp_ext_[A-Za-z0-9_-]{6,}/', 'cp_ext_***', (string) $text );
	}
}
