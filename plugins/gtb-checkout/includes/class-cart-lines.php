<?php
/**
 * Order lines as GTB and the phone see them.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** GTB takes whole numbers only: a quantity and a gross price in cents, whose products add up to the total. */
final class Cart_Lines {
	private const MAX_LINES = 20;
	private const MAX_NAME  = 60;

	/**
	 * Content of the order for GTB.
	 *
	 * @param \WC_Order $order  Order with its final amounts.
	 * @param string    $number Order number as shown on the phone.
	 * @return array{number: string, items: list<array{name: string, quantity: int, unitCents: int}>, totalCents: int, currency: string}
	 * @throws Gtb_Error When GTB could not take this order.
	 */
	public static function describe( \WC_Order $order, string $number ): array {
		$items = array_column( self::lines( $order ), 'line' );
		$total = self::cents( (float) $order->get_total() );
		$sum   = array_sum( array_map( static fn( array $item ): int => $item['quantity'] * $item['unitCents'], $items ) );
		if ( 'EUR' !== $order->get_currency() || $total < 1 || $sum !== $total ) {
			throw new Gtb_Error( 'ORDER_NOT_SUPPORTED' );
		}
		if ( count( $items ) > self::MAX_LINES ) {
			throw new Gtb_Error( 'ORDER_TOO_LARGE' );
		}
		return array(
			'number'     => $number,
			'items'      => $items,
			'totalCents' => $total,
			'currency'   => 'EUR',
		);
	}

	/**
	 * The same lines with their tax rate, as the invoice needs them.
	 *
	 * @param \WC_Order $order Approved order.
	 * @return array{items: list<array{description: string, quantity: int, unitPrice: int, taxRate: float}>, total: int}
	 * @throws Gtb_Error For a line with more than one tax.
	 */
	public static function invoice( \WC_Order $order ): array {
		$rates = array();
		foreach ( $order->get_taxes() as $tax ) {
			$rates[ $tax->get_rate_id() ] = (float) $tax->get_rate_percent();
		}
		$items = array();
		foreach ( self::lines( $order ) as $entry ) {
			// WooCommerce lists every rate of the order on every line, an empty one where it does not apply.
			$own = array_filter( $entry['item']->get_taxes()['total'] ?? array(), 'is_numeric' );
			if ( count( $own ) > 1 ) {
				throw new Gtb_Error( 'ORDER_NOT_SUPPORTED' );
			}
			$items[] = array(
				'description' => $entry['line']['name'],
				'quantity'    => $entry['line']['quantity'],
				'unitPrice'   => $entry['line']['unitCents'],
				'taxRate'     => $own ? $rates[ array_key_first( $own ) ] ?? 0.0 : 0.0,
			);
		}
		return array(
			'items' => $items,
			'total' => self::cents( (float) $order->get_total() ),
		);
	}

	/**
	 * Lines with an amount, next to the item they come from.
	 *
	 * @param \WC_Order $order Order.
	 * @return list<array{item: \WC_Order_Item, line: array{name: string, quantity: int, unitCents: int}}>
	 * @throws Gtb_Error For a quantity or amount that GTB does not know.
	 */
	private static function lines( \WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$cents = self::cents( (float) $item->get_total() + (float) $item->get_total_tax() );
			// Free shipping is no line of its own. A free product is.
			if ( 0 === $cents && ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$lines[] = array(
				'item' => $item,
				'line' => self::line( $item->get_name(), $item instanceof \WC_Order_Item_Product ? $item->get_quantity() : 1, $cents ),
			);
		}
		return $lines;
	}

	/**
	 * One line. An amount that does not divide evenly, for example after a coupon, becomes one piece with the quantity in its name.
	 *
	 * @param string    $name     Name from the shop.
	 * @param int|float $quantity Quantity from the shop.
	 * @param int       $cents    Gross amount of the whole line.
	 * @return array{name: string, quantity: int, unitCents: int}
	 * @throws Gtb_Error For a quantity or amount that GTB does not know.
	 */
	private static function line( string $name, int|float $quantity, int $cents ): array {
		if ( $cents < 0 || $quantity < 1 || $quantity > 999 || (float) (int) $quantity !== (float) $quantity ) {
			throw new Gtb_Error( 'ORDER_NOT_SUPPORTED' );
		}
		$quantity = (int) $quantity;
		if ( 0 !== $cents % $quantity ) {
			$name     = $quantity . ' × ' . $name;
			$quantity = 1;
		}
		return array(
			'name'      => self::name( $name ),
			'quantity'  => $quantity,
			'unitCents' => intdiv( $cents, $quantity ),
		);
	}

	/** GTB refuses control and direction characters, because they could disguise a text on the phone. */
	private static function name( string $name ): string {
		$name = html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = trim( (string) preg_replace( array( '/\s+/u', '/[\p{C}\p{Zl}\p{Zp}]/u' ), array( ' ', '' ), $name ) );
		if ( '' === $name ) {
			throw new Gtb_Error( 'ORDER_NOT_SUPPORTED' );
		}
		return mb_strlen( $name ) > self::MAX_NAME ? mb_substr( $name, 0, self::MAX_NAME - 1 ) . '…' : $name;
	}

	private static function cents( float $amount ): int {
		return (int) round( $amount * 100 );
	}
}
