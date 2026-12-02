/* LU3G Rimozione Prodotti – passi senza ricaricare la pagina, lavori a blocchi, controllo pubblico degli altri siti */
( function () {
	'use strict';

	var SLUG = 'lu3g-rimozione-prodotti';
	var busy = 0; // lavori in corso (anteprima, cestino, verifica…): finché ci sono, si chiede prima di cambiare passo
	var loading = false;
	var pendingRefresh = false;

	function root() {
		return document.querySelector( '.wrap.lu3g-rp' );
	}

	function warn( e ) {
		e.preventDefault();
		e.returnValue = '';
	}
	function busyOn() {
		if ( 0 === busy++ ) {
			window.addEventListener( 'beforeunload', warn );
		}
	}
	function busyOff() {
		busy = Math.max( 0, busy - 1 );
		if ( 0 === busy ) {
			window.removeEventListener( 'beforeunload', warn );
			if ( pendingRefresh ) {
				pendingRefresh = false;
				setTimeout( refresh, 500 );
			}
		}
	}

	/* ---------------------------------------------------------------- Navigazione senza ricaricare */

	function isPluginUrl( url ) {
		return url.origin === window.location.origin && /\/admin\.php$/.test( url.pathname ) && SLUG === url.searchParams.get( 'page' );
	}

	// il messaggio "salvato" si mostra una volta sola: lo si toglie dall'indirizzo
	function cleanUrl( href ) {
		var u = new URL( href, window.location.href );
		u.searchParams.delete( 'msg' );
		return u.toString();
	}

	function showError( text ) {
		var r = root();
		if ( ! r ) {
			return;
		}
		var old = r.querySelector( '.lu3g-alert--soft' );
		if ( old ) {
			old.remove();
		}
		var div = document.createElement( 'div' );
		div.className = 'lu3g-alert lu3g-alert--error lu3g-alert--soft';
		div.innerHTML = '<span class="lu3g-alert__icon" aria-hidden="true"></span><p></p>';
		div.querySelector( 'p' ).textContent = text;
		var hero = r.querySelector( '.lu3g-tabs' ) || r.querySelector( '.lu3g-hero' );
		if ( hero && hero.nextSibling ) {
			r.insertBefore( div, hero.nextSibling );
		} else {
			r.insertBefore( div, r.firstChild );
		}
		div.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	/**
	 * Carica una pagina del plugin e sostituisce solo il riquadro del plugin.
	 * mode: 'push' (nuovo passo), 'replace' (aggiornamento sul posto), 'pop' (indietro del browser)
	 */
	function load( url, opts, mode ) {
		var r = root();
		if ( ! r || loading ) {
			return;
		}
		loading = true;
		r.classList.add( 'is-loading' );
		var scroll = window.scrollY;
		var o = opts || {};
		o.credentials = 'same-origin';
		o.headers = { 'X-Requested-With': 'lu3g-rp' };
		fetch( url, o ).then( function ( res ) {
			return res.text().then( function ( html ) {
				return { url: res.url || url, html: html, status: res.status };
			} );
		} ).then( function ( res ) {
			var doc = new DOMParser().parseFromString( res.html, 'text/html' );
			var fresh = doc.querySelector( '.wrap.lu3g-rp' );
			loading = false;
			r.classList.remove( 'is-loading' );
			if ( ! fresh ) {
				// risposta che non è una pagina del plugin (es. sessione scaduta, errore di WordPress)
				var msg = ( doc.body ? doc.body.textContent : '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 300 );
				if ( /wp-login\.php/.test( res.url ) ) {
					window.location.href = res.url;
					return;
				}
				showError( msg || 'Risposta non valida dal server (codice ' + res.status + ').' );
				return;
			}
			r.replaceWith( fresh );
			if ( doc.title ) {
				document.title = doc.title;
			}
			var clean = cleanUrl( res.url );
			if ( 'push' === mode && clean !== window.location.href ) {
				window.history.pushState( { lu3g: 1 }, '', clean );
			} else if ( 'pop' !== mode ) {
				window.history.replaceState( { lu3g: 1 }, '', clean );
			}
			boot( fresh );
			if ( 'replace' === mode ) {
				window.scrollTo( 0, scroll );
			} else {
				var top = fresh.getBoundingClientRect().top + window.scrollY - 40;
				if ( window.scrollY > top ) {
					window.scrollTo( { top: Math.max( 0, top ), behavior: 'smooth' } );
				}
			}
			var focus = fresh.querySelector( '.lu3g-alert' ) || fresh.querySelector( '.lu3g-step h3' );
			if ( focus ) {
				focus.setAttribute( 'tabindex', '-1' );
				focus.focus( { preventScroll: true } );
			}
		} ).catch( function () {
			loading = false;
			r.classList.remove( 'is-loading' );
			if ( ! o.method || 'GET' === o.method ) {
				window.location.href = url; // ripiego: caricamento normale
			} else {
				showError( 'Il server non risponde. Controlla la connessione e riprova.' );
			}
		} );
	}

	// con un altro controllo ancora in corso (es. il secondo sito) si aggiorna solo quando finisce anche quello
	function refresh() {
		if ( busy > 0 ) {
			pendingRefresh = true;
			return;
		}
		load( window.location.href, null, 'replace' );
	}

	function leaveOk() {
		return ! busy || window.confirm( 'C\'è un lavoro in corso: se cambi pagina si ferma (potrai riprenderlo). Continuare?' );
	}

	document.addEventListener( 'click', function ( e ) {
		var a = e.target.closest && e.target.closest( '.wrap.lu3g-rp a[href]' );
		if ( ! a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return;
		}
		if ( a.target && '_self' !== a.target ) {
			return;
		}
		var url = new URL( a.href, window.location.href );
		if ( ! isPluginUrl( url ) ) {
			return; // download, link esterni, altre pagine di WordPress: comportamento normale
		}
		e.preventDefault();
		if ( leaveOk() ) {
			load( url.toString(), null, 'push' );
		}
	} );

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form.closest || ! form.closest( '.wrap.lu3g-rp' ) || e.defaultPrevented ) {
			return;
		}
		// i moduli hanno un campo nascosto "action", che copre form.action: si legge l'attributo
		var target = form.getAttribute( 'action' ) || '';
		if ( 'post' !== ( form.getAttribute( 'method' ) || '' ).toLowerCase() || ! /admin-post\.php/.test( target ) ) {
			return;
		}
		e.preventDefault();
		if ( ! leaveOk() ) {
			return;
		}
		var data = new FormData( form );
		if ( e.submitter && e.submitter.name ) {
			data.append( e.submitter.name, e.submitter.value );
		}
		load( new URL( target, window.location.href ).toString(), { method: 'POST', body: data }, 'push' );
	} );

	window.addEventListener( 'popstate', function () {
		if ( isPluginUrl( new URL( window.location.href ) ) ) {
			load( window.location.href, null, 'pop' );
		}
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

	/* ---------------------------------------------------------------- Inizializzazione del riquadro */

	function boot( r ) {
		if ( ! r ) {
			return;
		}
		syncShow();

		// nome del file scelto nei riquadri di caricamento
		r.querySelectorAll( '.lu3g-drop input[type=file]' ).forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				var small = input.closest( '.lu3g-drop' ).querySelector( 'small' );
				var names = Array.prototype.map.call( input.files, function ( f ) {
					return f.name;
				} );
				small.textContent = names.length ? names.join( ', ' ) : small.getAttribute( 'data-default' );
				input.closest( '.lu3g-drop' ).classList.toggle( 'has-file', names.length > 0 );
			} );
		} );

		// dopo lo scarico dell'elenco si aggiorna il riquadro, così la verifica risulta fatta
		r.querySelectorAll( '[data-reload]' ).forEach( function ( a ) {
			a.addEventListener( 'click', function () {
				setTimeout( refresh, 1500 );
			} );
		} );

		r.querySelectorAll( '.lu3g-site [data-remote-go]' ).forEach( initRemote );

		var box = r.querySelector( '.lu3g-rp-runner' );
		if ( box && window.LU3G_RP ) {
			initRunner( box );
		}
	}

	/* ---------------------------------------------------------------- Verifica diretta sugli altri siti */

	function initRemote( btn ) {
		btn.addEventListener( 'click', function () {
			var card = btn.closest( '.lu3g-site' );
			var runner = btn.closest( '.lu3g-rp-runner' );
			var prog = card.querySelector( '.lu3g-site__progress' );
			var bar = prog.querySelector( '.lu3g-bar span' );
			var txt = prog.querySelector( 'small' );
			var buttons = card.querySelectorAll( '[data-remote-go]' );
			var first = btn.getAttribute( 'data-op' ) || 'start';
			if ( 'start' === first && card.querySelector( '[data-op=step]' ) && ! window.confirm( 'Ricominciare da capo? Le pagine già lette andranno rilette.' ) ) {
				return;
			}
			buttons.forEach( function ( b ) {
				b.disabled = true;
			} );
			prog.hidden = false;
			prog.classList.remove( 'is-failed', 'is-done', 'is-paused' );
			prog.classList.add( 'is-running' );
			if ( 'start' === first ) {
				bar.style.width = '0%';
				txt.textContent = 'Collegamento a ' + card.getAttribute( 'data-site' ) + '…';
			} else {
				txt.textContent = 'Riprendo il controllo…';
			}
			var retries = 0;
			var waits = 0;
			busyOn();
			( function next( op ) {
				var body = new FormData();
				body.append( 'action', 'lu3g_rp_crawl' );
				body.append( 'nonce', LU3G_RP.nonce );
				body.append( 'id', runner.getAttribute( 'data-id' ) );
				body.append( 'site', card.getAttribute( 'data-site' ) );
				body.append( 'op', op );
				body.append( 'mode', btn.getAttribute( 'data-mode' ) || 'rapido' );
				fetch( LU3G_RP.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
					return r.json().catch( function () {
						throw new Error( 'Il server ha dato un errore (codice ' + r.status + ') invece di una risposta valida.' );
					} );
				} ).then( function ( res ) {
					if ( res && ! res.success && res.data && res.data.busy && waits < 20 ) {
						// il passo precedente (es. dopo un timeout) gira ancora sul server: si aspetta e si continua
						waits++;
						txt.textContent = res.data.error;
						setTimeout( function () {
							next( op );
						}, 8000 );
						return;
					}
					if ( ! res || ! res.success ) {
						var err = new Error( ( res && res.data && res.data.error ) || 'Errore sconosciuto' );
						err.fatal = true;
						throw err;
					}
					retries = 0;
					waits = 0;
					var d = res.data;
					bar.style.width = ( d.pct || 0 ) + '%';
					txt.textContent = d.label || '';
					if ( d.next ) {
						next( d.next );
					} else {
						prog.classList.remove( 'is-running' );
						prog.classList.add( 'is-done' );
						busyOff();
						setTimeout( refresh, 2500 );
					}
				} ).catch( function ( e ) {
					// errore di rete o del server: lo stato è sul server, si riprova e poi si può riprendere
					if ( ! e.fatal && retries < 5 && 'start' !== op ) {
						retries++;
						txt.textContent = 'Nuovo tentativo (' + retries + '/5)…';
						setTimeout( function () {
							next( op );
						}, 3000 * retries );
						return;
					}
					prog.classList.remove( 'is-running' );
					prog.classList.add( 'is-failed' );
					txt.textContent = e.message + ( 'start' !== op ? ' Puoi riprendere da qui.' : '' );
					if ( 'start' !== op ) {
						btn.setAttribute( 'data-op', 'step' );
						btn.textContent = 'Riprendi il controllo';
					}
					buttons.forEach( function ( b ) {
						b.disabled = false;
					} );
					busyOff();
				} );
			} )( first );
		} );
	}

	/* ---------------------------------------------------------------- Lavori a blocchi */

	function initRunner( box ) {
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

		function finish( ok ) {
			running = false;
			progress.classList.remove( 'is-running' );
			busyOff();
			if ( ok ) {
				progress.classList.add( 'is-done' );
				addLog( 'Completato. Aggiorno il riquadro…' );
				setTimeout( function () {
					if ( document.body.contains( box ) ) {
						refresh();
					}
				}, 800 );
			} else {
				progress.classList.add( 'is-failed' );
			}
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
			busyOn();
			progress.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			var total = null;
			var retries = 0;

			( function loop() {
				if ( ! document.body.contains( box ) ) {
					// l'utente ha cambiato pagina: il lavoro si ferma e riprende da dove era
					running = false;
					busyOff();
					return;
				}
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
					addLog( 'Fermato: ' + e.message + ' Aggiorna la pagina e riprendi.', 'is-error' );
					finish( false );
				} );
			} )();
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
	}

	var first = root();
	if ( first ) {
		if ( /[?&]msg=/.test( window.location.search ) ) {
			window.history.replaceState( { lu3g: 1 }, '', cleanUrl( window.location.href ) );
		}
		boot( first );
	}
} )();
