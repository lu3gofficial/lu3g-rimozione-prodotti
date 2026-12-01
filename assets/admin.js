/* LU3G Rimozione Prodotti – passi a blocchi (anteprima, esecuzione, annullamento) */
( function () {
	'use strict';
	var box = document.querySelector( '.lu3g-rp-job' );
	if ( ! box || ! window.LU3G_RP ) {
		return;
	}
	var job = box.getAttribute( 'data-job' );
	var progress = box.querySelector( '.lu3g-rp-progress' );
	var bar = progress.querySelector( 'progress' );
	var num = progress.querySelector( '.lu3g-rp-progress__num' );
	var title = progress.querySelector( '.lu3g-rp-progress__title' );
	var log = progress.querySelector( '.lu3g-rp-log' );
	var running = false;
	var titles = { analyze: 'Anteprima in corso', run: 'Rimozione in corso', undo: 'Ripristino in corso' };

	function addLog( text, cls ) {
		var li = document.createElement( 'li' );
		li.textContent = text;
		if ( cls ) {
			li.className = cls;
		}
		log.insertBefore( li, log.firstChild );
	}

	function post( step ) {
		var body = new FormData();
		body.append( 'action', 'lu3g_rp_step' );
		body.append( 'nonce', LU3G_RP.nonce );
		body.append( 'job', job );
		body.append( 'step', step );
		return fetch( LU3G_RP.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json().catch( function () {
				throw new Error( 'Risposta non valida dal server (codice ' + r.status + '). Prova ad abbassare i prodotti per blocco.' );
			} );
		} );
	}

	function start( step ) {
		if ( running ) {
			return;
		}
		running = true;
		progress.hidden = false;
		title.textContent = titles[ step ] || 'Lavoro in corso';
		box.querySelectorAll( '[data-step]' ).forEach( function ( b ) {
			b.disabled = true;
		} );
		window.addEventListener( 'beforeunload', warn );
		var total = null;
		var retries = 0;

		( function loop() {
			post( step ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && res.data && res.data.error ) || 'Errore sconosciuto' );
				}
				retries = 0;
				var d = res.data;
				if ( null === total ) {
					total = Math.max( d.left + 1, 1 );
				}
				total = Math.max( total, d.left );
				var pct = total ? Math.round( ( ( total - d.left ) / total ) * 100 ) : 100;
				bar.value = pct;
				num.textContent = d.left.toLocaleString( 'it-IT' ) + ' rimanenti';
				( d.log || [] ).forEach( function ( l ) {
					addLog( l, 'is-error' );
				} );
				if ( d.left > 0 ) {
					loop();
				} else {
					bar.value = 100;
					num.textContent = 'Fatto';
					finish( true );
				}
			} ).catch( function ( e ) {
				if ( retries < 3 ) {
					retries++;
					addLog( 'Nuovo tentativo (' + retries + '/3): ' + e.message, 'is-warn' );
					setTimeout( loop, 3000 * retries );
					return;
				}
				addLog( 'Fermato: ' + e.message + ' Ricarica la pagina e riprendi.', 'is-error' );
				finish( false );
			} );
		} )();
	}

	function warn( e ) {
		e.preventDefault();
		e.returnValue = '';
	}

	function finish( ok ) {
		running = false;
		window.removeEventListener( 'beforeunload', warn );
		if ( ok ) {
			addLog( 'Completato. Aggiorno la pagina…' );
			setTimeout( function () {
				window.location.reload();
			}, 800 );
		}
	}

	var confirmInput = box.querySelector( '#lu3g-rp-confirm' );
	var runBtn = box.querySelector( '[data-step="run"]' );
	if ( confirmInput && runBtn ) {
		confirmInput.addEventListener( 'input', function () {
			runBtn.disabled = runBtn.hasAttribute( 'data-empty' ) || confirmInput.value.trim() !== confirmInput.getAttribute( 'data-word' );
		} );
	}

	box.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( '[data-step]' );
		if ( ! b || b.disabled ) {
			return;
		}
		var step = b.getAttribute( 'data-step' );
		if ( 'undo' === step && ! window.confirm( 'Ripristinare i prodotti dal cestino e togliere i redirect creati da questo lavoro?' ) ) {
			return;
		}
		start( step );
	} );

	// anteprima: parte da sola
	if ( 'analyzing' === box.getAttribute( 'data-status' ) ) {
		start( 'analyze' );
	}
} )();
