<?php
/**
 * Hands approved orders to the accounting (Rechly), which writes the invoice and delivers it over GTB.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** The same order is sent until the answer is final. The accounting writes one invoice for it, however often it comes. */
final class Invoices {
	private const HAND_OVER = 'gtb_checkout_invoice';
	private const STATE     = '_gtb_invoice_state';
	private const NUMBER    = '_gtb_invoice_number';
	private const REASON    = '_gtb_invoice_reason';
	/** GTB takes an invoice for seven days after the approval. */
	private const GIVE_UP = WEEK_IN_SECONDS;

	private const REASONS = array(
		'QUOTA_EXHAUSTED'     => 'Das Rechnungskontingent bei GTB ist aufgebraucht.',
		'SENDER_NOT_VALID'    => 'Das GTB-Siegel der Rechnungsanwendung ist nicht gültig.',
		'PURCHASE_NOT_VALID'  => 'GTB nimmt für diesen Kauf keine Rechnung mehr an.',
		'ALREADY_INVOICED'    => 'Zu diesem Kauf gibt es bei GTB schon eine Rechnung.',
		'RECIPIENT_NOT_VALID' => 'Die Person ist bei GTB nicht mehr vorhanden.',
		'INVOICE_INCOMPLETE'  => 'In Rechly fehlen Angaben des Unternehmens.',
		'GTB_UNAVAILABLE'     => 'GTB ist gerade nicht erreichbar.',
		'UNREACHABLE'         => 'Rechly ist gerade nicht erreichbar.',
		'NOT_ALLOWED'         => 'Rechly kennt diesen Shop nicht oder lehnt seine Signatur ab.',
		'NOT_SUPPORTED'       => 'Für diese Bestellung ist keine automatische Rechnung möglich.',
		'TOO_LATE'            => 'Sieben Tage lang kam keine endgültige Antwort.',
	);

	public function __construct( private readonly Client $client ) {}

	public function register(): void {
		if ( ! $this->client->has_accounting() ) {
			return;
		}
		add_action( 'woocommerce_payment_complete', array( $this, 'start' ) );
		add_action( self::HAND_OVER, array( $this, 'hand_over' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show' ) );
		add_filter( 'woocommerce_order_actions', array( $this, 'offer' ), 10, 2 );
		add_action( 'woocommerce_order_action_gtb_invoice', array( $this, 'restart' ) );
	}

	/**
	 * Schedules the first attempt, so the customer does not wait for it.
	 *
	 * @param int $id Order ID.
	 */
	public function start( $id ): void {
		$order = wc_get_order( $id );
		if ( $order && self::belongs_here( $order ) && '' === (string) $order->get_meta( self::STATE ) ) {
			$this->restart( $order );
		}
	}

	/**
	 * Starts over, also when an employee asks for it.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function restart( $order ): void {
		$this->remember( $order, 'PENDING', '', '' );
		as_unschedule_all_actions( self::HAND_OVER, array( $order->get_id() ), 'gtb-checkout' );
		as_schedule_single_action( time(), self::HAND_OVER, array( $order->get_id() ), 'gtb-checkout' );
	}

	/**
	 * One attempt.
	 *
	 * @param int $id Order ID.
	 */
	public function hand_over( int $id ): void {
		$order = wc_get_order( $id );
		if ( ! $order || ! self::belongs_here( $order ) || 'PENDING' !== $order->get_meta( self::STATE ) ) {
			return;
		}
		$answer = $this->ask( $order );
		$age    = time() - (int) $order->get_date_paid()->getTimestamp();
		if ( 'PENDING' === $answer['state'] && $age >= self::GIVE_UP ) {
			$answer['state']  = 'REJECTED';
			$answer['reason'] = 'TOO_LATE';
		}
		$this->remember( $order, $answer['state'], $answer['invoice'], $answer['reason'] );
		if ( 'PENDING' === $answer['state'] ) {
			$pause = match ( true ) {
				$age < 10 * MINUTE_IN_SECONDS => MINUTE_IN_SECONDS,
				$age < 2 * HOUR_IN_SECONDS    => 10 * MINUTE_IN_SECONDS,
				default                       => HOUR_IN_SECONDS,
			};
			as_schedule_single_action( time() + $pause, self::HAND_OVER, array( $id ), 'gtb-checkout' );
		}
	}

	/**
	 * Shows staff where the invoice is.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function show( $order ): void {
		$state = (string) $order->get_meta( self::STATE );
		if ( '' === $state ) {
			return;
		}
		$number = (string) $order->get_meta( self::NUMBER );
		echo '<p><strong>Rechnung über Rechly und GTB:</strong><br>' . esc_html( ( '' === $number ? '' : $number . ': ' ) . self::describe( $state, (string) $order->get_meta( self::REASON ) ) ) . '</p>';
	}

	/**
	 * Lets staff repeat a hand-over that has ended without an invoice.
	 *
	 * @param array<string, string> $actions Actions of the order page.
	 * @param \WC_Order|null        $order   Order.
	 * @return array<string, string>
	 */
	public function offer( $actions, $order = null ) {
		if ( is_array( $actions ) && $order instanceof \WC_Order && self::belongs_here( $order ) && 'DELIVERED' !== $order->get_meta( self::STATE ) ) {
			$actions['gtb_invoice'] = 'Rechnung über Rechly und GTB zustellen';
		}
		return $actions;
	}

	/** Paid by an approval on the phone and not cancelled since. */
	private static function belongs_here( \WC_Order $order ): bool {
		return Client::is_uuid( $order->get_meta( Orders::REQUEST ) ) && $order->get_date_paid() && $order->has_status( array( 'processing', 'completed', 'on-hold' ) );
	}

	/**
	 * Sends the order and reads the answer.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{state: string, invoice: string, reason: string}
	 */
	private function ask( \WC_Order $order ): array {
		$answer = static fn( string $state, string $reason ): array => array(
			'state'   => $state,
			'invoice' => (string) $order->get_meta( self::NUMBER ),
			'reason'  => $reason,
		);
		// The accounting takes German addresses only, and so does the shop.
		if ( 'DE' !== $order->get_billing_country() ) {
			return $answer( 'REJECTED', 'NOT_SUPPORTED' );
		}
		try {
			$customer = (string) $order->get_meta( Orders::CUSTOMER );
			$result   = $this->client->invoice(
				array(
					'request'  => $order->get_meta( Orders::REQUEST ),
					'number'   => $order->get_order_number(),
					'date'     => $order->get_date_paid()->date( 'Y-m-d' ),
					'customer' => '' === $customer ? null : $customer,
					'buyer'    => array(
						'name'       => $order->get_formatted_billing_full_name(),
						'street'     => $order->get_billing_address_1(),
						'postalCode' => $order->get_billing_postcode(),
						'city'       => $order->get_billing_city(),
					),
				) + Cart_Lines::invoice( $order )
			);
		} catch ( Gtb_Error $e ) {
			if ( 'ORDER_NOT_SUPPORTED' === $e->getMessage() || in_array( $e->getCode(), array( 400, 409, 422 ), true ) ) {
				return $answer( 'REJECTED', 'NOT_SUPPORTED' );
			}
			return $answer( 'PENDING', 'SEAL_REJECTED' === $e->getMessage() ? 'NOT_ALLOWED' : 'UNREACHABLE' );
		}
		return array(
			'state'   => $result['state'],
			'invoice' => $result['invoice'],
			'reason'  => $result['reason'] ?? '',
		);
	}

	private function remember( \WC_Order $order, string $state, string $number, string $reason ): void {
		$new = array( $state, $number, $reason );
		$old = array_map( fn( string $key ): string => (string) $order->get_meta( $key ), array( self::STATE, self::NUMBER, self::REASON ) );
		if ( $new === $old ) {
			return;
		}
		$order->update_meta_data( self::STATE, $state );
		$order->update_meta_data( self::NUMBER, $number );
		$order->update_meta_data( self::REASON, $reason );
		$order->save();
		// A note for every end and for every new obstacle, not for each attempt.
		if ( 'PENDING' !== $state || '' !== $reason ) {
			$order->add_order_note( trim( 'Rechnung ' . $number ) . ': ' . self::describe( $state, $reason ) );
		}
	}

	private static function describe( string $state, string $reason ): string {
		$states = array(
			'PENDING'   => 'Wird zugestellt.',
			'DELIVERED' => 'Signiert in das GTB-Konto der Person zugestellt.',
			'REJECTED'  => 'Nicht zugestellt.',
		);
		return trim( ( $states[ $state ] ?? $state ) . ' ' . ( self::REASONS[ $reason ] ?? $reason ) );
	}
}
