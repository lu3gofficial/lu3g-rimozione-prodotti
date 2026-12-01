<?php
/**
 * Redirect degli indirizzi dei prodotti eliminati.
 *
 * Due destinazioni possibili, scelte nel lavoro:
 * - "rankmath": il redirect si crea nel modulo Redirezioni di Rank Math (consigliato se Rank Math c'è: si vede e si
 *   modifica dal suo pannello, e resta anche se questo plugin viene disattivato);
 * - "plugin": il redirect lo serve questo plugin, solo sulle pagine che altrimenti darebbero 404.
 *
 * Codici: 301 (spostato, con destinazione) oppure 410 (rimosso definitivamente, senza destinazione).
 * Gli indirizzi si salvano come percorso senza dominio e senza barre iniziali e finali: "prodotto/horo-beige".
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Redirects {

	public static function init(): void {
		if ( get_option( 'lu3g_rp_has_redirects' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'serve' ), 1 );
		}
	}

	/** Percorso normalizzato di un indirizzo del sito. */
	public static function path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '/' !== $home && '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( rtrim( $home, '/' ) ) );
		}
		return trim( rawurldecode( $path ), '/' );
	}

	public static function rank_math_available(): bool {
		global $wpdb;
		if ( ! class_exists( '\RankMath\Helper' ) ) {
			return false;
		}
		if ( method_exists( '\RankMath\Helper', 'is_module_active' ) && ! \RankMath\Helper::is_module_active( 'redirections' ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'rank_math_redirections';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Crea il redirect. Restituisce il riferimento ("rm:ID" o "lu:ID"), "exists" se c'era già, o WP_Error.
	 */
	public static function add( string $path, int $code, string $target, string $store, int $job_id ) {
		if ( '' === $path ) {
			return new WP_Error( 'lu3g_rp_path', 'Indirizzo vuoto' );
		}
		$code   = 301 === $code ? 301 : 410;
		$target = 301 === $code ? $target : '';
		if ( 'rankmath' === $store ) {
			return self::add_rank_math( $path, $code, $target );
		}
		return self::add_internal( $path, $code, $target, $job_id );
	}

	private static function add_rank_math( string $path, int $code, string $target ) {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		$like  = '%' . $wpdb->esc_like( 's:' . strlen( $path ) . ':"' . $path . '"' ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE sources LIKE %s LIMIT 1", $like ) ) ) {
			return 'exists';
		}

		// Inserimento diretto nella tabella di Rank Math, nello stesso formato che usa il suo pannello
		// (sources serializzato, confronto "exact"). Si evita la sua API interna, che cambia tra le versioni:
		// così il riferimento salvato per l'annullamento è sempre l'ID vero della riga.
		$now = current_time( 'mysql' );
		$ok  = $wpdb->insert(
			$table,
			array(
				'sources'     => maybe_serialize(
					array(
						array(
							'pattern'    => $path,
							'comparison' => 'exact',
							'ignore'     => '',
						),
					)
				),
				'url_to'      => $target,
				'header_code' => $code,
				'hits'        => 0,
				'status'      => 'active',
				'created'     => $now,
				'updated'     => $now,
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			return new WP_Error( 'lu3g_rp_rm', 'Rank Math: redirect non salvato (' . $wpdb->last_error . ')' );
		}
		$id = (int) $wpdb->insert_id;
		/** Dopo la creazione di un redirect in Rank Math (per svuotare cache esterne, …). */
		do_action( 'lu3g_rp_rank_math_redirect_added', $id, $path, $code, $target );
		return 'rm:' . $id;
	}

	private static function add_internal( string $path, int $code, string $target, int $job_id ) {
		global $wpdb;
		$hash = md5( strtolower( $path ) );
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . LU3G_RP_DB::redirects() . ' WHERE path_hash = %s', $hash ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return 'exists';
		}
		$ok = $wpdb->insert(
			LU3G_RP_DB::redirects(),
			array(
				'path'      => $path,
				'path_hash' => $hash,
				'code'      => $code,
				'target'    => $target,
				'job_id'    => $job_id,
				'created'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s' )
		);
		if ( ! $ok ) {
			return new WP_Error( 'lu3g_rp_db', 'Redirect non salvato (' . $wpdb->last_error . ')' );
		}
		$id = (int) $wpdb->insert_id; // da leggere subito: update_option() fa altre query
		update_option( 'lu3g_rp_has_redirects', 1, true );
		return 'lu:' . $id;
	}

	/** Toglie un redirect creato da un lavoro (annullamento). */
	public static function remove( string $ref ): void {
		global $wpdb;
		if ( 0 === strpos( $ref, 'rm:' ) ) {
			$id = (int) substr( $ref, 3 );
			$wpdb->delete( $wpdb->prefix . 'rank_math_redirections', array( 'id' => $id ), array( '%d' ) );
			$cache = $wpdb->prefix . 'rank_math_redirections_cache';
			if ( $cache === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cache ) ) ) {
				$wpdb->delete( $cache, array( 'redirection_id' => $id ), array( '%d' ) );
			}
		} elseif ( 0 === strpos( $ref, 'lu:' ) ) {
			$wpdb->delete( LU3G_RP_DB::redirects(), array( 'id' => (int) substr( $ref, 3 ) ), array( '%d' ) );
		}
	}

	/** Redirect interni: solo dove WordPress risponderebbe 404. */
	public static function serve(): void {
		global $wpdb;
		if ( ! is_404() ) {
			return;
		}
		$path = self::path( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $path ) {
			return;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, code, target FROM ' . LU3G_RP_DB::redirects() . ' WHERE path_hash = %s', md5( strtolower( $path ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . LU3G_RP_DB::redirects() . ' SET hits = hits + 1, last_hit = %s WHERE id = %d', current_time( 'mysql' ), $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 301 === (int) $row->code && $row->target ) {
			wp_redirect( $row->target, 301, 'LU3G Rimozione Prodotti' ); // phpcs:ignore WordPress.Security.SafeRedirect -- destinazione scelta dall'amministratore
			exit;
		}
		// 410: si mostra la normale pagina 404 del tema, ma con il codice "rimosso definitivamente".
		// WordPress altrimenti "indovina" un indirizzo simile (prodotto-1 → prodotto-13) e fa un 301 sbagliato.
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		status_header( 410 );
		nocache_headers();
	}
}
