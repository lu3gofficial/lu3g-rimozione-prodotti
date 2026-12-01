/* LU3G Rimozione Prodotti – passi a blocchi (anteprima, esecuzione, annullamento, verifica immagini) */
( function () {
	'use strict';

	// nome del file scelto nei riquadri di caricamento
	document.querySelectorAll( '.lu3g-drop input[type=file]' ).forEach( function ( input ) {
		input.addEventListener( 'change', function () {
			var small = input.closest( '.lu3g-drop' ).querySelector( 'small' );
			var names = Array.prototype.map.call( input.files, function ( f ) {
				return f.name;
			} );
			small.textContent = names.length ? names.join( ', ' ) : small.getAttribute( 'data-default' );
			input.closest( '.lu3g-drop' ).classList.toggle( 'has-file', names.length > 0 );
		} );
	} );

	// domande che compaiono solo con una certa risposta (data-show-if="nome=valore")
	function syncShow() {
		document.querySelectorAll( '[data-show-if]' ).forEach( function ( el ) {
			var rule = el.getAttribute( 'data-show-if' ).split( '=' );
			var checked = document.querySelector( 'input[name="' + rule[0] + '"]:checked' );
			el.hidden = ! checked || checked.value !== rule[1];
		} );
	}
	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches && e.target.matches( 'input[type=radio]' ) ) {
			syncShow();
		}
	} );
	syncShow();

	// dopo lo scarico dell'elenco la pagina si aggiorna, così la verifica risulta fatta
	document.querySelectorAll( '[data-reload]' ).forEach( function ( a ) {
		a.addEventListener( 'click', function () {
			setTimeout( function () {
				window.location.reload();
			}, 2500 );
		} );
	} );

	var box = document.querySelector( '.lu3g-rp-runner' );
	if ( ! box || ! window.LU3G_RP ) {
		return;
	}
	var id = box.getAttribute( 'data-id' );
	var progress = box.querySelector( '.lu3g-progress' );
	var bar = progress.querySelector( '.lu3g-bar span' );
	var num = progress.querySelector( '.lu3g-progress__num' );
	var title = progress.querySelector( '.lu3g-progress__title' );
	var log = progress.querySelector( '.lu3g-log' );
	var running = false;
	var titles = { analyze: 'Anteprima in corso', trash: 'Spostamento nel cestino', 'delete': 'Eliminazione definitiva', undo: 'Ripristino in corso', scan: 'Verifica in corso' };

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
		body.append( 'id', id );
		body.append( 'step', step );
		return fetch( LU3G_RP.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json().catch( function () {
				throw new Error( 'Risposta non valida dal server (codice ' + r.status + '). Prova ad abbassare i prodotti per blocco.' );
			} );
		} );
	}

	function setBar( pct ) {
		bar.style.width = Math.max( 0, Math.min( 100, pct ) ) + '%';
	}

	function start( step ) {
		if ( running ) {
			return;
		}
		running = true;
		progress.hidden = false;
		progress.classList.add( 'is-running' );
		title.textContent = titles[ step ] || 'Lavoro in corso';
		box.querySelectorAll( '[data-step]' ).forEach( function ( b ) {
			b.disabled = true;
		} );
		window.addEventListener( 'beforeunload', warn );
		progress.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		var total = null;
		var retries = 0;

		( function loop() {
			post( step ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && res.data && res.data.error ) || 'Errore sconosciuto' );
				}
				retries = 0;
				var d = res.data;
				if ( 'number' === typeof d.pct ) {
					setBar( d.pct );
					num.textContent = d.pct + '%' + ( d.found ? ' · ' + d.found.toLocaleString( 'it-IT' ) + ' in uso' : '' );
					if ( d.label ) {
						title.textContent = titles[ step ] + ': ' + d.label;
					}
				} else {
					if ( null === total ) {
						total = Math.max( d.left + 1, 1 );
					}
					total = Math.max( total, d.left );
					setBar( total ? Math.round( ( ( total - d.left ) / total ) * 100 ) : 100 );
					num.textContent = d.left.toLocaleString( 'it-IT' ) + ' rimanenti';
				}
				( d.log || [] ).forEach( function ( l ) {
					addLog( l, 'is-error' );
				} );
				if ( d.left > 0 ) {
					loop();
				} else {
					setBar( 100 );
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
		progress.classList.remove( 'is-running' );
		window.removeEventListener( 'beforeunload', warn );
		if ( ok ) {
			progress.classList.add( 'is-done' );
			addLog( 'Completato. Aggiorno la pagina…' );
			setTimeout( function () {
				window.location.reload();
			}, 800 );
		} else {
			progress.classList.add( 'is-failed' );
		}
	}

	// il pulsante di un passo si attiva solo con tutte le verifiche spuntate (e la parola di conferma, se c'è)
	box.querySelectorAll( '.lu3g-go' ).forEach( function ( go ) {
		var btn = go.querySelector( '[data-step]' );
		var word = go.querySelector( '#lu3g-rp-confirm' );
		function sync() {
			var ok = ! btn.hasAttribute( 'data-empty' );
			go.querySelectorAll( 'input[data-need]' ).forEach( function ( c ) {
				ok = ok && c.checked;
				c.closest( 'li' ).classList.toggle( 'is-ok', c.checked );
			} );
			if ( word ) {
				ok = ok && word.value.trim() === word.getAttribute( 'data-word' );
			}
			btn.disabled = ! ok;
		}
		go.addEventListener( 'input', sync );
		go.addEventListener( 'change', sync );
		sync();
	} );
	box.querySelectorAll( '.lu3g-result input[data-need]' ).forEach( function ( c ) {
		c.addEventListener( 'change', function () {
			c.closest( 'li' ).classList.toggle( 'is-ok', c.checked );
		} );
	} );

	box.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( '[data-step]' );
		if ( ! b || b.disabled ) {
			return;
		}
		var step = b.getAttribute( 'data-step' );
		if ( 'undo' === step && ! window.confirm( 'Ripristinare i prodotti dal cestino e togliere i redirect creati da questo lavoro?' ) ) {
			return;
		}
		if ( 'delete' === step && ! window.confirm( 'Ultima conferma: eliminare definitivamente questi prodotti? Non si può annullare.' ) ) {
			return;
		}
		start( step );
	} );

	// anteprima e verifica partono da sole
	var status = box.getAttribute( 'data-status' );
	if ( 'analyzing' === status ) {
		start( 'analyze' );
	} else if ( 'scanning' === status ) {
		start( 'scan' );
	}
} )();
