<?php
/**
 * Verifica diretta delle immagini sugli altri siti che usano lo stesso bucket, senza scambio di file.
 *
 * Lato "altro sito": endpoint REST (lu3g-rp/v1) che creano una verifica, la fanno avanzare a blocchi e ne
 * restituiscono l'esito. Accesso solo con utente autorizzato: si usa una password applicazione di WordPress
 * (Utenti → Profilo → Password applicazione), che si può revocare in ogni momento.
 *
 * Lato "sito che elimina": il pannello passa utente e password applicazione a ogni chiamata (non vengono salvati),
 * il server li usa per parlare con l'altro sito e salva l'esito nel lavoro come se fosse stato caricato a mano.
 * Si contattano solo i domini indicati nel lavoro, in https (http solo per indirizzi locali di prova).
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Remote {

	const NS    = 'lu3g-rp/v1';
	const CHUNK = 1000;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/* ---------------------------------------------------------------- Lato altro sito: REST */

	public static function routes(): void {
		$perm = function () {
			return current_user_can( LU3G_RP_Admin::cap() );
		};
		register_rest_route(
			self::NS,
			'/ping',
			array(
				'methods'             => 'GET',
				'permission_callback' => $perm,
				'callback'            => function () {
					return array(
						'ok'      => true,
						'version' => LU3G_RP_VERSION,
						'site'    => home_url( '/' ),
						'offload' => LU3G_RP_Media::offload() ? LU3G_RP_Media::offload()[0] : '',
					);
				},
			)
		);
		register_rest_route(
			self::NS,
			'/checks',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => function ( WP_REST_Request $r ) {
					$source = esc_url_raw( (string) $r->get_param( 'source' ) );
					$res    = LU3G_RP_Shared::create_check_items( (array) $r->get_param( 'items' ), $source, 'Verifica diretta da ' . LU3G_RP_Shared::host( $source ) );
					return is_wp_error( $res ) ? $res : array( 'id' => $res );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/checks/(?P<id>\d+)/items',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => function ( WP_REST_Request $r ) {
					return array( 'added' => LU3G_RP_Shared::add_check_items( (int) $r['id'], (array) $r->get_param( 'items' ) ) );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/checks/(?P<id>\d+)/scan',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => function ( WP_REST_Request $r ) {
					$res = LU3G_RP_Shared::scan_batch( (int) $r['id'] );
					return empty( $res['error'] ) ? $res : new WP_Error( 'lu3g_rp_scan', $res['error'], array( 'status' => 500 ) );
				},
			)
		);
		register_rest_route(
			self::NS,
			'/checks/(?P<id>\d+)/results',
			array(
				'methods'             => 'GET',
				'permission_callback' => $perm,
				'callback'            => function ( WP_REST_Request $r ) {
					$check = LU3G_RP_Shared::get_check( (int) $r['id'] );
					if ( ! $check || 'done' !== $check['status'] ) {
						return new WP_Error( 'lu3g_rp_not_done', 'La verifica non è finita.', array( 'status' => 409 ) );
					}
					return array(
						'site' => home_url( '/' ),
						'rows' => LU3G_RP_Shared::check_rows( (int) $r['id'] ),
					);
				},
			)
		);
	}

	/* ---------------------------------------------------------------- Lato sito che elimina: client */

	private static function local( string $site ): bool {
		$h = preg_replace( '/:\d+$/', '', $site );
		return 'localhost' === $h || '127.0.0.1' === $h || (bool) preg_match( '/\.(test|local|localhost)$/', (string) $h );
	}

	/** @return array|WP_Error corpo JSON della risposta */
	private static function call( string $base, array $auth, string $method, string $route, ?array $body = null ) {
		$args = array(
			'method'      => $method,
			'timeout'     => 90,
			'redirection' => 'GET' === $method ? 3 : 0,
			'headers'     => array(
				'Authorization' => 'Basic ' . base64_encode( $auth[0] . ':' . $auth[1] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( add_query_arg( 'rest_route', '/' . self::NS . $route, $base ), $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'lu3g_rp_remote', 'Il sito non risponde: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'lu3g_rp_remote', 'Accesso negato: controlla utente e password applicazione (l\'utente deve essere amministratore su quel sito).' );
		}
		if ( 404 === $code && is_array( $data ) && 'rest_no_route' === ( $data['code'] ?? '' ) ) {
			return new WP_Error( 'lu3g_rp_remote', 'Su quel sito LU3G Rimozione Prodotti non è installato o attivo, oppure è una versione vecchia: installalo o aggiornalo da LU3G Hub.' );
		}
		if ( $code >= 300 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : 'risposta non valida (codice ' . $code . ')';
			return new WP_Error( 'lu3g_rp_remote', 'Errore dal sito: ' . wp_strip_all_tags( (string) $msg ) );
		}
		return $data;
	}

	/** Indirizzo base del sito (quello che risponde al ping). @return array|WP_Error [ base, ping ] */
	private static function connect( string $site, array $auth ) {
		$schemes = self::local( $site ) ? array( 'https', 'http' ) : array( 'https' );
		$last    = null;
		foreach ( $schemes as $scheme ) {
			foreach ( array( $site, 'www.' . $site ) as $host ) {
				$ping = self::call( $scheme . '://' . $host . '/', $auth, 'GET', '/ping' );
				if ( ! is_wp_error( $ping ) ) {
					return array( trailingslashit( (string) $ping['site'] ), $ping );
				}
				$last = $ping;
				if ( false === strpos( $ping->get_error_message(), 'non risponde' ) ) {
					return $ping; // il sito risponde ma rifiuta: inutile provare altri indirizzi
				}
			}
		}
		return $last;
	}

	/** Immagini del lavoro da $offset in poi: allegato => indirizzo. */
	private static function chunk( int $job_id, int $offset ): array {
		$ids = array_keys( LU3G_RP_Shared::job_images( $job_id ) );
		sort( $ids );
		$out = array();
		foreach ( array_slice( $ids, $offset, self::CHUNK ) as $aid ) {
			$url = (string) wp_get_attachment_url( $aid );
			$out[ $aid ] = '' !== $url ? $url : (string) get_post_meta( $aid, '_wp_attached_file', true );
		}
		return array( $out, count( $ids ) );
	}

	/**
	 * Un passo della verifica diretta, chiamato più volte dal pannello.
	 * op: start → push (finché serve) → scan (finché serve) → finish.
	 */
	public static function step( array $job, string $site, array $auth, string $op, array $state ) {
		if ( ! in_array( $site, LU3G_RP_Shared::sites( (string) $job['settings']['shared_sites'] ), true ) ) {
			return new WP_Error( 'lu3g_rp_remote', 'Questo sito non è tra quelli indicati nel lavoro.' );
		}
		if ( '' === $auth[0] || '' === $auth[1] ) {
			return new WP_Error( 'lu3g_rp_remote', 'Scrivi utente e password applicazione dell\'altro sito.' );
		}
		$id = (int) $job['id'];

		if ( 'start' === $op ) {
			$conn = self::connect( $site, $auth );
			if ( is_wp_error( $conn ) ) {
				return $conn;
			}
			list( $items, $total ) = self::chunk( $id, 0 );
			if ( ! $items ) {
				return new WP_Error( 'lu3g_rp_remote', 'Il lavoro non ha immagini da verificare.' );
			}
			$res = self::call( $conn[0], $auth, 'POST', '/checks', array( 'source' => home_url( '/' ), 'items' => (object) $items ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return array(
				'base'   => $conn[0],
				'check'  => (int) $res['id'],
				'pushed' => count( $items ),
				'total'  => $total,
				'next'   => count( $items ) < $total ? 'push' : 'scan',
				'label'  => 'Collegato a ' . LU3G_RP_Shared::host( $conn[0] ) . ' (plugin ' . $conn[1]['version'] . '). Invio dell\'elenco…',
				'pct'    => 2,
			);
		}

		$base  = esc_url_raw( (string) ( $state['base'] ?? '' ) );
		$check = (int) ( $state['check'] ?? 0 );
		if ( ! $base || ! $check || LU3G_RP_Shared::host( $base ) !== $site ) {
			return new WP_Error( 'lu3g_rp_remote', 'Verifica interrotta: ricomincia.' );
		}

		if ( 'push' === $op ) {
			$offset                = (int) ( $state['pushed'] ?? 0 );
			list( $items, $total ) = self::chunk( $id, $offset );
			if ( $items ) {
				$res = self::call( $base, $auth, 'POST', '/checks/' . $check . '/items', array( 'items' => (object) $items ) );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			$pushed = $offset + count( $items );
			return array_merge( $state, array( 'pushed' => $pushed, 'total' => $total, 'next' => $pushed < $total ? 'push' : 'scan', 'label' => 'Invio dell\'elenco: ' . number_format_i18n( $pushed ) . ' di ' . number_format_i18n( $total ), 'pct' => (int) floor( 10 * $pushed / max( 1, $total ) ) ) );
		}

		if ( 'scan' === $op ) {
			$res = self::call( $base, $auth, 'POST', '/checks/' . $check . '/scan' );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$done = 0 === (int) $res['left'];
			return array_merge( $state, array( 'next' => $done ? 'finish' : 'scan', 'label' => $done ? 'Ricerca finita, scarico l\'esito…' : 'Ricerca in ' . ( $res['label'] ?? '' ) . ( (int) $res['found'] ? ' · ' . number_format_i18n( (int) $res['found'] ) . ' in uso' : '' ), 'pct' => 10 + (int) floor( 0.88 * (int) $res['pct'] ) ) );
		}

		if ( 'finish' === $op ) {
			$res = self::call( $base, $auth, 'GET', '/checks/' . $check . '/results' );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			if ( LU3G_RP_Shared::host( (string) $res['site'] ) === LU3G_RP_Shared::host( home_url() ) ) {
				return new WP_Error( 'lu3g_rp_remote', 'Il sito contattato è questo stesso sito.' );
			}
			$saved = LU3G_RP_Shared::save_result( $id, $site, (array) $res['rows'], 'verifica diretta' );
			return array( 'next' => '', 'pct' => 100, 'label' => 'Fatto: ' . number_format_i18n( $saved['rows'] ) . ' immagini verificate, ' . number_format_i18n( $saved['in_use'] ) . ' in uso su ' . $site . '.' );
		}
		return new WP_Error( 'lu3g_rp_remote', 'Passo sconosciuto.' );
	}
}
