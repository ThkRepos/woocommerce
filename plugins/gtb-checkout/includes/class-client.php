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
	/** HTTPS only, except for the test service. */
	private const ORIGIN = '~^(https://[a-z0-9.-]+(:\d+)?|http://mock-gtb:\d+)$~D';
	private const UUID   = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	/** What GTB accepts as a page to return to. */
	private const PATH = '~^/(?:[A-Za-z0-9._\~%-]+(?:/[A-Za-z0-9._\~%-]+)*/?)?$~D';

	private function __construct(
		public readonly string $origin,
		public readonly string $seal_id,
		private readonly string $key_file,
		private readonly string $accounting,
	) {}

	/** Without a complete configuration the shop still works, but every checkout answers GTB_UNAVAILABLE. */
	public static function from_environment(): self {
		return new self(
			(string) getenv( 'GTB_ORIGIN' ),
			(string) getenv( 'GTB_SEAL_ID' ),
			(string) getenv( 'GTB_SEAL_KEY_FILE' ),
			(string) getenv( 'GTB_INVOICE_ORIGIN' )
		);
	}

	public function is_configured(): bool {
		return 1 === preg_match( self::ORIGIN, $this->origin )
			&& 1 === preg_match( '/^GS(-[0-9A-HJKMNP-TV-Z]{5}){4}$/D', $this->seal_id );
	}

	/** Whether approved orders go to Rechly for the invoice. */
	public function has_accounting(): bool {
		return $this->is_configured() && 1 === preg_match( self::ORIGIN, $this->accounting );
	}

	public function seal_url(): string {
		return $this->origin . '/siegel/' . $this->seal_id;
	}

	/**
	 * Opens a request.
	 *
	 * @param array<string, mixed> $claims Purpose and, for an order, its content.
	 * @param string               $page   Page of the shop to which the app returns on the same phone.
	 * @return array{request: string, qrPng: string, appLink: ?string} No link when GTB offers none.
	 * @throws Gtb_Error When GTB does not open it.
	 */
	public function open( array $claims, string $page ): array {
		$path = (string) wp_parse_url( $page, PHP_URL_PATH );
		if ( strlen( $path ) <= 200 && 1 === preg_match( self::PATH, $path ) ) {
			$claims['back'] = $path;
		}
		$opened = $this->call( 'open', $claims );
		if ( ! self::is_uuid( $opened['request'] ?? null ) || ! is_string( $opened['qrPng'] ?? null )
			|| ! preg_match( '~^[A-Za-z0-9+/]+={0,2}$~D', $opened['qrPng'] ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		$link = $opened['appLink'] ?? null;
		return array(
			'request' => $opened['request'],
			'qrPng'   => $opened['qrPng'],
			'appLink' => is_string( $link ) && preg_match( '~^gtb-lab://open\?code=[A-Za-z0-9%-]{1,200}$~D', $link ) ? $link : null,
		);
	}

	/**
	 * Hands over the one-time code that the app has given to the browser. The request must come from the session of this
	 * browser, because GTB relies on that. A wrong or used code changes nothing, the state decides.
	 *
	 * @param string $request Request ID.
	 * @param string $code    Code.
	 * @throws Gtb_Error When GTB does not answer.
	 */
	public function take_return( string $request, string $code ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $code ) ) {
			return;
		}
		try {
			$this->call(
				'return',
				array(
					'request' => $request,
					'code'    => $code,
				)
			);
		} catch ( Gtb_Error $e ) {
			if ( 409 !== $e->getCode() ) {
				throw $e;
			}
		}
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
		if ( ! in_array( $state, array( 'OPEN', 'SCANNED', 'RETURN', 'APPROVED', 'DECLINED', 'EXPIRED', 'CANCELLED' ), true ) ) {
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

	/**
	 * Hands an approved order to Rechly for the invoice. May be repeated. The contract is docs/GTB.md in its repository.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array{state: string, invoice: string, reason: ?string}
	 * @throws Gtb_Error When Rechly refuses or does not answer.
	 */
	public function invoice( array $order ): array {
		$answer = $this->post( $this->accounting, '/api/gtb/orders', 'gtb-shop-order+jws', 'invoice', array( 'order' => $order ), 30 );
		if ( ! in_array( $answer['state'] ?? null, array( 'PENDING', 'DELIVERED', 'REJECTED' ), true ) || ! is_string( $answer['invoice'] ?? null )
			|| ! ( null === ( $answer['reason'] ?? null ) || is_string( $answer['reason'] ) ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		return $answer;
	}

	public static function is_uuid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::UUID, $value );
	}

	/**
	 * Sends one request to the checkout service.
	 *
	 * @param string               $operation Operation of the contract.
	 * @param array<string, mixed> $claims    Its fields.
	 * @return array<string, mixed>
	 * @throws Gtb_Error When GTB refuses or does not answer.
	 */
	private function call( string $operation, array $claims ): array {
		return $this->post( $this->origin, '/shop/v1/' . $operation, 'gtb-shop+jws', $operation, $claims, 8 );
	}

	/**
	 * Sends one signed request.
	 *
	 * @param string               $origin    Service it is meant for. No other one accepts it.
	 * @param string               $path      Path there.
	 * @param string               $type      Type of the JWS, so a request for one service is worthless at the other.
	 * @param string               $operation Operation of the contract.
	 * @param array<string, mixed> $claims    Its fields.
	 * @param int                  $timeout   Seconds.
	 * @return array<string, mixed>
	 * @throws Gtb_Error When the service refuses or does not answer.
	 */
	private function post( string $origin, string $path, string $type, string $operation, array $claims, int $timeout ): array {
		if ( ! $this->is_configured() ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		$now    = time();
		$answer = wp_remote_post(
			$origin . $path,
			array(
				'headers'     => array(
					'Content-Type' => 'application/jose',
					'Accept'       => 'application/json',
				),
				'body'        => $this->sign(
					$type,
					$claims + array(
						'iss' => $this->seal_id,
						'aud' => $origin,
						'op'  => $operation,
						'iat' => $now,
						'exp' => $now + 60,
						'jti' => bin2hex( random_bytes( 16 ) ),
					)
				),
				'timeout'     => $timeout,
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
	 * @param string               $type   Type of the request.
	 * @param array<string, mixed> $claims Claims.
	 * @throws Gtb_Error Without a usable key.
	 */
	private function sign( string $type, array $claims ): string {
		$pem = is_readable( $this->key_file ) ? file_get_contents( $this->key_file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$key = $pem ? openssl_pkey_get_private( $pem ) : false;
		if ( ! $key || 'prime256v1' !== ( openssl_pkey_get_details( $key )['ec']['curve_name'] ?? '' ) ) {
			error_log( 'gtb-checkout: seal key is missing or no P-256 key' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- For the operator.
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		$header = array(
			'alg' => 'ES256',
			'typ' => $type,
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
