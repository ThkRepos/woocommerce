<?php
/**
 * Stand-in for the checkout service of GTB and for Rechly, for test/run.sh only. It checks requests as the contract says.
 * /set/<state> plays the phone, /set-invoice/<state> the accounting, /log returns what the shop has sent.
 */
declare( strict_types=1 );

$dir   = '/state';
$read  = fn( string $name ) => json_decode( (string) @file_get_contents( "$dir/$name" ), true );
$write = fn( string $name, mixed $value ) => file_put_contents( "$dir/$name", json_encode( $value ) );
$send  = function ( int $status, array $body ): never {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	exit( json_encode( $body ) );
};
$bytes = fn( string $text ) => base64_decode( strtr( $text, '-_', '+/' ) );
$path  = $_SERVER['REQUEST_URI'];
if ( str_starts_with( $path, '/set/' ) ) {
	$write( 'state.json', substr( $path, 5 ) );
	exit;
}
if ( str_starts_with( $path, '/set-invoice/' ) ) {
	$write( 'invoice.json', substr( $path, 13 ) );
	exit;
}
if ( '/log' === $path ) {
	$send( 200, array( 'state' => $read( 'state.json' ), 'opened' => $read( 'open.json' ), 'refused' => $read( 'refused.json' ), 'invoiced' => $read( 'invoiced.json' ), 'token' => $read( 'token.json' ) ) );
}
if ( str_starts_with( $path, '/siegel/' ) ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	exit( '<h1>GTB-Siegel gültig</h1><p>Beta GmbH (nachgestellt)</p>' );
}
$parts     = explode( '.', file_get_contents( 'php://input' ) ) + array( 1 => '', 2 => '' );
$signature = $bytes( $parts[2] );
$integer   = function ( string $part ): string {
	$part = ltrim( $part, "\0" );
	$part = ord( $part[0] ) > 127 ? "\0$part" : $part;
	return "\x02" . chr( strlen( $part ) ) . $part;
};
$header = json_decode( $bytes( $parts[0] ), true );
$claims = json_decode( $bytes( $parts[1] ), true );
$invoice = '/api/gtb/orders' === $path;
$valid   = 64 === strlen( $signature );
if ( $valid ) {
	$der   = $integer( substr( $signature, 0, 32 ) ) . $integer( substr( $signature, 32 ) );
	$valid = 1 === openssl_verify( "$parts[0].$parts[1]", "\x30" . chr( strlen( $der ) ) . $der, file_get_contents( '/gtb/seal-public.pem' ), OPENSSL_ALGO_SHA256 )
		&& array( 'alg' => 'ES256', 'typ' => $invoice ? 'gtb-shop-order+jws' : 'gtb-shop+jws', 'kid' => getenv( 'SEAL_ID' ) ) === $header
		&& $claims['iss'] === $header['kid'] && getenv( 'ORIGIN' ) === $claims['aud'] && ( $invoice ? 'invoice' === $claims['op'] : "/shop/v1/{$claims['op']}" === $path )
		&& 60 === $claims['exp'] - $claims['iat'] && abs( time() - $claims['iat'] ) < 5 && ! is_file( "$dir/jti-{$claims['jti']}" );
}
if ( $valid && $invoice ) {
	$answer = $read( 'invoice.json' ) ?? 'DELIVERED';
	$write( 'invoiced.json', $claims['order'] );
	$write( 'token.json', implode( '.', $parts ) );
	is_numeric( $answer ) ? $send( (int) $answer, array( 'error' => 'x' ) ) : $send(
		200,
		array(
			'state'   => 'QUOTA_EXHAUSTED' === $answer ? 'PENDING' : ( 'PURCHASE_NOT_VALID' === $answer ? 'REJECTED' : $answer ),
			'invoice' => 'RE-2026-0001',
			'reason'  => in_array( $answer, array( 'PENDING', 'DELIVERED' ), true ) ? null : $answer,
		)
	);
}
$state = $read( 'state.json' );
if ( ! $valid || 'REVOKED' === $state ) {
	$write( 'refused.json', $valid ? 'REVOKED' : 'INVALID' );
	$send( 403, array() );
}
touch( "$dir/jti-{$claims['jti']}" );
if ( 'DOWN' === $state ) {
	$send( 503, array() );
}
if ( 'open' === $claims['op'] ) {
	if ( 'ORDER' === $claims['purpose'] ) {
		$order = $claims['order'];
		$sum   = 0;
		$lines = '';
		foreach ( $order['items'] as $item ) {
			$sum   += $item['quantity'] * $item['unitCents'];
			$lines .= "\n{$item['quantity']} × {$item['name']} je " . number_format( $item['unitCents'] / 100, 2, ',', '' ) . ' EUR';
			if ( mb_strlen( $item['name'] ) > 60 ) {
				$send( 400, array() );
			}
		}
		// The rest of the text on the phone takes about 240 of 420 characters.
		if ( $sum !== $order['totalCents'] || count( $order['items'] ) > 20 || mb_strlen( $lines ) > 180
			|| ! preg_match( '/^[A-Za-z0-9-]{1,32}$/', $order['number'] ) ) {
			$send( 400, array() );
		}
	}
	$request           = 'aaaaaaaa-aaaa-4aaa-8aaa-' . bin2hex( random_bytes( 6 ) );
	$claims['request'] = $request;
	$write( 'open.json', $claims );
	$write( 'state.json', 'OPEN' );
	$link = isset( $claims['back'] ) ? array( 'appLink' => 'gtb-lab://open?code=gtb-lab-checkout%3Av1%3A' . $request ) : array();
	$send( 200, array( 'request' => $request, 'qrPng' => base64_encode( file_get_contents( __DIR__ . '/qr.png' ) ) ) + $link );
}
$opened = $read( 'open.json' );
if ( $claims['request'] !== $opened['request'] ) {
	$send( 200, array( 'state' => 'EXPIRED' ) );
}
if ( 'return' === $claims['op'] ) {
	if ( 'RETURN' !== $state || str_repeat( 'r', 43 ) !== $claims['code'] ) {
		$send( 409, array() );
	}
	$write( 'state.json', 'APPROVED' );
	$send( 200, array( 'state' => 'APPROVED' ) );
}
if ( 'redeem' === $claims['op'] ) {
	if ( 'AGE' === $opened['purpose'] ) {
		$send( 200, array( 'adult' => 'MINOR' !== $state ) );
	}
	$send(
		200,
		array(
			'orderNumber' => $opened['order']['number'],
			'totalCents'  => $opened['order']['totalCents'] + ( 'WRONG_TOTAL' === $state ? 1 : 0 ),
			'currency'    => 'EUR',
			'name'        => 'Erika Maria Beispiel',
			'address'     => array( 'street' => 'Musterweg', 'houseNumber' => '7', 'postalCode' => '24103', 'city' => 'Kiel', 'state' => 'Schleswig-Holstein', 'country' => 'DE' ),
			'customer'    => 'bbbbbbbb-0000-4000-8000-000000000002',
		)
	);
}
if ( 'cancel' === $claims['op'] && in_array( $state, array( 'OPEN', 'SCANNED' ), true ) ) {
	$state = 'CANCELLED';
	$write( 'state.json', $state );
}
$send( 200, array( 'state' => in_array( $state, array( 'MINOR', 'WRONG_TOTAL' ), true ) ? 'APPROVED' : $state ) );
