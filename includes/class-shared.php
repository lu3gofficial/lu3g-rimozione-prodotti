<?php
/**
 * Immagini su un bucket S3 condiviso tra più siti.
 *
 * Se lo stesso bucket serve più siti, un'immagine di questo sito può essere usata anche da un altro
 * (sito clonato, immagine incollata per indirizzo in una pagina, …). Eliminandola da qui, il plugin di offload
 * la toglie dal bucket e sull'altro sito l'immagine sparisce. Per questo l'eliminazione delle immagini
 * resta bloccata finché ogni sito indicato non è stato controllato:
 *
 * 1. su questo sito: "Scarica immagini da verificare" (CSV con ID allegato, indirizzo e chiave nel bucket);
 * 2. sull'altro sito, con questo stesso plugin: Verifica immagini → carica il CSV. Il plugin cerca gli indirizzi
 *    in contenuti, campi personalizzati (anche Elementor e JetEngine), opzioni, termini e tabella di WP Offload Media.
 *    Non modifica nulla e restituisce un CSV con l'esito di ogni immagine;
 * 3. su questo sito: carica il CSV dell'esito. Le immagini "in uso" non vengono eliminate.
 *
 * Il confronto è prudente: vale la chiave completa nel bucket ma anche solo il nome del file (senza le misure
 * -300x300, -scaled, .webp). Un nome uguale basta per tenere l'immagine.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Shared {

	const EXT = 'jpe?g|png|gif|webp|avif|svg|bmp|tiff?|heic';

	/* ---------------------------------------------------------------- Normalizzazione */

	/** Chiave confrontabile di un indirizzo o percorso di immagine: da "wp-content/uploads/" in poi, minuscola, senza misure. */
	public static function key( string $s ): string {
		$s = trim( html_entity_decode( str_replace( '\\/', '/', $s ), ENT_QUOTES ) );
		if ( preg_match( '#^(?:https?:)?//#i', $s ) ) {
			$s = (string) wp_parse_url( ( 0 === strpos( $s, '//' ) ? 'https:' : '' ) . $s, PHP_URL_PATH );
		}
		$s = (string) preg_replace( '/[?#].*$/', '', $s );
		$s = strtolower( rawurldecode( ltrim( $s, '/' ) ) );
		$p = strpos( $s, 'wp-content/uploads/' );
		if ( false !== $p ) {
			$s = substr( $s, $p );
		}
		$s = (string) preg_replace( '/\.(jpe?g|png|gif)\.webp$/', '.$1', $s );
		do {
			$before = $s;
			$s      = (string) preg_replace( '/-(\d+x\d+|scaled|rotated|e\d{10,})(?=\.[a-z0-9]+$)/', '', $s );
		} while ( $s !== $before );
		return $s;
	}

	public static function name( string $key ): string {
		return basename( $key );
	}

	/** Dominio senza www, per riconoscere un sito. */
	public static function host( string $url ): string {
		$url  = trim( $url );
		$host = (string) wp_parse_url( preg_match( '#^https?://#i', $url ) ? $url : 'https://' . $url, PHP_URL_HOST );
		return (string) preg_replace( '/^www\./', '', strtolower( $host ) );
	}

	/** Siti indicati nelle impostazioni del lavoro (uno per riga). */
	public static function sites( string $text ): array {
		$out = array();
		foreach ( preg_split( '/[\r\n,;\s]+/', $text ) as $line ) {
			$h = self::host( $line );
			if ( '' !== $h && self::host( home_url() ) !== $h ) {
				$out[ $h ] = $h;
			}
		}
		return array_values( $out );
	}

	/* ---------------------------------------------------------------- Su questo sito: immagini del lavoro */

	/**
	 * Immagini dei prodotti ancora da eliminare nel lavoro.
	 * @return array<int,int[]> allegato => prodotti
	 */
	public static function job_images( int $job_id ): array {
		global $wpdb;
		$items = LU3G_RP_DB::items();
		$out   = array();
		$last  = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, product_id, image_ids FROM {$items} WHERE job_id = %d AND status IN ('ready','trashed') AND image_ids <> '' AND id > %d ORDER BY id LIMIT 2000", $job_id, $last ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$last = (int) $r['id'];
				foreach ( explode( ',', (string) $r['image_ids'] ) as $aid ) {
					$aid = (int) $aid;
					if ( $aid ) {
						$out[ $aid ][] = (int) $r['product_id'];
					}
				}
			}
		} while ( $rows );
		return $out;
	}

	/** CSV "immagini da verificare", da caricare sugli altri siti. */
	public static function export_job_images( int $job_id ): void {
		$images = self::job_images( $job_id );
		self::csv_headers( 'lu3g-immagini-da-verificare-' . self::host( home_url() ) . '-lavoro-' . $job_id );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::put( $out, array( 'sito', 'lavoro', 'allegato_id', 'prodotti', 'url', 'chiave' ) );
		$home = home_url( '/' );
		foreach ( array_chunk( array_keys( $images ), 500 ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $aid ) {
				$url = (string) wp_get_attachment_url( $aid );
				if ( '' === $url ) {
					$url = (string) get_post_meta( $aid, '_wp_attached_file', true );
				}
				self::put( $out, array( $home, $job_id, $aid, implode( ' ', $images[ $aid ] ), $url, self::key( $url ) ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Carica sul lavoro il CSV dell'esito prodotto da un altro sito.
	 * @return array{site: string, rows: int, in_use: int}|WP_Error
	 */
	public static function import_result( int $job_id, string $path, string $name ) {
		global $wpdb;
		$rows = LU3G_RP_Reader::rows( $path, $name );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$head = array_map( 'strtolower', array_map( 'trim', array_map( 'strval', (array) ( $rows[0] ?? array() ) ) ) );
		$col  = array_flip( $head );
		foreach ( array( 'sito_verificato', 'allegato_id', 'esito' ) as $need ) {
			if ( ! isset( $col[ $need ] ) ) {
				return new WP_Error( 'lu3g_rp_result', 'Questo non è un file di esito della verifica: manca la colonna "' . $need . '". Carica il file scaricato da "Verifica immagini" sull\'altro sito.' );
			}
		}
		$site = self::host( (string) ( $rows[1][ $col['sito_verificato'] ] ?? '' ) );
		if ( '' === $site ) {
			return new WP_Error( 'lu3g_rp_result', 'Nel file non c\'è il sito verificato.' );
		}
		if ( self::host( home_url() ) === $site ) {
			return new WP_Error( 'lu3g_rp_result', 'Questo esito è stato prodotto su questo stesso sito: va fatto sugli altri siti che usano il bucket.' );
		}
		if ( isset( $col['sito'] ) && '' !== (string) ( $rows[1][ $col['sito'] ] ?? '' ) && self::host( (string) $rows[1][ $col['sito'] ] ) !== self::host( home_url() ) ) {
			return new WP_Error( 'lu3g_rp_result', 'Questo esito riguarda le immagini di un altro sito (' . self::host( (string) $rows[1][ $col['sito'] ] ) . ').' );
		}
		$table = LU3G_RP_DB::shared();
		$wpdb->delete( $table, array( 'job_id' => $job_id, 'site' => $site ) );
		$n      = 0;
		$in_use = 0;
		$values = array();
		$count  = count( $rows );
		for ( $i = 1; $i < $count; $i++ ) {
			$r   = $rows[ $i ];
			$aid = (int) ( $r[ $col['allegato_id'] ] ?? 0 );
			if ( ! $aid ) {
				continue;
			}
			$used = 'non_usata' === trim( (string) ( $r[ $col['esito'] ] ?? '' ) ) ? 0 : 1; // tutto ciò che non è "non_usata" si tiene
			++$n;
			$in_use  += $used;
			$values[] = $wpdb->prepare(
				'(%d,%s,%d,%d,%s,%s)',
				$job_id,
				$site,
				$aid,
				$used,
				substr( (string) ( isset( $col['corrispondenza'] ) ? ( $r[ $col['corrispondenza'] ] ?? '' ) : '' ), 0, 20 ),
				substr( (string) ( isset( $col['dove'] ) ? ( $r[ $col['dove'] ] ?? '' ) : '' ), 0, 500 )
			);
			if ( count( $values ) >= 500 ) {
				$wpdb->query( "INSERT INTO {$table} (job_id,site,attachment_id,in_use,match_type,detail) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$values = array();
			}
		}
		if ( $values ) {
			$wpdb->query( "INSERT INTO {$table} (job_id,site,attachment_id,in_use,match_type,detail) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$job                       = LU3G_RP_Jobs::get( $job_id );
		$summary                   = $job['summary'];
		$summary['shared'][ $site ] = array(
			'date'   => current_time( 'mysql' ),
			'file'   => $name,
			'rows'   => $n,
			'in_use' => $in_use,
		);
		LU3G_RP_Jobs::update( $job_id, array( 'summary' => $summary ) );
		return array( 'site' => $site, 'rows' => $n, 'in_use' => $in_use );
	}

	/**
	 * Stato della verifica per ogni sito indicato.
	 * @return array<string,array{verified:int,total:int,in_use:int,date:string,file:string}>
	 */
	public static function status( array $job ): array {
		global $wpdb;
		$total  = array_keys( self::job_images( (int) $job['id'] ) );
		$flip   = array_flip( $total );
		$out    = array();
		$table  = LU3G_RP_DB::shared();
		foreach ( self::sites( (string) $job['settings']['shared_sites'] ) as $site ) {
			$done = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE job_id = %d AND site = %s", (int) $job['id'], $site ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$in   = $wpdb->get_col( $wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE job_id = %d AND site = %s AND in_use = 1", (int) $job['id'], $site ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$info = (array) ( $job['summary']['shared'][ $site ] ?? array() );
			$out[ $site ] = array(
				'verified' => count( array_intersect_key( array_flip( array_map( 'intval', (array) $done ) ), $flip ) ),
				'total'    => count( $total ),
				'in_use'   => count( array_intersect_key( array_flip( array_map( 'intval', (array) $in ) ), $flip ) ),
				'date'     => (string) ( $info['date'] ?? '' ),
				'file'     => (string) ( $info['file'] ?? '' ),
			);
		}
		return $out;
	}

	/** Le immagini si possono eliminare? '' se sì, altrimenti il motivo. */
	public static function gate( array $job ): string {
		$s = $job['settings'];
		if ( 'delete' !== $s['mode'] || empty( $s['delete_images'] ) || 'not_shared' === $s['bucket'] ) {
			return '';
		}
		if ( ! self::sites( (string) $s['shared_sites'] ) ) {
			return 'Indica i siti che usano lo stesso bucket S3, oppure conferma che il bucket non è condiviso.';
		}
		foreach ( self::status( $job ) as $site => $st ) {
			if ( $st['verified'] < $st['total'] ) {
				return sprintf( 'Manca la verifica delle immagini su %1$s (%2$d di %3$d verificate).', $site, $st['verified'], $st['total'] );
			}
		}
		return '';
	}

	/** Immagini da tenere perché in uso su un altro sito: allegato => sito. */
	public static function protected_ids( int $job_id ): array {
		global $wpdb;
		$table = LU3G_RP_DB::shared();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, site FROM {$table} WHERE job_id = %d AND in_use = 1", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['attachment_id'] ] = isset( $out[ (int) $r['attachment_id'] ] ) ? $out[ (int) $r['attachment_id'] ] . ', ' . $r['site'] : $r['site'];
		}
		return $out;
	}

	/* ---------------------------------------------------------------- Sull'altro sito: verifica */

	public static function get_check( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LU3G_RP_DB::checks() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return null;
		}
		$row['summary'] = (array) json_decode( (string) $row['summary'], true );
		$row['cursor']  = wp_parse_args( (array) json_decode( (string) $row['scan_pos'], true ), array( 'i' => 0, 'last' => 0 ) );
		return $row;
	}

	public static function checks(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT id, created, file_name, source_site, status, summary FROM ' . LU3G_RP_DB::checks() . ' ORDER BY id DESC LIMIT 30', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function delete_check( int $id ): void {
		global $wpdb;
		$wpdb->delete( LU3G_RP_DB::check_items(), array( 'check_id' => $id ), array( '%d' ) );
		$wpdb->delete( LU3G_RP_DB::checks(), array( 'id' => $id ), array( '%d' ) );
	}

	/** Crea una verifica dal CSV "immagini da verificare" scaricato dall'altro sito. */
	public static function create_check( string $path, string $name ) {
		global $wpdb;
		$rows = LU3G_RP_Reader::rows( $path, $name );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$head = array_map( 'strtolower', array_map( 'trim', array_map( 'strval', (array) ( $rows[0] ?? array() ) ) ) );
		$col  = array_flip( $head );
		if ( ! isset( $col['url'] ) || ! isset( $col['allegato_id'] ) ) {
			return new WP_Error( 'lu3g_rp_check', 'Questo non è un file "immagini da verificare": servono le colonne allegato_id e url. Scaricalo dal lavoro sul sito che elimina i prodotti.' );
		}
		$source = (string) ( isset( $col['sito'] ) ? ( $rows[1][ $col['sito'] ] ?? '' ) : '' );
		if ( '' !== $source && self::host( $source ) === self::host( home_url() ) ) {
			return new WP_Error( 'lu3g_rp_check', 'Questo elenco viene da questo stesso sito: la verifica va fatta sugli altri siti che usano lo stesso bucket.' );
		}
		$now = current_time( 'mysql' );
		$wpdb->insert(
			LU3G_RP_DB::checks(),
			array(
				'created'     => $now,
				'updated'     => $now,
				'file_name'   => $name,
				'source_site' => $source,
				'status'      => 'scanning',
				'summary'     => wp_json_encode( array() ),
				'scan_pos'    => wp_json_encode( array( 'i' => 0, 'last' => 0 ) ),
			)
		);
		$check_id = (int) $wpdb->insert_id;
		$table    = LU3G_RP_DB::check_items();
		$values   = array();
		$n        = 0;
		$count    = count( $rows );
		for ( $i = 1; $i < $count; $i++ ) {
			$r   = $rows[ $i ];
			$url = trim( (string) ( $r[ $col['url'] ] ?? '' ) );
			$aid = (int) ( $r[ $col['allegato_id'] ] ?? 0 );
			if ( '' === $url || ! $aid ) {
				continue;
			}
			$key      = self::key( $url );
			$values[] = $wpdb->prepare( '(%d,%d,%s,%s,%s)', $check_id, $aid, substr( $url, 0, 1000 ), substr( $key, 0, 500 ), substr( self::name( $key ), 0, 190 ) );
			++$n;
			if ( count( $values ) >= 500 ) {
				$wpdb->query( "INSERT INTO {$table} (check_id,attachment_id,url,akey,aname) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$values = array();
			}
		}
		if ( $values ) {
			$wpdb->query( "INSERT INTO {$table} (check_id,attachment_id,url,akey,aname) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $n ) {
			self::delete_check( $check_id );
			return new WP_Error( 'lu3g_rp_check', 'Nel file non ci sono immagini.' );
		}
		// per la barra di avanzamento: ID massimo di ogni tabella
		$max = array();
		foreach ( self::sources() as $k => $src ) {
			$max[ $k ] = (int) $wpdb->get_var( "SELECT MAX({$src['id']}) FROM {$src['table']}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		self::update_check( $check_id, array( 'summary' => array( 'total' => $n, 'max' => $max, 'found' => 0 ) ) );
		return $check_id;
	}

	private static function update_check( int $id, array $fields ): void {
		global $wpdb;
		if ( isset( $fields['cursor'] ) ) {
			$fields['scan_pos'] = wp_json_encode( $fields['cursor'] );
			unset( $fields['cursor'] );
		}
		if ( isset( $fields['summary'] ) && is_array( $fields['summary'] ) ) {
			$fields['summary'] = wp_json_encode( $fields['summary'] );
		}
		$fields['updated'] = current_time( 'mysql' );
		$wpdb->update( LU3G_RP_DB::checks(), $fields, array( 'id' => $id ) );
	}

	/** Dove si cercano gli indirizzi delle immagini. Solo letture. */
	private static function sources(): array {
		global $wpdb;
		$like = function ( string $c ): string {
			return "({$c} LIKE '%.jp%' OR {$c} LIKE '%.png%' OR {$c} LIKE '%.gif%' OR {$c} LIKE '%.webp%' OR {$c} LIKE '%.avif%' OR {$c} LIKE '%.svg%' OR {$c} LIKE '%.bmp%' OR {$c} LIKE '%.tif%' OR {$c} LIKE '%.heic%')";
		};
		$src = array(
			'posts'    => array(
				'label' => 'contenuti',
				'table' => $wpdb->posts,
				'id'    => 'ID',
				'cols'  => 'ID, post_type, post_content, post_excerpt, guid',
				'where' => $like( 'post_content' ) . ' OR ' . $like( 'post_excerpt' ) . ' OR ' . $like( 'guid' ),
				'limit' => 200,
			),
			'postmeta' => array(
				'label' => 'campi dei contenuti',
				'table' => $wpdb->postmeta,
				'id'    => 'meta_id',
				'cols'  => 'meta_id, post_id, meta_key, meta_value',
				'where' => $like( 'meta_value' ),
				'limit' => 300,
			),
			'termmeta' => array(
				'label' => 'campi dei termini',
				'table' => $wpdb->termmeta,
				'id'    => 'meta_id',
				'cols'  => 'meta_id, term_id, meta_key, meta_value',
				'where' => $like( 'meta_value' ),
				'limit' => 500,
			),
			'options'  => array(
				'label' => 'opzioni',
				'table' => $wpdb->options,
				'id'    => 'option_id',
				'cols'  => 'option_id, option_name, option_value',
				'where' => $like( 'option_value' ) . " AND option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%'",
				'limit' => 100,
			),
		);
		$as3 = $wpdb->prefix . 'as3cf_items';
		if ( $as3 === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $as3 ) ) ) ) {
			$src['as3cf'] = array(
				'label' => 'WP Offload Media',
				'table' => $as3,
				'id'    => 'id',
				'cols'  => '*',
				'where' => '1=1',
				'limit' => 1000,
			);
		}
		return $src;
	}

	/** Etichetta leggibile della riga in cui si è trovata l'immagine. */
	private static function where_label( string $source, array $r ): string {
		switch ( $source ) {
			case 'posts':
				return $r['post_type'] . ' #' . $r['ID'];
			case 'postmeta':
				return 'campo ' . $r['meta_key'] . ' di #' . $r['post_id'];
			case 'termmeta':
				return 'campo ' . $r['meta_key'] . ' del termine #' . $r['term_id'];
			case 'options':
				return 'opzione ' . $r['option_name'];
			case 'as3cf':
				return 'WP Offload Media, allegato #' . ( $r['source_id'] ?? '?' );
		}
		return $source;
	}

	/**
	 * Un blocco di verifica, per circa 5 secondi. Riprende dal punto salvato.
	 * @return array{left:int, pct:int, found:int}|array{error:string}
	 */
	public static function scan_batch( int $check_id ): array {
		global $wpdb;
		$check = self::get_check( $check_id );
		if ( ! $check ) {
			return array( 'error' => 'Verifica non trovata.' );
		}
		$sources = self::sources();
		$keys    = array_keys( $sources );
		$cur     = $check['cursor'];
		$start   = microtime( true );

		while ( $cur['i'] < count( $keys ) && microtime( true ) - $start < 5 ) {
			$k   = $keys[ $cur['i'] ];
			$src = $sources[ $k ];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$src['cols']} FROM {$src['table']} WHERE {$src['id']} > %d AND ({$src['where']}) ORDER BY {$src['id']} LIMIT %d", (int) $cur['last'], (int) $src['limit'] ), ARRAY_A );
			if ( $wpdb->last_error ) {
				self::update_check( $check_id, array( 'cursor' => $cur ) );
				return array( 'error' => 'Errore del database durante la verifica (' . $src['label'] . '): ' . $wpdb->last_error );
			}
			if ( ! $rows ) {
				++$cur['i'];
				$cur['last'] = 0;
				continue;
			}
			$found = array();
			foreach ( $rows as $r ) {
				$cur['last'] = (int) $r[ $src['id'] ];
				$text        = implode( "\n", array_map( 'strval', array_values( $r ) ) );
				self::extract( $text, self::where_label( $k, $r ), $found );
			}
			if ( $found ) {
				self::match( $check_id, $found );
			}
		}

		$done  = $cur['i'] >= count( $keys );
		$pct   = 100;
		if ( ! $done ) {
			$max  = (int) ( $check['summary']['max'][ $keys[ $cur['i'] ] ] ?? 0 );
			$frac = $max ? min( 1, $cur['last'] / $max ) : 0;
			$pct  = (int) floor( ( ( $cur['i'] + $frac ) / count( $keys ) ) * 100 );
		}
		$table            = LU3G_RP_DB::check_items();
		$summary          = $check['summary'];
		$summary['found'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE check_id = %d AND found = 1", $check_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fields           = array( 'cursor' => $cur, 'summary' => $summary );
		if ( $done ) {
			$fields['status'] = 'done';
		}
		self::update_check( $check_id, $fields );
		return array(
			'left'  => $done ? 0 : max( 1, 100 - $pct ),
			'pct'   => $pct,
			'found' => $summary['found'],
			'label' => $done ? '' : $sources[ $keys[ $cur['i'] ] ]['label'],
		);
	}

	/** Trova nel testo gli indirizzi e i nomi di file di immagini. $found: chiave => [ nome, dove ] */
	private static function extract( string $text, string $where, array &$found ): void {
		$text = str_replace( '\\/', '/', $text );
		if ( ! preg_match_all( '~[A-Za-z0-9_\-./%@+:\~]+\.(?:' . self::EXT . ')(?![A-Za-z0-9])~i', $text, $m ) ) {
			return;
		}
		foreach ( array_unique( $m[0] ) as $token ) {
			$key = self::key( $token );
			if ( '' === $key || isset( $found[ $key ] ) ) {
				continue;
			}
			$found[ $key ] = array( self::name( $key ), $where );
		}
	}

	/** Segna come trovate le immagini dell'elenco che corrispondono per chiave o per nome di file. */
	private static function match( int $check_id, array $found ): void {
		global $wpdb;
		$table  = LU3G_RP_DB::check_items();
		$byname = array();
		foreach ( $found as $key => $f ) {
			if ( ! isset( $byname[ $f[0] ] ) ) {
				$byname[ $f[0] ] = $f[1];
			}
		}
		$keys  = array_keys( $found );
		$names = array_keys( $byname );
		$hits  = array();
		foreach ( array( 'akey' => $keys, 'aname' => $names ) as $column => $list ) {
			foreach ( array_chunk( $list, 200 ) as $chunk ) {
				$in = implode( ',', array_map( function ( $v ) use ( $wpdb ) {
					return $wpdb->prepare( '%s', (string) $v );
				}, $chunk ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, akey, aname, match_type, where_found FROM {$table} WHERE check_id = %d AND {$column} IN ({$in})", $check_id ), ARRAY_A );
				foreach ( (array) $rows as $r ) {
					$hits[ (int) $r['id'] ] = $r;
				}
			}
		}
		foreach ( $hits as $id => $r ) {
			$exact = isset( $found[ $r['akey'] ] );
			$where = $exact ? $found[ $r['akey'] ][1] : ( $byname[ $r['aname'] ] ?? '' );
			$list  = array_filter( explode( ' | ', (string) $r['where_found'] ) );
			if ( count( $list ) < 3 && ! in_array( $where, $list, true ) ) {
				$list[] = $where;
			}
			$wpdb->update(
				$table,
				array(
					'found'       => 1,
					'match_type'  => ( $exact || 'esatta' === $r['match_type'] ) ? 'esatta' : 'nome_file',
					'where_found' => substr( implode( ' | ', $list ), 0, 500 ),
				),
				array( 'id' => $id )
			);
		}
	}

	/** CSV dell'esito, da caricare sul sito che elimina i prodotti. */
	public static function export_check( int $check_id ): void {
		global $wpdb;
		$check = self::get_check( $check_id );
		if ( ! $check || 'done' !== $check['status'] ) {
			wp_die( 'La verifica non è ancora finita.' );
		}
		self::csv_headers( 'lu3g-esito-verifica-' . self::host( home_url() ) );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::put( $out, array( 'sito_verificato', 'sito', 'allegato_id', 'url', 'esito', 'corrispondenza', 'dove', 'verificato_il' ) );
		$table = LU3G_RP_DB::check_items();
		$home  = home_url( '/' );
		$last  = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE check_id = %d AND id > %d ORDER BY id LIMIT 2000", $check_id, $last ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$last = (int) $r['id'];
				self::put( $out, array( $home, $check['source_site'], $r['attachment_id'], $r['url'], $r['found'] ? 'in_uso' : 'non_usata', $r['match_type'], $r['where_found'], $check['updated'] ) );
			}
		} while ( $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Immagini trovate, per l'anteprima nel pannello. */
	public static function found_sample( int $check_id, int $limit = 50 ): array {
		global $wpdb;
		$table = LU3G_RP_DB::check_items();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, url, match_type, where_found FROM {$table} WHERE check_id = %d AND found = 1 ORDER BY id LIMIT %d", $check_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------------------------------------------------------------- CSV */

	private static function csv_headers( string $name ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '-' . gmdate( 'Ymd-His' ) . '.csv"' );
	}

	private static function put( $out, array $row ): void {
		fputcsv( $out, $row, ',', '"', '\\' );
	}
}
