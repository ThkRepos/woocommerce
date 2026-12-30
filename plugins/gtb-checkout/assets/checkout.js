( () => {
	'use strict';

	const HINTS = {
		OPEN: 'Scanne den Code mit der GTB-App.',
		SCANNED: 'Prüfe die Anfrage am Handy und gib sie frei.',
		RETURN: 'Freigegeben. Weiter geht es in dem Tab, den die App geöffnet hat.',
	};
	const ENDS = {
		DECLINED: 'Am Handy abgelehnt. Es wurde nichts übernommen.',
		EXPIRED: 'Die Zeit ist abgelaufen. Es wurde nichts übernommen.',
	};
	const ERRORS = {
		SEAL_REJECTED:
			'GTB hat diesen Shop abgewiesen. Es wurde nichts weitergegeben.',
		GTB_UNAVAILABLE:
			'GTB ist gerade nicht erreichbar. Bitte versuche es noch einmal.',
		AGE_REQUIRED:
			'Deine Altersfreigabe ist beendet, der Artikel ab 18 ist nicht mehr im Warenkorb. Bitte gib dein Alter auf seiner Seite noch einmal frei.',
		CART_CHANGED:
			'Ein Artikel ist nicht mehr verfügbar. Bitte prüfe deinen Warenkorb.',
		ORDER_TOO_LARGE:
			'So viele Artikel passen nicht auf die Handyanzeige. Bitte teile die Bestellung auf.',
		ORDER_NOT_SUPPORTED:
			'Diese Bestellung lässt sich nicht mit GTB abschließen.',
		NO_SHIPPING: 'Für diesen Warenkorb gibt es keine Versandart.',
		RESULT_MISMATCH:
			'Die Freigabe passt nicht zur Bestellung. Es wurde nichts bestellt.',
		PAGE_EXPIRED: 'Die Seite ist veraltet. Bitte lade sie neu.',
	};
	const POLL_PAUSE = 1000;
	const MAX_MISSES = 5;

	// The code must not stay in the history.
	const returned = /^#gtb-(?:back|return=([A-Za-z0-9_-]{43}))$/.exec(
		window.location.hash
	);
	if ( returned ) {
		window.history.replaceState(
			window.history.state,
			'',
			window.location.pathname + window.location.search
		);
	}

	const connect = ( panel ) => {
		const part = ( name ) => panel.querySelector( `[data-gtb-${ name }]` );
		const isOrder = panel.dataset.gtbPurpose === 'ORDER';
		// The current request. A new object replaces it, so late answers of an old one are recognized.
		let job = null;
		// Whether the customer has opened the app on this phone, which then opens a second tab.
		let linked = false;

		const show = ( view ) => {
			for ( const element of panel.querySelectorAll(
				'[data-gtb-view]'
			) ) {
				element.hidden = element.dataset.gtbView !== view;
			}
			panel
				.querySelector( `[data-gtb-view="${ view }"] h2` )
				?.focus( { preventScroll: true } );
		};
		const stop = ( message ) => {
			job = null;
			show( 'start' );
			part( 'message' ).textContent = message;
		};
		const call = async ( op, code ) => {
			const response = await fetch( panel.dataset.gtbUrl, {
				method: 'POST',
				body: new URLSearchParams( {
					op,
					purpose: panel.dataset.gtbPurpose,
					_ajax_nonce: panel.dataset.gtbNonce,
					...( code && { code } ),
				} ),
			} );
			const answer = await response.json();
			if ( answer.error ) {
				const error = new Error( answer.error );
				error.final = answer.error !== 'GTB_UNAVAILABLE';
				throw error;
			}
			return answer;
		};
		const text = ( error ) =>
			ERRORS[ error.message ] ||
			'Der Vorgang ist fehlgeschlagen. Bitte versuche es noch einmal.';

		const finish = ( answer ) => {
			if ( answer.state !== 'DONE' ) {
				stop( ENDS[ answer.state ] || 'Vorgang abgebrochen.' );
			} else if ( isOrder ) {
				job = null;
				part( 'number' ).textContent = answer.number;
				part( 'total' ).textContent = answer.total;
				show( 'done' );
				document.body.dispatchEvent(
					new CustomEvent( 'wc-blocks_added_to_cart', {
						bubbles: true,
						detail: { preserveCartData: false },
					} )
				);
			} else if ( answer.adult ) {
				window.location.reload();
			} else {
				stop( 'Du bist nicht über 18. Der Artikel bleibt gesperrt.' );
			}
		};
		const follow = async ( current ) => {
			let misses = 0;
			while ( job === current ) {
				try {
					const answer = await call( 'status' );
					misses = 0;
					// A completion counts even if somebody cancels at the same time.
					if ( answer.state === 'DONE' ) {
						finish( answer );
						return;
					}
					if ( job !== current ) {
						return;
					}
					if ( linked && answer.state === 'NONE' ) {
						// The other tab has finished it.
						window.location.reload();
						return;
					}
					if ( ! HINTS[ answer.state ] ) {
						finish( answer );
						return;
					}
					part( 'hint' ).textContent = HINTS[ answer.state ];
					if ( answer.state !== 'OPEN' ) {
						part( 'app' ).hidden = true;
					}
				} catch ( error ) {
					if ( job !== current ) {
						return;
					}
					if ( error.final || ++misses >= MAX_MISSES ) {
						stop( text( error ) );
						return;
					}
				}
				await new Promise( ( done ) =>
					setTimeout( done, POLL_PAUSE )
				);
			}
		};
		const start = async () => {
			const current = {};
			job = current;
			part( 'message' ).textContent = '';
			part( 'code' ).replaceChildren();
			part( 'app' ).hidden = true;
			linked = false;
			part( 'hint' ).textContent = 'Die Anfrage wird geöffnet.';
			show( 'scan' );
			try {
				const answer = await call( 'open' );
				if ( job !== current ) {
					return;
				}
				if ( answer.state === 'DONE' ) {
					finish( answer );
					return;
				}
				const image = new Image();
				image.src = 'data:image/png;base64,' + answer.qrPng;
				image.alt = 'QR-Code für die GTB-App';
				part( 'code' ).replaceChildren( image );
				// Only Android has the app.
				if ( answer.appLink && /Android/i.test( navigator.userAgent ) ) {
					part( 'link' ).href = answer.appLink;
					part( 'app' ).hidden = false;
				}
				part( 'hint' ).textContent = HINTS.OPEN;
				follow( current );
			} catch ( error ) {
				if ( job === current ) {
					stop( text( error ) );
					// The list on this page still names the article.
					part( 'start' ).hidden = error.message === 'AGE_REQUIRED';
				}
			}
		};
		const cancel = async () => {
			job = null;
			part( 'cancel' ).disabled = true;
			try {
				finish( await call( 'cancel' ) );
			} catch ( error ) {
				stop( text( error ) );
			}
			part( 'cancel' ).disabled = false;
		};

		// The app has opened this page after an answer about the age. An order is found by its session below.
		const comeBack = async ( code ) => {
			const current = {};
			job = current;
			part( 'hint' ).textContent = 'Die Freigabe wird geprüft.';
			show( 'scan' );
			try {
				const answer = await call( code ? 'return' : 'status', code );
				if ( job !== current ) {
					return;
				}
				if ( ! code && answer.state === 'NONE' ) {
					// The other tab has already heard that it was declined.
					stop( ENDS.DECLINED );
				} else if (
					HINTS[ answer.state ] ||
					[ 'NONE', 'EXPIRED' ].includes( answer.state )
				) {
					stop(
						'Die Freigabe ist abgelaufen oder wurde in einem anderen Browser begonnen. Bitte starte hier noch einmal.'
					);
				} else {
					finish( answer );
				}
			} catch ( error ) {
				if ( job === current ) {
					stop( text( error ) );
				}
			}
		};

		part( 'link' ).addEventListener( 'click', () => {
			linked = true;
		} );
		part( 'start' ).addEventListener( 'click', start );
		part( 'cancel' ).addEventListener( 'click', cancel );
		if ( isOrder && panel.dataset.gtbPending ) {
			// The page was loaded again while a request was open.
			job = {};
			part( 'hint' ).textContent = 'Der offene Vorgang wird geprüft.';
			show( 'scan' );
			follow( job );
		} else if ( ! isOrder && returned ) {
			comeBack( returned[ 1 ] );
		}
	};

	const openSeal = ( url ) => {
		const dialog = document.createElement( 'dialog' );
		dialog.className = 'gtb-seal-view';
		dialog.setAttribute( 'aria-label', 'GTB-Siegel prüfen' );
		const close = document.createElement( 'button' );
		close.type = 'button';
		close.textContent = 'Zurück zum Shop';
		close.addEventListener( 'click', () => dialog.close() );
		const frame = document.createElement( 'iframe' );
		frame.title = 'Prüfseite von GTB';
		// No scripts. Links of the check page open in a new tab.
		frame.setAttribute(
			'sandbox',
			'allow-same-origin allow-popups allow-popups-to-escape-sandbox'
		);
		frame.src = url;
		dialog.append( close, frame );
		dialog.addEventListener( 'close', () => dialog.remove() );
		document.body.append( dialog );
		dialog.showModal();
	};

	document.querySelectorAll( '.gtb-panel' ).forEach( connect );
	document
		.querySelector( '[data-gtb-seal]' )
		?.addEventListener( 'click', ( event ) =>
			openSeal( event.currentTarget.dataset.gtbSeal )
		);
} )();
