<?php
/**
 * Signed requests to the checkout service of GTB.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** The contract is demo-shop/SCHNITTSTELLE.md in the GTB repository. */
final class Client {
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	private function __construct( public readonly string $origin, public readonly string $seal_id, private readonly string $key_file ) {}

	/** Without a complete configuration the shop still works, but every checkout answers GTB_UNAVAILABLE. */
	public static function from_environment(): self {
		return new self( (string) getenv( 'GTB_ORIGIN' ), (string) getenv( 'GTB_SEAL_ID' ), (string) getenv( 'GTB_SEAL_KEY_FILE' ) );
	}

	/** HTTPS only, except for the test service. */
	public function is_configured(): bool {
		return 1 === preg_match( '~^(https://[a-z0-9.-]+(:\d+)?|http://mock-gtb:\d+)$~D', $this->origin )
			&& 1 === preg_match( '/^GS(-[0-9A-HJKMNP-TV-Z]{5}){4}$/D', $this->seal_id );
	}

	public function seal_url(): string {
		return $this->origin . '/siegel/' . $this->seal_id;
	}

	/**
	 * Opens a request.
	 *
	 * @param array<string, mixed> $claims Purpose and, for an order, its content.
	 * @return array{request: string, qrPng: string}
	 * @throws Gtb_Error When GTB does not open it.
	 */
	public function open( array $claims ): array {
		$opened = $this->call( 'open', $claims );
		if ( ! self::is_uuid( $opened['request'] ?? null ) || ! is_string( $opened['qrPng'] ?? null )
			|| ! preg_match( '~^[A-Za-z0-9+/]+={0,2}$~D', $opened['qrPng'] ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		return $opened;
	}

	/**
	 * Current state of a request.
	 *
	 * @param string $request Request ID.
	 * @param bool   $cancel  Whether to end it. An approved request stays approved.
	 * @throws Gtb_Error When GTB does not answer.
	 */
	public function state( string $request, bool $cancel ): string {
		$state = $this->call( $cancel ? 'cancel' : 'status', array( 'request' => $request ) )['state'] ?? null;
		if ( ! in_array( $state, array( 'OPEN', 'SCANNED', 'APPROVED', 'DECLINED', 'EXPIRED', 'CANCELLED' ), true ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		return $state;
	}

	/**
	 * Result of an approved request. May be repeated.
	 *
	 * @param string $request Request ID.
	 * @return array<string, mixed>
	 * @throws Gtb_Error When GTB does not answer.
	 */
	public function redeem( string $request ): array {
		return $this->call( 'redeem', array( 'request' => $request ) );
	}

	public static function is_uuid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::UUID, $value );
	}

	/**
	 * Sends one signed request.
	 *
	 * @param string               $operation Operation of the contract.
	 * @param array<string, mixed> $claims    Its fields.
	 * @return array<string, mixed>
	 * @throws Gtb_Error When GTB refuses or does not answer.
	 */
	private function call( string $operation, array $claims ): array {
		if ( ! $this->is_configured() ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		$now    = time();
		$answer = wp_remote_post(
			$this->origin . '/shop/v1/' . $operation,
			array(
				'headers'     => array(
					'Content-Type' => 'application/jose',
					'Accept'       => 'application/json',
				),
				'body'        => $this->sign(
					$claims + array(
						'iss' => $this->seal_id,
						'aud' => $this->origin,
						'op'  => $operation,
						'iat' => $now,
						'exp' => $now + 60,
						'jti' => bin2hex( random_bytes( 16 ) ),
					)
				),
				'timeout'     => 8,
				'redirection' => 0,
				// The default names the address of the shop and the WordPress version.
				'user-agent'  => 'gtb-checkout',
			)
		);
		$status = is_wp_error( $answer ) ? 0 : (int) wp_remote_retrieve_response_code( $answer );
		if ( 403 === $status ) {
			throw new Gtb_Error( 'SEAL_REJECTED', 403 );
		}
		$result = 200 === $status ? json_decode( wp_remote_retrieve_body( $answer ), true ) : null;
		if ( ! is_array( $result ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE', $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An integer.
		}
		return $result;
	}

	/**
	 * Compact JWS with ES256 (RFC 7515).
	 *
	 * @param array<string, mixed> $claims Claims.
	 * @throws Gtb_Error Without a usable key.
	 */
	private function sign( array $claims ): string {
		$pem = is_readable( $this->key_file ) ? file_get_contents( $this->key_file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$key = $pem ? openssl_pkey_get_private( $pem ) : false;
		if ( ! $key || 'prime256v1' !== ( openssl_pkey_get_details( $key )['ec']['curve_name'] ?? '' ) ) {
			error_log( 'gtb-checkout: seal key is missing or no P-256 key' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- For the operator.
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		$header = array(
			'alg' => 'ES256',
			'typ' => 'gtb-shop+jws',
			'kid' => $this->seal_id,
		);
		$text   = self::base64( self::json( $header ) ) . '.' . self::base64( self::json( $claims ) );
		openssl_sign( $text, $der, $key, OPENSSL_ALGO_SHA256 );
		return $text . '.' . self::base64( self::raw_signature( $der ) );
	}

	/** JWS wants r and s with 32 bytes each, OpenSSL returns a DER structure. */
	private static function raw_signature( string $der ): string {
		$offset = 2;
		$raw    = '';
		for ( $part = 0; $part < 2; $part++ ) {
			$length  = ord( $der[ $offset + 1 ] );
			$raw    .= str_pad( ltrim( substr( $der, $offset + 2, $length ), "\0" ), 32, "\0", STR_PAD_LEFT );
			$offset += 2 + $length;
		}
		return $raw;
	}

	private static function json( array $value ): string {
		return (string) wp_json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private static function base64( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by the JWS format.
	}
}
