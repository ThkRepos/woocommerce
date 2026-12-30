<?php
/**
 * What the customer sees, and the requests of the browser.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** The page with the shortcode [gtb_checkout] is the checkout page of WooCommerce. It has no form for name and address. */
final class Pages {
	private const NONCE = 'gtb-checkout';

	public function __construct(
		private readonly Client $client,
		private readonly Orders $orders,
		private readonly Age $age,
		private readonly string $assets,
	) {}

	public function register(): void {
		add_shortcode( 'gtb_checkout', array( $this, 'checkout' ) );
		add_action( 'wc_ajax_gtb_checkout', array( $this, 'answer' ) );
		// Every page may show what this customer may buy. No cache may give it to somebody else.
		add_action( 'template_redirect', 'wc_nocache_headers', 1 );
		add_action( 'template_redirect', array( $this, 'finish_in_background' ), 5 );
		add_action( 'woocommerce_simple_add_to_cart', array( $this, 'age_button' ), 40 );
		add_action( 'woocommerce_variable_add_to_cart', array( $this, 'age_button' ), 40 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'seal' ) );
	}

	public function enqueue(): void {
		wp_enqueue_style( 'gtb-checkout', $this->assets . 'checkout.css', array(), '0.3.2' );
		wp_enqueue_script( 'gtb-checkout', $this->assets . 'checkout.js', array(), '0.3.2', array( 'strategy' => 'defer' ) );
	}

	public function checkout(): string {
		$cart = WC()->cart;
		// Also called by the block editor, which has no cart.
		if ( ! $cart || $cart->is_empty() ) {
			return '';
		}
		$cart->calculate_totals();
		$rows = '';
		foreach ( $cart->get_cart() as $item ) {
			$rows .= self::row( $item['quantity'] . ' × ' . $item['data']->get_name(), $cart->get_product_subtotal( $item['data'], $item['quantity'] ) );
		}
		foreach ( $cart->get_coupons() as $code => $coupon ) {
			$rows .= self::row( 'Gutschein ' . $code, '−' . wc_price( $cart->get_coupon_discount_amount( $code, false ) ) );
		}
		if ( $cart->needs_shipping() ) {
			$rows .= self::row( 'Versand', $cart->get_cart_shipping_total() );
		}
		ob_start();
		?>
		<div class="gtb-panel" data-gtb-purpose="ORDER" <?php $this->connection(); ?>>
			<div data-gtb-view="start">
				<table class="gtb-summary"><tbody>
					<?php echo wp_kses_post( $rows ); ?>
					<tr class="gtb-total"><th scope="row">Gesamtbetrag</th><td><?php echo wp_kses_post( wc_price( (float) $cart->get_total( 'edit' ) ) ); ?></td></tr>
				</tbody></table>
				<p>Name und Lieferadresse kommen aus deiner GTB-App. Du siehst am Handy alles, bevor du bestellst.</p>
				<p><button type="button" class="wp-element-button button alt" data-gtb-start>Mit GTB bestellen</button></p>
			</div>
			<?php $this->scan( 'Mit GTB bestellen' ); ?>
			<div data-gtb-view="done" hidden>
				<h2 tabindex="-1">Danke für deine Bestellung</h2>
				<p>Bestellung <strong data-gtb-number></strong> über <strong data-gtb-total></strong> ist bestätigt. Die Zahlung ist simuliert.</p>
				<?php if ( $this->client->has_accounting() ) : ?>
					<p>Deine Rechnung kommt signiert in dein GTB-Konto.</p>
				<?php endif; ?>
				<p><a class="wp-element-button button" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">Weiter einkaufen</a></p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/** Replaces the missing cart button on products from 18 on. */
	public function age_button(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! $this->age->is_locked( $product ) ) {
			return;
		}
		?>
		<div class="gtb-panel" data-gtb-purpose="AGE" <?php $this->connection(); ?>>
			<div data-gtb-view="start">
				<p>Dieser Artikel ist ab 18. Der Shop erfährt nur, ob du über 18 bist. Die Freigabe gilt bis zu deiner nächsten Bestellung, höchstens eine Stunde.</p>
				<p><button type="button" class="wp-element-button button alt" data-gtb-start>Alter mit GTB freigeben</button></p>
			</div>
			<?php $this->scan( 'Einmal Alter freigeben' ); ?>
		</div>
		<?php
	}

	/** The seal opens the check page of GTB itself. GTB allows this only at the address the seal belongs to. */
	public function seal(): void {
		if ( $this->client->is_configured() ) {
			echo '<button type="button" class="gtb-seal" data-gtb-seal="' . esc_url( $this->client->seal_url() ) . '">GTB-Siegel prüfen</button>';
		}
	}

	/** Tells a customer who comes back later that the order went through. */
	public function finish_in_background(): void {
		$id    = WC()->session ? absint( WC()->session->get( Orders::SESSION ) ) : 0;
		$order = $id ? wc_get_order( $id ) : null;
		if ( ! $order || ! $order->get_date_paid() ) {
			$this->finish_second_tab();
			return;
		}
		WC()->session->set( Orders::SESSION, null );
		$this->age->end();
		WC()->cart->empty_cart();
		wc_add_notice( 'Bestellung ' . $order->get_order_number() . ' ist bestätigt.' );
	}

	/** On the phone with the GTB app two tabs belong to one order. The later one would only see an empty cart. */
	private function finish_second_tab(): void {
		$id    = WC()->session && is_checkout() && WC()->cart->is_empty() ? absint( WC()->session->get( Orders::FINISHED ) ) : 0;
		$order = $id ? wc_get_order( $id ) : null;
		if ( $order && $order->get_date_paid() && time() - $order->get_date_paid()->getTimestamp() < 10 * MINUTE_IN_SECONDS ) {
			wc_add_notice( 'Bestellung ' . $order->get_order_number() . ' ist bestätigt.' );
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}
	}

	/** One request of the browser. */
	public function answer(): void {
		nocache_headers();
		$post      = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$operation = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
		$order     = 'ORDER' === ( $_POST['purpose'] ?? '' );
		if ( ! $post || ! check_ajax_referer( self::NONCE, false, false ) || ! in_array( $operation, array( 'open', 'status', 'cancel', 'return' ), true ) ) {
			wp_send_json( array( 'error' => 'PAGE_EXPIRED' ), 403 );
		}
		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', $order );
		try {
			if ( 'open' === $operation ) {
				wp_send_json( $order ? $this->orders->open() : $this->age->open( (string) wp_get_referer() ) );
			}
			$cancel = 'cancel' === $operation;
			// An order needs no code. It goes to the person who has approved it.
			$code = 'return' === $operation ? sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) : '';
			wp_send_json( $order ? $this->orders->advance_session( $cancel ) : $this->age->advance( $cancel, $code ) );
		} catch ( Gtb_Error $e ) {
			wp_send_json( array( 'error' => $e->getMessage() ), 409 );
		}
	}

	private function connection(): void {
		printf(
			'data-gtb-url="%s" data-gtb-nonce="%s" data-gtb-pending="%s"',
			esc_url( \WC_AJAX::get_endpoint( 'gtb_checkout' ) ),
			esc_attr( wp_create_nonce( self::NONCE ) ),
			WC()->session && WC()->session->get( Orders::SESSION ) ? '1' : ''
		);
	}

	private function scan( string $title ): void {
		?>
		<p class="gtb-message" role="status" data-gtb-message></p>
		<div data-gtb-view="scan" hidden>
			<h2 tabindex="-1"><?php echo esc_html( $title ); ?></h2>
			<div data-gtb-app hidden>
				<p><a class="wp-element-button button alt" data-gtb-link>GTB-App auf diesem Handy öffnen</a></p>
				<p>Oder mit einem anderen Handy scannen:</p>
			</div>
			<div class="gtb-code" data-gtb-code></div>
			<p role="status" data-gtb-hint></p>
			<p><button type="button" class="wp-element-button button" data-gtb-cancel>Zurück</button></p>
		</div>
		<?php
	}

	private static function row( string $name, string $price ): string {
		return '<tr><th scope="row">' . esc_html( $name ) . '</th><td>' . $price . '</td></tr>';
	}
}
