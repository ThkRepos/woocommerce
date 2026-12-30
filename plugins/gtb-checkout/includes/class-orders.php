<?php
/**
 * Turns the cart into an order that one approval on the phone completes.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * The order exists as "pending" from the QR code on, so nothing is lost when the browser closes. A scheduled check then
 * finishes it. Browser and check may run at the same time, therefore every step holds a lock on the order.
 */
final class Orders {
	public const SESSION  = 'gtb_order';
	public const FINISHED = 'gtb_order_finished';
	private const FOLLOW  = 'gtb_checkout_follow';
	public const REQUEST  = '_gtb_request';
	public const CUSTOMER = '_gtb_customer';
	private const NUMBER  = '_gtb_number';
	/** GTB keeps an approved result for 24 hours. */
	private const GIVE_UP = DAY_IN_SECONDS;

	public function __construct( private readonly Client $client, private readonly Age $age ) {}

	public function register(): void {
		add_action( self::FOLLOW, array( $this, 'follow' ) );
		// The tax rate of shipping follows the goods. As a gross price it costs the same for every cart.
		add_filter( 'woocommerce_shipping_prices_include_tax', 'wc_prices_include_tax' );
		add_filter( 'woocommerce_order_number', array( $this, 'number' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show_customer' ) );
	}

	/**
	 * Opens an order for the current cart.
	 *
	 * @return array<string, mixed> Answer for the browser.
	 * @throws Gtb_Error When the order cannot be opened.
	 */
	public function open(): array {
		// An approval that already happened must not get lost.
		$previous = $this->advance_session( true );
		if ( 'DONE' === $previous['state'] ) {
			return $previous;
		}
		$cart = WC()->cart;
		wc_clear_notices();
		if ( $this->age->has_removed() ) {
			// The customer has not seen yet that the cart is smaller now.
			throw new Gtb_Error( 'AGE_REQUIRED' );
		}
		if ( $cart->is_empty() || true !== $cart->check_cart_item_validity() || true !== $cart->check_cart_item_stock() ) {
			wc_clear_notices();
			throw new Gtb_Error( 'CART_CHANGED' );
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( $this->age->is_locked( $item['data'] ) ) {
				throw new Gtb_Error( 'AGE_REQUIRED' );
			}
		}
		$order = $this->create( $cart );
		try {
			$opened = $this->client->open(
				array(
					'purpose' => 'ORDER',
					'order'   => Cart_Lines::describe( $order, $order->get_order_number() ),
				),
				wc_get_checkout_url()
			);
		} catch ( Gtb_Error $e ) {
			// Nobody has seen this order yet.
			wc_release_stock_for_order( $order );
			$order->delete( true );
			// The amounts are checked before, so 400 means that the order does not fit on the phone.
			throw 400 === $e->getCode() ? new Gtb_Error( 'ORDER_TOO_LARGE' ) : $e;
		}
		$order->update_meta_data( self::REQUEST, $opened['request'] );
		$order->save();
		as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::FOLLOW, array( $order->get_id() ), 'gtb-checkout' );
		WC()->session->set( self::SESSION, $order->get_id() );
		return array(
			'state'   => 'OPEN',
			'qrPng'   => $opened['qrPng'],
			'appLink' => $opened['appLink'],
		);
	}

	/**
	 * State of the order that this browser session has opened.
	 *
	 * @param bool $cancel Whether to end it.
	 * @return array<string, mixed> Answer for the browser. It never contains the request, the name or the address.
	 * @throws Gtb_Error When GTB does not answer or the result does not fit.
	 */
	public function advance_session( bool $cancel ): array {
		$id = absint( WC()->session->get( self::SESSION ) );
		if ( ! $id ) {
			return array( 'state' => 'NONE' );
		}
		try {
			$state = $this->advance( $id, $cancel );
		} catch ( Gtb_Error $e ) {
			if ( 'GTB_UNAVAILABLE' !== $e->getMessage() ) {
				WC()->session->set( self::SESSION, null );
			}
			throw $e;
		}
		if ( in_array( $state, array( 'OPEN', 'SCANNED' ), true ) ) {
			return array( 'state' => $state );
		}
		WC()->session->set( self::SESSION, null );
		if ( 'DONE' !== $state ) {
			return array( 'state' => $state );
		}
		WC()->session->set( self::FINISHED, $id );
		$this->age->end();
		WC()->cart->empty_cart();
		$order = wc_get_order( $id );
		return array(
			'state'  => 'DONE',
			'number' => $order->get_order_number(),
			'total'  => html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total() ) ), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * Scheduled check for orders whose browser is gone.
	 *
	 * @param int $id Order ID.
	 */
	public function follow( int $id ): void {
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return;
		}
		$age = time() - (int) $order->get_date_created()->getTimestamp();
		try {
			$state = $this->advance( $id, false );
		} catch ( Gtb_Error $e ) {
			$state = 'GTB_UNAVAILABLE' === $e->getMessage() ? 'OPEN' : 'FAILED';
		}
		if ( ! in_array( $state, array( 'OPEN', 'SCANNED' ), true ) ) {
			return;
		}
		if ( $age < self::GIVE_UP ) {
			// A request ends after four minutes at the latest. Later checks only wait for GTB to come back.
			$pause = $age < 10 * MINUTE_IN_SECONDS ? MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS;
			as_schedule_single_action( time() + $pause, self::FOLLOW, array( $id ), 'gtb-checkout' );
			return;
		}
		$order->update_status( 'failed', 'GTB hat 24 Stunden lang nicht geantwortet. Ob die Person freigegeben hat, ist nicht bekannt.' );
	}

	/**
	 * Order number as the phone has shown it.
	 *
	 * @param string    $number Default number.
	 * @param \WC_Order $order  Order.
	 */
	public function number( $number, $order ): string {
		$own = $order instanceof \WC_Order ? $order->get_meta( self::NUMBER ) : '';
		return is_string( $own ) && '' !== $own ? $own : (string) $number;
	}

	/**
	 * Shows staff the customer number that GTB assigns for this shop only.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function show_customer( $order ): void {
		$customer = (string) $order->get_meta( self::CUSTOMER );
		if ( '' !== $customer ) {
			echo '<p><strong>GTB-Kunden-UUID:</strong><br>' . esc_html( $customer ) . '</p>';
		}
	}

	/**
	 * Order from the cart, without name and address. Those come with the approval.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @throws Gtb_Error When the shop cannot take the order.
	 */
	private function create( \WC_Cart $cart ): \WC_Order {
		// Every attempt gets a number of its own, so WooCommerce must not reuse an older order.
		WC()->session->set( 'order_awaiting_payment', null );
		$cart->calculate_shipping();
		$cart->calculate_totals();
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods' );
		foreach ( $cart->needs_shipping() ? WC()->shipping()->get_packages() : array() as $key => $package ) {
			if ( ! isset( $chosen[ $key ], $package['rates'][ $chosen[ $key ] ] ) ) {
				throw new Gtb_Error( 'NO_SHIPPING' );
			}
		}
		$id    = WC()->checkout()->create_order( array( 'payment_method' => 'gtb' ) );
		$order = is_wp_error( $id ) ? null : wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			throw new Gtb_Error( 'SHOP_ERROR' );
		}
		$order->set_created_via( 'gtb-checkout' );
		$order->set_payment_method( 'gtb' );
		$order->set_payment_method_title( 'GTB-Checkout, Zahlung simuliert' );
		$order->update_meta_data( self::NUMBER, 'BS-' . $order->get_id() );
		$order->save();
		try {
			// Held longer than a request can stay open.
			wc_reserve_stock_for_order( $order );
		} catch ( \Automattic\WooCommerce\Checkout\Helpers\ReserveStockException $e ) {
			$order->delete( true );
			throw new Gtb_Error( 'CART_CHANGED' );
		}
		return $order;
	}

	/**
	 * Takes over the state from GTB. Safe to repeat and to run twice at the same time.
	 *
	 * @param int  $id     Order ID.
	 * @param bool $cancel Whether to end the request.
	 * @return string OPEN, SCANNED, DECLINED, EXPIRED, CANCELLED or DONE.
	 * @throws Gtb_Error When GTB does not answer or the result does not fit.
	 */
	private function advance( int $id, bool $cancel ): string {
		global $wpdb;
		// Lock names count for the whole database server.
		$lock = 'gtb_' . md5( DB_NAME . $wpdb->prefix . $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A named lock, no data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) ) {
			throw new Gtb_Error( 'GTB_UNAVAILABLE' );
		}
		try {
			return $this->advance_locked( $id, $cancel );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		// phpcs:enable
	}

	/**
	 * The step itself.
	 *
	 * @param int  $id     Order ID.
	 * @param bool $cancel Whether to end the request.
	 * @throws Gtb_Error When GTB does not answer or the result does not fit.
	 */
	private function advance_locked( int $id, bool $cancel ): string {
		// Another process may have finished it while this one waited.
		clean_post_cache( $id );
		wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		$order = wc_get_order( $id );
		if ( ! $order || ! Client::is_uuid( $order->get_meta( self::REQUEST ) ) ) {
			return 'CANCELLED';
		}
		if ( ! $order->has_status( 'pending' ) ) {
			return $order->get_date_paid() ? 'DONE' : 'CANCELLED';
		}
		$request = $order->get_meta( self::REQUEST );
		try {
			$state = $this->client->state( $request, $cancel );
			if ( in_array( $state, array( 'OPEN', 'SCANNED' ), true ) ) {
				return $state;
			}
			if ( 'APPROVED' === $state ) {
				$this->complete( $order, $request, $this->client->redeem( $request ) );
				return 'DONE';
			}
		} catch ( Gtb_Error $e ) {
			if ( 'SEAL_REJECTED' === $e->getMessage() ) {
				$order->update_status( 'failed', 'GTB hat den Shop abgewiesen. Siegel prüfen.' );
			}
			throw $e;
		}
		$notes = array(
			'DECLINED' => 'Am Handy abgelehnt.',
			'EXPIRED'  => 'Zeit für die Freigabe abgelaufen.',
		);
		$order->update_status( 'cancelled', $notes[ $state ] ?? 'Vorgang abgebrochen.' );
		return $state;
	}

	/**
	 * Completes an approved order.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param string               $request Request ID.
	 * @param array<string, mixed> $result  Result from GTB.
	 * @throws Gtb_Error When the result belongs to another order.
	 */
	private function complete( \WC_Order $order, string $request, array $result ): void {
		$address = $result['address'] ?? null;
		if ( ( $result['orderNumber'] ?? null ) !== $order->get_order_number() || 'EUR' !== ( $result['currency'] ?? null )
			|| ( $result['totalCents'] ?? null ) !== (int) round( (float) $order->get_total() * 100 )
			|| ! is_array( $address ) || ! is_string( $result['name'] ?? null )
			|| ( isset( $result['customer'] ) && ! Client::is_uuid( $result['customer'] ) ) ) {
			$order->update_status( 'failed', 'Das Ergebnis von GTB passt nicht zu dieser Bestellung.' );
			throw new Gtb_Error( 'RESULT_MISMATCH' );
		}
		$field = static fn( string $name ): string => sanitize_text_field( is_string( $address[ $name ] ?? null ) ? $address[ $name ] : '' );
		// GTB knows one name only. WooCommerce wants two parts and always shows them together.
		$words   = explode( ' ', sanitize_text_field( $result['name'] ) );
		$last    = (string) array_pop( $words );
		$contact = array(
			'first_name' => implode( ' ', $words ),
			'last_name'  => $last,
			'address_1'  => trim( $field( 'street' ) . ' ' . $field( 'houseNumber' ) ),
			'postcode'   => $field( 'postalCode' ),
			'city'       => $field( 'city' ),
			'country'    => $field( 'country' ),
			'state'      => $this->state_code( $field( 'country' ), $field( 'state' ) ),
		);
		$order->set_address( $contact, 'billing' );
		$order->set_address( $contact, 'shipping' );
		if ( isset( $result['customer'] ) ) {
			$order->update_meta_data( self::CUSTOMER, $result['customer'] );
		}
		$order->save();
		if ( ! $order->payment_complete( $request ) ) {
			throw new Gtb_Error( 'SHOP_ERROR' );
		}
		$order->add_order_note( 'Bestellung am Handy freigegeben. Die Zahlung ist simuliert.' );
		if ( ! array_key_exists( $contact['country'], WC()->countries->get_shipping_countries() ) ) {
			$order->update_status( 'on-hold', 'Die freigegebene Lieferadresse liegt außerhalb des Liefergebiets.' );
		}
	}

	/** GTB sends the name of the state, WooCommerce stores its code. */
	private function state_code( string $country, string $state ): string {
		$states = WC()->countries->get_states( $country );
		$states = is_array( $states ) ? $states : array();
		if ( isset( $states[ $country . '-' . $state ] ) ) {
			return $country . '-' . $state;
		}
		return (string) ( array_search( $state, $states, true ) ?: $state ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- No match keeps the name.
	}
}
