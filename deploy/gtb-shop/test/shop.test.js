// Buys in a real browser while mock-gtb.php plays GTB and the phone. Started by run.sh.
const { chromium, devices } = require( 'playwright' );
const { execFileSync, spawn } = require( 'child_process' );
const assert = require( 'assert/strict' );

const SHOP = 'http://localhost:3020';
const MOCK = 'http://localhost:8125';
const set = ( state ) => fetch( `${ MOCK }/set/${ state }` );
const log = async () => ( await fetch( `${ MOCK }/log` ) ).json();
/** Runs PHP inside the shop, without a browser session, and returns its JSON. */
const php = ( code ) =>
	JSON.parse(
		execFileSync(
			'docker',
			[ 'exec', '-u', '33', 'gtb-shop-test-shop-1', 'php', '-r', `require '/var/www/html/wp-load.php'; echo json_encode( ( function () { ${ code } } )() );` ],
			{ encoding: 'utf8' }
		)
	);
const orders = () =>
	php( `return array_map( fn( $o ) => array(
		'id' => $o->get_id(), 'number' => $o->get_order_number(), 'status' => $o->get_status(), 'total' => $o->get_total(), 'tax' => $o->get_total_tax(),
		'shipping' => round( (float) $o->get_shipping_total() + (float) $o->get_shipping_tax(), 2 ),
		'billing' => $o->get_address( 'billing' ), 'ships_to' => $o->get_address( 'shipping' ), 'customer' => $o->get_meta( '_gtb_customer' ), 'user' => $o->get_customer_id(),
		'scheduled' => as_has_scheduled_action( 'gtb_checkout_follow', array( $o->get_id() ) ),
		'paid_notes' => count( array_filter( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), fn( $n ) => str_contains( $n->content, 'freigegeben. Die Zahlung' ) ) ),
	), wc_get_orders( array( 'limit' => -1, 'orderby' => 'ID', 'order' => 'DESC' ) ) );` );
const setInvoice = ( state ) => fetch( `${ MOCK }/set-invoice/${ state }` );
/** Runs the next hand-over to Rechly and returns what the shop knows afterwards. */
const invoice = ( id ) =>
	php( `do_action( 'gtb_checkout_invoice', ${ id } ); $o = wc_get_order( ${ id } ); ob_start(); do_action( 'woocommerce_admin_order_data_after_billing_address', $o ); return array(
		'state' => $o->get_meta( '_gtb_invoice_state' ), 'number' => $o->get_meta( '_gtb_invoice_number' ), 'shown' => wp_strip_all_tags( ob_get_clean() ),
		'scheduled' => as_has_scheduled_action( 'gtb_checkout_invoice', array( ${ id } ) ), 'offered' => isset( apply_filters( 'woocommerce_order_actions', array(), $o )['gtb_invoice'] ),
		'notes' => count( array_filter( wc_get_order_notes( array( 'order_id' => ${ id } ) ), fn( $n ) => str_starts_with( $n->content, 'Rechnung' ) ) ) );` );
const follow = ( id ) => php( `do_action( 'gtb_checkout_follow', ${ id } ); return true;` );

const tests = [];
const test = ( name, run ) => tests.push( [ name, run ] );

test( 'an approval makes one paid order with address, tax and shipping', async ( { page, add, answers, shot } ) => {
	await add( 'olivenoel', 2 );
	await add( 'seife' );
	await page.goto( `${ SHOP }/bestellen/` );
	await shot( 'checkout' );
	await page.click( '[data-gtb-start]' );
	await page.waitForSelector( '.gtb-code img' );
	await shot( 'code' );
	const { opened } = await log();
	assert.deepEqual( opened.order.items, [
		{ name: 'Olivenöl', quantity: 2, unitCents: 1490 },
		{ name: 'Handseife', quantity: 1, unitCents: 890 },
		{ name: 'Versandpauschale', quantity: 1, unitCents: 490 },
	] );
	assert.equal( opened.order.totalCents, 4360 );
	const [ before ] = orders();
	assert.equal( before.status, 'pending' );
	assert.equal( before.scheduled, true );
	assert.equal( before.billing.last_name, '' );
	await set( 'SCANNED' );
	await page.getByText( 'Prüfe die Anfrage am Handy' ).waitFor();
	await set( 'APPROVED' );
	await page.getByText( 'Danke für deine Bestellung' ).waitFor();
	await shot( 'done' );
	assert.equal( await page.textContent( '[data-gtb-number]' ), opened.order.number );
	assert.match( await page.textContent( '[data-gtb-total]' ), /43,60/ );
	const [ order ] = orders();
	assert.equal( order.id, before.id );
	assert.equal( order.status, 'processing' );
	assert.equal( Number( order.total ), 43.6 );
	assert.equal( order.shipping, 4.9 );
	assert.equal( order.paid_notes, 1 );
	assert.equal( order.user, 0 );
	assert.equal( order.customer, 'bbbbbbbb-0000-4000-8000-000000000002' );
	for ( const address of [ order.billing, order.ships_to ] ) {
		assert.deepEqual(
			[ address.first_name, address.last_name, address.address_1, address.postcode, address.city, address.state, address.country ],
			[ 'Erika Maria', 'Beispiel', 'Musterweg 7', '24103', 'Kiel', 'DE-SH', 'DE' ]
		);
	}
	for ( const secret of [ opened.request, 'Erika', 'Musterweg', order.customer ] ) {
		// The link for the app carries the same as the QR code.
		assert.ok( ! answers.some( ( text ) => text.replace( /"appLink":"[^"]*"/, '' ).includes( secret ) ), `the browser got ${ secret }` );
	}
	await page.goto( `${ SHOP }/warenkorb/` );
	assert.equal( ( await page.context().request.get( `${ SHOP }/wp-json/wc/store/v1/cart` ).then( ( r ) => r.json() ) ).items_count, 0 );
} );

test( 'an approved order goes to Rechly until the invoice is delivered', async ( { page, add, ask } ) => {
	await add( 'olivenoel', 2 );
	await add( 'seife' );
	await ask( 'open' );
	const { opened } = await log();
	await setInvoice( '503' );
	await set( 'APPROVED' );
	await ask( 'status' );
	const [ { id } ] = orders();
	const paid = php( `return wc_get_order( ${ id } )->get_date_paid()->date( 'Y-m-d' );` );
	const refusedBefore = ( await log() ).refused;

	let result = invoice( id );
	assert.deepEqual( [ result.state, result.number, result.scheduled, result.notes ], [ 'PENDING', '', true, 1 ] );
	assert.match( result.shown, /Rechly ist gerade nicht erreichbar/ );
	assert.deepEqual( ( await log() ).invoiced, {
		request: opened.request, number: opened.order.number, date: paid, customer: 'bbbbbbbb-0000-4000-8000-000000000002',
		buyer: { name: 'Erika Maria Beispiel', street: 'Musterweg 7', postalCode: '24103', city: 'Kiel' },
		items: [
			{ description: 'Olivenöl', quantity: 2, unitPrice: 1490, taxRate: 7 },
			{ description: 'Handseife', quantity: 1, unitPrice: 890, taxRate: 19 },
			{ description: 'Versandpauschale', quantity: 1, unitPrice: 490, taxRate: ( await log() ).invoiced.items[ 2 ].taxRate },
		],
		total: 4360,
	} );
	assert.equal( invoice( id ).notes, 1, 'the same obstacle is noted once' );

	await setInvoice( 'QUOTA_EXHAUSTED' );
	result = invoice( id );
	assert.deepEqual( [ result.state, result.number, result.scheduled ], [ 'PENDING', 'RE-2026-0001', true ] );
	await setInvoice( 'DELIVERED' );
	result = invoice( id );
	assert.deepEqual( [ result.state, result.offered ], [ 'DELIVERED', false ] );
	assert.match( result.shown, /RE-2026-0001: Signiert in das GTB-Konto der Person zugestellt/ );
	assert.equal( ( await log() ).refused, refusedBefore );
	if ( process.env.TOKEN_FILE ) {
		require( 'fs' ).writeFileSync( process.env.TOKEN_FILE, ( await log() ).token );
	}
	await setInvoice( '422' );
	assert.equal( invoice( id ).state, 'DELIVERED', 'a finished hand-over is not repeated' );
} );

test( 'a refused invoice ends, staff can start it again', async ( { add, ask } ) => {
	await add( 'honig' );
	await ask( 'open' );
	const [ { id } ] = orders();
	await setInvoice( 'PURCHASE_NOT_VALID' );
	assert.deepEqual( [ invoice( id ).state, invoice( id ).offered ], [ '', false ], 'nothing before the approval' );
	await set( 'APPROVED' );
	await ask( 'status' );
	php( `as_unschedule_all_actions( 'gtb_checkout_invoice' ); return 1;` );
	let result = invoice( id );
	assert.deepEqual( [ result.state, result.scheduled, result.offered ], [ 'REJECTED', false, true ] );
	assert.match( result.shown, /Nicht zugestellt. GTB nimmt für diesen Kauf keine Rechnung mehr an/ );
	await setInvoice( '403' );
	php( `do_action( 'woocommerce_order_action_gtb_invoice', wc_get_order( ${ id } ) ); return 1;` );
	result = invoice( id );
	assert.deepEqual( [ result.state, result.scheduled ], [ 'PENDING', true ] );
	assert.match( result.shown, /Rechly kennt diesen Shop nicht/ );
	php( `$o = wc_get_order( ${ id } ); $o->set_date_paid( time() - 8 * DAY_IN_SECONDS ); $o->save(); as_unschedule_all_actions( 'gtb_checkout_invoice' ); return 1;` );
	result = invoice( id );
	assert.deepEqual( [ result.state, result.scheduled ], [ 'REJECTED', false ] );
	assert.match( result.shown, /Sieben Tage lang/ );
} );

test( 'browser and scheduled check at the same time finish the order once', async ( { page, add, ask } ) => {
	await add( 'honig' );
	await ask( 'open' );
	const [ { id } ] = orders();
	const sales = () => php( `return wc_get_product( wc_get_product_id_by_sku( 'BETA-102' ) )->get_total_sales();` );
	const sold = sales();
	await set( 'APPROVED' );
	const checks = [ 1, 2, 3 ].map(
		() =>
			new Promise( ( done ) =>
				spawn( 'docker', [ 'exec', '-u', '33', 'gtb-shop-test-shop-1', 'php', '-r', `require '/var/www/html/wp-load.php'; do_action( 'gtb_checkout_follow', ${ id } );` ] ).on( 'exit', done )
			)
	);
	const results = await Promise.all( [ ask( 'status' ), ask( 'status' ), ask( 'status' ), ...checks ] );
	assert.ok( results.slice( 0, 3 ).some( ( r ) => r.state === 'DONE' ) );
	assert.deepEqual( results.slice( 3 ), [ 0, 0, 0 ] );
	const [ order ] = orders();
	assert.deepEqual( [ order.id, order.status, order.paid_notes ], [ id, 'processing', 1 ] );
	assert.equal( sales(), sold + 1 );
} );

test( 'declined, expired and cancelled requests keep the cart', async ( { page, add } ) => {
	await add( 'tasche' );
	await page.goto( `${ SHOP }/bestellen/` );
	for ( const [ state, text ] of [ [ 'DECLINED', 'Am Handy abgelehnt' ], [ 'EXPIRED', 'Zeit ist abgelaufen' ], [ null, 'Vorgang abgebrochen' ] ] ) {
		await page.click( '[data-gtb-start]' );
		await page.waitForSelector( '.gtb-code img' );
		await ( state ? set( state ) : page.click( '[data-gtb-cancel]' ) );
		await page.getByText( text ).waitFor();
		assert.equal( orders()[ 0 ].status, 'cancelled' );
	}
	await page.reload();
	await page.getByText( 'Einkaufstasche' ).first().waitFor();
} );

test( 'a reload picks the open request up again', async ( { page, add } ) => {
	await add( 'tee' );
	await page.goto( `${ SHOP }/bestellen/` );
	await page.click( '[data-gtb-start]' );
	await page.waitForSelector( '.gtb-code img' );
	await page.reload();
	await page.getByText( 'Scanne den Code' ).waitFor();
	await set( 'APPROVED' );
	await page.getByText( 'Danke für deine Bestellung' ).waitFor();
	assert.equal( orders()[ 0 ].status, 'processing' );
} );

test( 'a closed browser does not lose the order', async ( { page, add } ) => {
	await add( 'vorratsglas' );
	await page.goto( `${ SHOP }/bestellen/` );
	await page.click( '[data-gtb-start]' );
	await page.waitForSelector( '.gtb-code img' );
	await page.goto( 'about:blank' );
	const [ { id } ] = orders();
	await set( 'DOWN' );
	follow( id );
	assert.equal( orders()[ 0 ].status, 'pending' );
	assert.equal( orders()[ 0 ].scheduled, true );
	await set( 'APPROVED' );
	follow( id );
	assert.equal( orders()[ 0 ].status, 'processing' );
	await page.goto( SHOP );
	await page.getByText( /Bestellung BS-\d+ ist bestätigt/ ).first().waitFor();
	const cart = await page.context().request.get( `${ SHOP }/wp-json/wc/store/v1/cart` ).then( ( r ) => r.json() );
	assert.equal( cart.items_count, 0 );
} );

test( 'failures of GTB and of the seal are reported and keep the cart', async ( { page, add, ask } ) => {
	await add( 'kaffee' );
	const count = orders().length;
	// The stand-in opens in every state except these two.
	await set( 'DOWN' );
	assert.equal( ( await ask( 'open' ) ).error, 'GTB_UNAVAILABLE' );
	await set( 'REVOKED' );
	assert.equal( ( await ask( 'open' ) ).error, 'SEAL_REJECTED' );
	assert.equal( orders().length, count );
	await set( 'OPEN' );
	assert.equal( ( await ask( 'open' ) ).state, 'OPEN' );
	await set( 'WRONG_TOTAL' );
	assert.equal( ( await ask( 'status' ) ).error, 'RESULT_MISMATCH' );
	assert.equal( orders()[ 0 ].status, 'failed' );
	assert.equal( orders()[ 0 ].billing.last_name, '' );
	await page.goto( `${ SHOP }/bestellen/` );
	await page.getByText( 'Röstkaffee' ).first().waitFor();
} );

test( 'too many lines for the phone', async ( { add, ask } ) => {
	for ( const slug of [ 'olivenoel', 'honig', 'meersalz', 'konfituere', 'kaffee', 'tee', 'apfelsaft', 'seife' ] ) {
		await add( slug );
	}
	const count = orders().length;
	assert.equal( ( await ask( 'open' ) ).error, 'ORDER_TOO_LARGE' );
	assert.equal( orders().length, count );
} );

test( 'a coupon that does not divide evenly', async ( { page, add, ask } ) => {
	php( `$c = new WC_Coupon( 'zehn' ); $c->set_code( 'zehn' ); $c->set_discount_type( 'percent' ); $c->set_amount( 10 ); $c->save(); return 1;` );
	await add( 'konfituere', 3 );
	const nonce = await page.context().request.get( `${ SHOP }/wp-json/wc/store/v1/cart` ).then( ( r ) => r.headers().nonce );
	await page.context().request.post( `${ SHOP }/wp-json/wc/store/v1/cart/apply-coupon`, { headers: { nonce }, data: { code: 'zehn' } } );
	assert.equal( ( await ask( 'open' ) ).state, 'OPEN' );
	const { order } = ( await log() ).opened;
	assert.equal( order.totalCents, 1296 + 490 );
	assert.equal( order.items.reduce( ( sum, i ) => sum + i.quantity * i.unitCents, 0 ), order.totalCents );
	await ask( 'cancel' );
} );

test( 'goods from 18 on need the age', async ( { page, add, shot } ) => {
	const buy = async () => {
		const nonce = await page.context().request.get( `${ SHOP }/wp-json/wc/store/v1/cart` ).then( ( r ) => r.headers().nonce );
		const id = php( `return wc_get_product_id_by_sku( 'BETA-108' );` );
		return ( await page.context().request.post( `${ SHOP }/wp-json/wc/store/v1/cart/add-item`, { headers: { nonce }, data: { id, quantity: 1 } } ) ).status();
	};
	await add( 'apfelsaft' );
	await page.goto( `${ SHOP }/product/gin/` );
	assert.equal( await page.locator( '.single_add_to_cart_button' ).count(), 0 );
	assert.equal( await buy(), 400 );
	for ( const [ state, text ] of [ [ 'DECLINED', 'Am Handy abgelehnt' ], [ 'MINOR', null ] ] ) {
		await page.click( '[data-gtb-start]' );
		await page.waitForSelector( '.gtb-code img' );
		await set( state );
		await ( text ? page.getByText( text ).waitFor() : page.waitForFunction( () => document.querySelector( '[data-gtb-message]' ).textContent !== '' ) );
		assert.equal( await buy(), 400 );
	}
	await shot( 'minor' );
	await page.click( '[data-gtb-start]' );
	await page.waitForSelector( '.gtb-code img' );
	await set( 'APPROVED' );
	await page.waitForSelector( '.single_add_to_cart_button' );
	assert.equal( await buy(), 201 );
} );

test( 'a release of the age ends with the order and after an hour', async ( { page, ask } ) => {
	const gin = `${ SHOP }/product/gin/`;
	const release = async () => {
		await set( 'OPEN' );
		await page.goto( gin );
		await page.click( '[data-gtb-start]' );
		await page.waitForSelector( '.gtb-code img' );
		await set( 'APPROVED' );
		await page.waitForSelector( '.single_add_to_cart_button' );
	};
	const buy = () => Promise.all( [ page.waitForNavigation(), page.click( '.single_add_to_cart_button' ) ] );
	const locked = async () => {
		await page.goto( gin );
		assert.equal( await page.locator( '.single_add_to_cart_button' ).count(), 0 );
		assert.equal( await page.locator( '[data-gtb-start]' ).count(), 1 );
	};
	/** Moves the end of the release in the newest session. */
	const session = async ( value ) => {
		const cookie = ( await page.context().cookies() ).find( ( { name } ) => name.startsWith( 'wp_woocommerce_session_' ) );
		const key = decodeURIComponent( cookie.value ).split( '|' )[ 0 ];
		return php( `$h = new WC_Session_Handler(); $s = $h->get_session( '${ key }' ); $left = maybe_unserialize( $s['gtb_adult'] ) - time();
			if ( ${ value !== undefined } ) { global $wpdb; $s['gtb_adult'] = serialize( ${ value ?? 0 } ); $wpdb->update( $wpdb->prefix . 'woocommerce_sessions', array( 'session_value' => serialize( $s ) ), array( 'session_key' => '${ key }' ) ); }
			return $left;` );
	};

	const response = await page.goto( gin );
	assert.match( response.headers()[ 'cache-control' ], /no-cache.*private/ );
	await release();
	const left = await session();
	assert.ok( left > 3500 && left <= 3600, String( left ) );

	// Finished in the browser.
	await buy();
	assert.equal( ( await ask( 'open' ) ).state, 'OPEN' );
	await set( 'APPROVED' );
	assert.equal( ( await ask( 'status' ) ).state, 'DONE' );
	await locked();

	// Finished by the scheduled check.
	await release();
	await buy();
	assert.equal( ( await ask( 'open' ) ).state, 'OPEN' );
	await page.goto( 'about:blank' );
	await set( 'APPROVED' );
	follow( orders()[ 0 ].id );
	await page.goto( SHOP );
	await locked();

	// The hour is over while the checkout page is open. A value of an older version counts as over, too.
	for ( const value of [ 'time() - 1', 'true' ] ) {
		await release();
		await buy();
		const count = orders().length;
		await page.goto( `${ SHOP }/bestellen/` );
		await session( value );
		await page.click( '[data-gtb-start]' );
		await page.getByText( 'Deine Altersfreigabe ist beendet' ).waitFor();
		assert.equal( await page.locator( '[data-gtb-start]' ).isVisible(), false );
		assert.equal( orders().length, count );
		await locked();
	}

	// The same on another page.
	await release();
	await buy();
	await session( 'time() - 1' );
	await page.goto( `${ SHOP }/warenkorb/` );
	await page.getByText( 'Gin ist ab 18 und nicht mehr im Warenkorb' ).first().waitFor();
} );

test( 'the age on the phone that holds the app needs the code in the same browser', async ( { browser, shot } ) => {
	const gin = `${ SHOP }/product/gin/`;
	const code = 'r'.repeat( 43 );
	const phone = await browser.newContext( { ...devices[ 'Pixel 7' ] } );
	const other = await browser.newContext( { ...devices[ 'Pixel 7' ] } );
	try {
		const first = await phone.newPage();
		await first.goto( gin );
		await first.click( '[data-gtb-start]' );
		await first.locator( '[data-gtb-link]' ).waitFor();
		const { opened } = await log();
		assert.equal( opened.back, '/product/gin/' );
		assert.equal( await first.getAttribute( '[data-gtb-link]', 'href' ), `gtb-lab://open?code=gtb-lab-checkout%3Av1%3A${ opened.request }` );
		await first.locator( '[data-gtb-link]' ).scrollIntoViewIfNeeded();
		await shot( 'same-phone', first );
		await first.click( '[data-gtb-link]' );
		await set( 'RETURN' );
		await first.getByText( 'Weiter geht es in dem Tab' ).waitFor();
		assert.equal( await first.locator( '.single_add_to_cart_button' ).count(), 0 );

		// Somebody else has started it and sent the link on.
		const stranger = await other.newPage();
		await stranger.goto( `${ gin }#gtb-return=${ code }` );
		await stranger.getByText( 'in einem anderen Browser begonnen' ).waitFor();
		assert.equal( ( await log() ).state, 'RETURN' );

		const second = await phone.newPage();
		await second.goto( `${ gin }#gtb-return=${ 'x'.repeat( 43 ) }` );
		await second.getByText( 'Bitte starte hier noch einmal' ).waitFor();
		assert.equal( ( await log() ).state, 'RETURN' );
		await second.goto( 'about:blank' );
		await second.goto( `${ gin }#gtb-return=${ code }` );
		await second.waitForSelector( '.single_add_to_cart_button' );
		assert.equal( new URL( second.url() ).hash, '' );
		await first.waitForSelector( '.single_add_to_cart_button' );
	} finally {
		await phone.close();
		await other.close();
	}
} );

test( 'an order on the phone that holds the app is confirmed in both tabs', async ( { browser } ) => {
	const phone = await browser.newContext( { ...devices[ 'Pixel 7' ] } );
	try {
		const first = await phone.newPage();
		await first.goto( `${ SHOP }/product/tee/` );
		await Promise.all( [ first.waitForNavigation(), first.click( '.single_add_to_cart_button' ) ] );
		await first.goto( `${ SHOP }/bestellen/` );
		await first.click( '[data-gtb-start]' );
		await first.click( '[data-gtb-link]' );
		assert.equal( ( await log() ).opened.back, '/bestellen/' );
		await set( 'APPROVED' );
		await first.getByText( 'Danke für deine Bestellung' ).waitFor();
		const second = await phone.newPage();
		await second.goto( `${ SHOP }/bestellen/#gtb-back` );
		await second.getByText( /Bestellung BS-\d+ ist bestätigt/ ).first().waitFor();
		assert.equal( orders()[ 0 ].paid_notes, 1 );

		// The other way round: the new tab is faster.
		await first.goto( `${ SHOP }/product/tee/` );
		await Promise.all( [ first.waitForNavigation(), first.click( '.single_add_to_cart_button' ) ] );
		await first.goto( `${ SHOP }/bestellen/` );
		await first.click( '[data-gtb-start]' );
		await first.click( '[data-gtb-link]' );
		await phone.route( /gtb_checkout/, ( route ) => ( route.request().frame().page() === first ? route.abort() : route.continue() ) );
		await set( 'APPROVED' );
		await second.goto( 'about:blank' );
		await second.goto( `${ SHOP }/bestellen/#gtb-back` );
		await second.getByText( 'Danke für deine Bestellung' ).waitFor();
		await phone.unroute( /gtb_checkout/ );
		await first.getByText( /Bestellung BS-\d+ ist bestätigt/ ).first().waitFor();
	} finally {
		await phone.close();
	}
} );

test( 'a foreign page cannot order', async ( { page, add } ) => {
	await add( 'tee' );
	const response = await page.context().request.post( `${ SHOP }/?wc-ajax=gtb_checkout`, { form: { op: 'open', purpose: 'ORDER', _ajax_nonce: 'wrong' } } );
	assert.equal( response.status(), 403 );
} );

test( 'only the address of the staff reaches the administration', async () => {
	const status = async ( path, address ) =>
		( await fetch( SHOP + path, { redirect: 'manual', headers: { 'X-Forwarded-For': address } } ) ).status;
	for ( const path of [ '/wp-login.php', '//wp-login.php', '/wp-login.php/x', '/xmlrpc.php', '/wp-admin/', '/wp-admin/index.php', '/wp-admin/admin-post.php' ] ) {
		assert.equal( await status( path, '198.51.100.9' ), 403, path );
		// A visitor may send any address, the proxy appends the real one.
		assert.equal( await status( path, '192.0.2.7, 198.51.100.9' ), 403, path );
	}
	assert.equal( await status( '/wp-login.php', '192.0.2.7' ), 200 );
	assert.equal( await status( '/wp-admin/', '192.0.2.7' ), 302 );
	assert.equal( await status( '/wp-admin/admin-ajax.php', '198.51.100.9' ), 400 );
	assert.equal( await status( '/', '198.51.100.9' ), 200 );
} );

test( 'the seal opens the check page of GTB', async ( { page, shot } ) => {
	await page.goto( SHOP );
	await shot( 'home' );
	const link = page.locator( '[data-gtb-seal]' );
	assert.equal( await link.getAttribute( 'data-gtb-seal' ), 'http://mock-gtb:8125/siegel/GS-7K4M2-Q9XTB-3HR8W-N5C1E' );
	await link.click();
	await page.frameLocator( 'dialog iframe' ).getByText( 'GTB-Siegel gültig' ).waitFor();
	await page.click( 'dialog button' );
	await page.waitForSelector( 'dialog', { state: 'detached' } );
} );

( async () => {
	const browser = await chromium.launch( { args: [ '--host-resolver-rules=MAP mock-gtb 127.0.0.1', '--proxy-bypass-list=mock-gtb;localhost' ] } );
	let failed = 0;
	for ( const [ name, run ] of tests ) {
		await set( 'OPEN' );
		await setInvoice( 'DELIVERED' );
		const context = await browser.newContext( { viewport: { width: 1100, height: 850 }, deviceScaleFactor: 2 } );
		context.setDefaultTimeout( 10000 );
		// The shop needs nothing from outside.
		await context.route( /^https:/, ( route ) => route.abort() );
		const page = await context.newPage();
		const answers = [];
		page.on( 'response', async ( response ) => response.url().includes( 'gtb_checkout' ) && answers.push( await response.text().catch( () => '' ) ) );
		const add = async ( slug, quantity = 1 ) => {
			await page.goto( `${ SHOP }/product/${ slug }/` );
			await page.fill( 'form.cart [name=quantity]', String( quantity ) );
			await Promise.all( [ page.waitForNavigation(), page.click( '.single_add_to_cart_button' ) ] );
		};
		const ask = async ( op ) => {
			if ( ! page.url().includes( '/bestellen' ) ) {
				await page.goto( `${ SHOP }/bestellen/` );
			}
			return page.evaluate( async ( operation ) => {
				const { gtbUrl, gtbNonce } = document.querySelector( '.gtb-panel' ).dataset;
				return ( await fetch( gtbUrl, { method: 'POST', body: new URLSearchParams( { op: operation, purpose: 'ORDER', _ajax_nonce: gtbNonce } ) } ) ).json();
			}, op );
		};
		const shot = async ( file, phone ) => {
			if ( process.env.SHOTS && phone ) {
				await phone.screenshot( { path: `${ process.env.SHOTS }/${ file }.png` } );
			} else if ( process.env.SHOTS ) {
				await page.screenshot( { path: `${ process.env.SHOTS }/${ file }.png` } );
				await page.setViewportSize( { width: 390, height: 800 } );
				await page.screenshot( { path: `${ process.env.SHOTS }/${ file }-mobile.png` } );
				await page.setViewportSize( { width: 1100, height: 850 } );
			}
		};
		try {
			await run( { browser, page, add, ask, answers, shot } );
			console.log( `ok    ${ name }` );
		} catch ( error ) {
			failed++;
			console.log( `FAIL  ${ name }\n${ error.stack }` );
			await page.screenshot( { path: `${ process.env.SHOTS || '/tmp' }/fail-${ failed }.png` } ).catch( () => {} );
		}
		await context.close();
	}
	await browser.close();
	process.exit( failed ? 1 : 0 );
} )();
