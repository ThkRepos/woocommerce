<?php
/**
 * Failure that the browser may learn about.
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

namespace GTB\Checkout;

defined( 'ABSPATH' ) || exit;

/** The message is one of the codes that assets/checkout.js translates, the code is the HTTP status of GTB. */
final class Gtb_Error extends \RuntimeException {}
