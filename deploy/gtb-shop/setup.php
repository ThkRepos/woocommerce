<?php
/**
 * Settings and invented goods of the demo shop. Called by setup.sh through wp-cli.
 *
 * @package GTB\Shop
 */

defined( 'WP_CLI' ) || exit;

$options = array(
	'timezone_string'                                   => 'Europe/Berlin',
	'blogdescription'                                   => 'Testshop mit erfundenen Waren',
	'blog_public'                                       => '0',
	'default_comment_status'                            => 'closed',
	'default_pingback_flag'                             => '0',
	'show_on_front'                                     => 'page',
	'woocommerce_store_address'                         => 'Testplatz 33',
	'woocommerce_store_postcode'                        => '00003',
	'woocommerce_store_city'                            => 'Musterstadt',
	'woocommerce_default_country'                       => 'DE:DE-SH',
	'woocommerce_allowed_countries'                     => 'specific',
	'woocommerce_specific_allowed_countries'            => array( 'DE' ),
	'woocommerce_ship_to_countries'                     => '',
	// The address is known only after the approval, so tax and shipping always follow the shop.
	'woocommerce_default_customer_address'              => 'base',
	'woocommerce_tax_based_on'                          => 'base',
	'woocommerce_enable_shipping_calc'                  => 'no',
	'woocommerce_currency'                              => 'EUR',
	'woocommerce_currency_pos'                          => 'right_space',
	'woocommerce_price_thousand_sep'                    => '.',
	'woocommerce_price_decimal_sep'                     => ',',
	'woocommerce_price_num_decimals'                    => '2',
	'woocommerce_calc_taxes'                            => 'yes',
	'woocommerce_prices_include_tax'                    => 'yes',
	'woocommerce_tax_display_shop'                      => 'incl',
	'woocommerce_tax_display_cart'                      => 'incl',
	'woocommerce_price_display_suffix'                  => 'inkl. MwSt.',
	'woocommerce_enable_guest_checkout'                 => 'yes',
	'woocommerce_enable_signup_and_login_from_checkout' => 'no',
	'woocommerce_enable_myaccount_registration'         => 'no',
	'woocommerce_enable_reviews'                        => 'no',
	'woocommerce_manage_stock'                          => 'yes',
	'woocommerce_coming_soon'                           => 'no',
	'woocommerce_allow_tracking'                        => 'no',
	'woocommerce_show_marketplace_suggestions'          => 'no',
	'woocommerce_onboarding_profile'                    => array( 'skipped' => true ),
);
foreach ( $options as $name => $value ) {
	update_option( $name, $value );
}

WC_Install::create_pages();
foreach ( array(
	'shop'     => 'Shop',
	'cart'     => 'Warenkorb',
	'checkout' => 'Bestellen',
) as $page_key => $page_title ) {
	$fields = array(
		'ID'         => wc_get_page_id( $page_key ),
		'post_title' => $page_title,
		'post_name'  => sanitize_title( $page_title ),
		'menu_order' => array_search( $page_key, array( 'shop', 'cart', 'checkout' ), true ),
	);
	if ( 'checkout' === $page_key ) {
		$fields['post_content'] = '<!-- wp:shortcode -->[gtb_checkout]<!-- /wp:shortcode -->';
	}
	wp_update_post( $fields );
}
update_option( 'page_on_front', wc_get_page_id( 'shop' ) );
// Nobody needs an account here.
wp_update_post(
	array(
		'ID'          => wc_get_page_id( 'myaccount' ),
		'post_status' => 'draft',
	)
);

// The footer of the theme links to pages that do not exist.
$theme = get_stylesheet();
if ( ! get_block_template( "$theme//footer", 'wp_template_part' )?->wp_id ) {
	$footer = wp_insert_post(
		array(
			'post_type'    => 'wp_template_part',
			'post_status'  => 'publish',
			'post_name'    => 'footer',
			'post_title'   => 'Footer',
			'post_content' => '<!-- wp:group {"style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}},"layout":{"type":"constrained"}} --><div class="wp-block-group" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)"><!-- wp:paragraph {"align":"wide","fontSize":"small"} --><p class="alignwide has-small-font-size">Beta GmbH, Testplatz 33, 00003 Musterstadt. Testshop mit erfundenen Waren, es wird nichts geliefert und nichts bezahlt.</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
		)
	);
	wp_set_post_terms( $footer, $theme, 'wp_theme' );
	wp_set_post_terms( $footer, 'footer', 'wp_template_part_area' );
}

if ( ! WC_Tax::find_rates( array( 'country' => 'DE' ) ) ) {
	foreach ( array(
		''             => 19,
		'reduced-rate' => 7,
	) as $class => $percent ) {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'DE',
				'tax_rate_state'    => '',
				'tax_rate'          => (string) $percent,
				'tax_rate_name'     => 'MwSt.',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => $class,
			)
		);
	}
}

if ( ! WC_Shipping_Zones::get_zones() ) {
	$zone = new WC_Shipping_Zone();
	$zone->set_zone_name( 'Deutschland' );
	$zone->add_location( 'DE', 'country' );
	$zone->save();
	$instance = $zone->add_shipping_method( 'flat_rate' );
	// Gross, see Orders::register() of the plugin.
	update_option(
		"woocommerce_flat_rate_{$instance}_settings",
		array(
			'title'      => 'Versandpauschale',
			'tax_status' => 'taxable',
			'cost'       => '4.90',
		)
	);
	WC_Cache_Helper::get_transient_version( 'shipping', true );
}

require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

// Name, picture, category, gross price, reduced tax rate, from 18 on, description.
$goods = array(
	array( 'Olivenöl', 'olivenoel', 'Feinkost', '14.90', true, false, 'Mildes Öl aus erfundenen Hainen, 500 ml.' ),
	array( 'Blütenhonig', 'honig', 'Feinkost', '7.50', true, false, 'Cremig gerührt, 500 g.' ),
	array( 'Meersalz', 'meersalz', 'Feinkost', '5.40', true, false, 'Grobe Flocken, 250 g.' ),
	array( 'Aprikosenkonfitüre', 'konfituere', 'Feinkost', '4.80', true, false, 'Mit viel Frucht, 340 g.' ),
	array( 'Röstkaffee', 'kaffee', 'Getränke', '9.80', true, false, 'Ganze Bohnen, 500 g.' ),
	array( 'Kräutertee', 'tee', 'Getränke', '6.20', true, false, 'Minze, Melisse und Verbene, 100 g.' ),
	array( 'Apfelsaft', 'apfelsaft', 'Getränke', '3.60', false, false, 'Naturtrüb, 1 Liter.' ),
	array( 'Gin', 'gin', 'Getränke', '33.80', false, true, 'Mit Wacholder und Zitrone, 0,5 Liter.' ),
	array( 'Kümmelbrand', 'kuemmelbrand', 'Getränke', '26.90', false, true, 'Im Holzfass gereift, 0,5 Liter.' ),
	array( 'Handseife', 'seife', 'Haushalt', '8.90', false, false, 'Flüssig, mit Rosmarin, 300 ml.' ),
	array( 'Vorratsglas', 'vorratsglas', 'Haushalt', '12.50', false, false, 'Mit Schraubdeckel, 1 Liter.' ),
	array( 'Einkaufstasche', 'tasche', 'Haushalt', '11.00', false, false, 'Feste Baumwolle, zwei Henkel.' ),
);
foreach ( $goods as $position => list( $name, $picture, $category, $price, $reduced, $adult, $description ) ) {
	$sku = 'BETA-' . ( 101 + $position );
	if ( wc_get_product_id_by_sku( $sku ) ) {
		continue;
	}
	$found    = term_exists( $category, 'product_cat' );
	$found    = $found ? $found : wp_insert_term( $category, 'product_cat' );
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_slug( $picture );
	$product->set_sku( $sku );
	$product->set_regular_price( $price );
	$product->set_tax_class( $reduced ? 'reduced-rate' : '' );
	$product->set_short_description( $description );
	$product->set_category_ids( array( (int) $found['term_id'] ) );
	$product->set_menu_order( $position );
	$product->update_meta_data( '_gtb_adult', $adult ? 'yes' : 'no' );
	$product->save();
	$file = wp_tempnam( $picture );
	copy( __DIR__ . "/products/$picture.png", $file );
	$image = media_handle_sideload(
		array(
			'name'     => "$picture.png",
			'tmp_name' => $file,
		),
		$product->get_id(),
		$name
	);
	if ( is_wp_error( $image ) ) {
		WP_CLI::warning( $image->get_error_message() );
		continue;
	}
	$product->set_image_id( $image );
	$product->save();
}

// Example content of WordPress.
foreach ( array(
	'hello-world' => 'post',
	'sample-page' => 'page',
) as $slug => $kind ) {
	$example = get_page_by_path( $slug, OBJECT, $kind );
	if ( $example ) {
		wp_delete_post( $example->ID, true );
	}
}
WP_CLI::success( 'Shop eingerichtet.' );
