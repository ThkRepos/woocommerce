<?php
/**
 * Products from 18 on.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** GTB says only whether the person is over 18. The answer stays in the session, until the next order and for an hour at most. */
final class Age {
	private const META    = '_gtb_adult';
	/** Session value: the time at which the release ends. */
	private const ADULT   = 'gtb_adult';
	private const REQUEST = 'gtb_age_request';

	private bool $removed = false;

	public function __construct( private readonly Client $client ) {}

	public function register(): void {
		// Not purchasable covers product pages, lists, blocks and the Store API alike.
		add_filter( 'woocommerce_is_purchasable', array( $this, 'purchasable' ), 10, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'purchasable' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_removed_message', array( $this, 'explain_removal' ), 10, 2 );
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'show_option' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_option' ) );
	}

	public function is_adult_product( \WC_Product $product ): bool {
		$id = $product->get_parent_id();
		return 'yes' === ( $id ? get_post_meta( $id, self::META, true ) : $product->get_meta( self::META ) );
	}

	public function is_locked( \WC_Product $product ): bool {
		return $this->is_adult_product( $product ) && ! $this->is_released();
	}

	/** Whether this request has taken goods from 18 on out of the cart, because the release has ended. */
	public function has_removed(): bool {
		return $this->removed;
	}

	/** Every order needs a release of its own. */
	public function end(): void {
		WC()->session->set( self::ADULT, null );
	}

	/**
	 * WooCommerce takes locked goods out of the cart. Its own message would send the customer to the support.
	 *
	 * @param string      $message Default message.
	 * @param \WC_Product $product Product.
	 */
	public function explain_removal( $message, $product ): string {
		if ( ! $product instanceof \WC_Product || ! $this->is_locked( $product ) ) {
			return (string) $message;
		}
		$this->removed = true;
		return esc_html( $product->get_name() ) . ' ist ab 18 und nicht mehr im Warenkorb, weil deine Altersfreigabe beendet ist. Bitte gib dein Alter auf der Seite des Artikels noch einmal frei.';
	}

	/**
	 * Limits customers only. Without a session nobody is shopping.
	 *
	 * @param bool        $purchasable Whether the product can be bought.
	 * @param \WC_Product $product     Product.
	 */
	public function purchasable( $purchasable, $product ): bool {
		return $purchasable && ! ( WC()->session && $product instanceof \WC_Product && $this->is_locked( $product ) );
	}

	/**
	 * Opens the question for the age.
	 *
	 * @param string $page Product page of the customer.
	 * @return array<string, mixed> Answer for the browser.
	 * @throws Gtb_Error When GTB does not open it.
	 */
	public function open( string $page ): array {
		$opened = $this->client->open( array( 'purpose' => 'AGE' ), $page );
		// Without a cart WooCommerce would not keep the session, and the answer would be lost.
		WC()->session->set_customer_session_cookie( true );
		WC()->session->set( self::REQUEST, $opened['request'] );
		return array(
			'state'   => 'OPEN',
			'qrPng'   => $opened['qrPng'],
			'appLink' => $opened['appLink'],
		);
	}

	/**
	 * State of the question.
	 *
	 * @param bool   $cancel Whether to end it.
	 * @param string $code   One-time code of the app after an approval on the same phone, else empty.
	 * @return array<string, mixed> Answer for the browser.
	 * @throws Gtb_Error When GTB does not answer.
	 */
	public function advance( bool $cancel, string $code = '' ): array {
		$request = WC()->session->get( self::REQUEST );
		if ( ! Client::is_uuid( $request ) ) {
			return array( 'state' => 'NONE' );
		}
		if ( '' !== $code ) {
			$this->client->take_return( $request, $code );
		}
		$state = $this->client->state( $request, $cancel );
		if ( in_array( $state, array( 'OPEN', 'SCANNED', 'RETURN' ), true ) ) {
			return array( 'state' => $state );
		}
		$answer = array( 'state' => $state );
		if ( 'APPROVED' === $state ) {
			$adult = $this->client->redeem( $request )['adult'] ?? null;
			if ( ! is_bool( $adult ) ) {
				throw new Gtb_Error( 'GTB_UNAVAILABLE' );
			}
			WC()->session->set( self::ADULT, $adult ? time() + HOUR_IN_SECONDS : null );
			$answer = array(
				'state' => 'DONE',
				'adult' => $adult,
			);
		}
		WC()->session->set( self::REQUEST, null );
		return $answer;
	}

	private function is_released(): bool {
		$until = WC()->session ? WC()->session->get( self::ADULT ) : null;
		return is_int( $until ) && time() < $until;
	}

	public function show_option(): void {
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META,
				'label'       => 'Ab 18',
				'description' => 'Erst nach einer Altersfreigabe mit der GTB-App kaufbar.',
			)
		);
	}

	/**
	 * Saves the option. WooCommerce has checked nonce and rights before.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function save_option( $product ): void {
		$product->update_meta_data( self::META, isset( $_POST[ self::META ] ) ? 'yes' : 'no' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
	}
}
