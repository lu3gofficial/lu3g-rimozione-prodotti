<?php
/**
 * Lavori di rimozione: creazione dal file, anteprima, calcolo dei redirect, esecuzione a blocchi, annullamento.
 *
 * Ogni passo lavora a blocchi (chiamate AJAX ripetute dal pannello), così 10.000 prodotti non mandano in timeout
 * il server e un'interruzione si riprende dal punto in cui si era fermata: lo stato di ogni ID è nel database.
 *
 * Stati di un ID: new → ready | missing | not_product   (anteprima)
 *                 ready → trashed | deleted | error      (esecuzione; trashed → deleted con l'eliminazione definitiva)
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Jobs {

	public static function defaults(): array {
		return array(
			'brand_tax'      => taxonomy_exists( 'pwb-brand' ) ? 'pwb-brand' : ( taxonomy_exists( 'product_brand' ) ? 'product_brand' : '' ),
			'collection_tax' => taxonomy_exists( 'pa_collezione' ) ? 'pa_collezione' : '',
			'redirect_mode'  => 'list',   // gone: tutti 410 · list: 301 solo per gli indirizzi elencati · all: 301 ovunque possibile · file: destinazioni da un file
			'keep_urls'      => '',
			'fallback'       => '',       // vuoto = 410; altrimenti indirizzo per i 301 senza pagina vicina
			'store'          => LU3G_RP_Redirects::rank_math_available() ? 'rankmath' : 'plugin',
			'mode'           => 'trash',  // trash: cestino (reversibile) · delete: eliminazione definitiva
			'delete_images'  => 1,
			'bucket'         => LU3G_RP_Media::offload() ? 'shared' : 'not_shared', // shared: verifica sugli altri siti obbligatoria
			'shared_sites'   => '',
			'batch'          => 20,
		);
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LU3G_RP_DB::jobs() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			return null;
		}
		$row['settings'] = wp_parse_args( (array) json_decode( (string) $row['settings'], true ), self::defaults() );
		$row['summary']  = (array) json_decode( (string) $row['summary'], true );
		return $row;
	}

	public static function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT id, created, file_name, status, summary FROM ' . LU3G_RP_DB::jobs() . ' ORDER BY id DESC LIMIT 50', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function update( int $id, array $fields ): void {
		global $wpdb;
		foreach ( array( 'settings', 'summary' ) as $k ) {
			if ( isset( $fields[ $k ] ) && is_array( $fields[ $k ] ) ) {
				$fields[ $k ] = wp_json_encode( $fields[ $k ] );
			}
		}
		$fields['updated'] = current_time( 'mysql' );
		$wpdb->update( LU3G_RP_DB::jobs(), $fields, array( 'id' => $id ) );
	}

	/** Crea il lavoro con gli ID letti dal file. */
	public static function create( string $file_name, array $ids ): int {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert(
			LU3G_RP_DB::jobs(),
			array(
				'created'   => $now,
				'updated'   => $now,
				'user_id'   => get_current_user_id(),
				'file_name' => $file_name,
				'status'    => 'analyzing',
				'settings'  => wp_json_encode( self::defaults() ),
				'summary'   => wp_json_encode( array( 'total' => count( $ids ) ) ),
			)
		);
		$job_id = (int) $wpdb->insert_id;
		foreach ( array_chunk( $ids, 500, true ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $pid => $row ) {
				$values[] = $wpdb->prepare( '(%d,%d,%d,%s)', $job_id, (int) $row, (int) $pid, 'new' );
			}
			$wpdb->query( 'INSERT INTO ' . LU3G_RP_DB::items() . ' (job_id,row_num,product_id,status) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $job_id;
	}

	public static function delete_job( int $id ): void {
		global $wpdb;
		$wpdb->delete( LU3G_RP_DB::items(), array( 'job_id' => $id ), array( '%d' ) );
		$wpdb->delete( LU3G_RP_DB::shared(), array( 'job_id' => $id ), array( '%d' ) );
		LU3G_RP_Crawl::forget( $id );
		delete_option( self::map_option( $id ) );
		$wpdb->delete( LU3G_RP_DB::jobs(), array( 'id' => $id ), array( '%d' ) );
	}

	public static function counts( int $job_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) n FROM ' . LU3G_RP_DB::items() . ' WHERE job_id = %d GROUP BY status', $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/* ---------------------------------------------------------------- Anteprima */

	/** Legge un blocco di ID: esiste? è un prodotto? indirizzo, brand, collezione, categoria. Non modifica nulla. */
	public static function analyze_batch( int $job_id, int $size = 200 ): array {
		global $wpdb;
		$job = self::get( $job_id );
		$s   = $job['settings'];
		$ids = $wpdb->get_results( $wpdb->prepare( 'SELECT id, product_id FROM ' . LU3G_RP_DB::items() . " WHERE job_id = %d AND status = 'new' LIMIT %d", $job_id, $size ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $ids as $it ) {
			$pid  = (int) $it['product_id'];
			$post = get_post( $pid );
			$data = array();
			if ( ! $post ) {
				$data = array( 'status' => 'missing', 'message' => 'ID non trovato' );
			} elseif ( 'product' !== $post->post_type ) {
				$data = array(
					'status'      => 'not_product',
					'title'       => $post->post_title,
					'post_status' => $post->post_status,
					'message'     => 'Non è un prodotto (tipo: ' . $post->post_type . ')',
				);
			} else {
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
				$brand   = self::first_term( $pid, (string) $s['brand_tax'] );
				$coll    = self::first_term( $pid, (string) $s['collection_tax'] );
				$cat     = self::main_category( $pid );
				$tt      = wp_get_object_terms( $pid, get_object_taxonomies( 'product' ), array( 'fields' => 'tt_ids' ) );
				$data    = array(
					'status'        => 'ready',
					'title'         => $post->post_title,
					'post_status'   => $post->post_status,
					'product_type'  => $product ? $product->get_type() : '',
					'sku'           => $product ? (string) $product->get_sku() : (string) get_post_meta( $pid, '_sku', true ),
					'path'          => LU3G_RP_Redirects::path( self::permalink( $post ) ),
					'brand_id'      => $brand,
					'collection_id' => $coll,
					'category_id'   => $cat,
					'image_ids'     => implode( ',', LU3G_RP_Media::product_images( $pid ) ),
					'term_tt_ids'   => is_wp_error( $tt ) ? '' : implode( ',', array_map( 'intval', $tt ) ),
					'message'       => '',
				);
			}
			$wpdb->update( LU3G_RP_DB::items(), $data, array( 'id' => (int) $it['id'] ) );
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . LU3G_RP_DB::items() . " WHERE job_id = %d AND status = 'new'", $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 0 === $left && 'analyzing' === $job['status'] ) {
			self::compute_redirects( $job_id );
			self::update( $job_id, array( 'status' => 'ready' ) );
		}
		return array(
			'left'   => $left,
			'counts' => self::counts( $job_id ),
		);
	}

	/** Indirizzo pubblico anche per i prodotti in bozza o già nel cestino (che non hanno il permalink "bello"). */
	private static function permalink( WP_Post $post ): string {
		if ( 'publish' === $post->post_status ) {
			return (string) get_permalink( $post );
		}
		$clone              = clone $post;
		$clone->post_status = 'publish';
		$clone->post_name   = preg_replace( '/__trashed(-\d+)?$/', '', (string) $post->post_name );
		if ( '' === $clone->post_name ) {
			$clone->post_name = sanitize_title( $post->post_title );
		}
		return (string) get_permalink( $clone );
	}

	private static function first_term( int $pid, string $tax ): int {
		if ( '' === $tax || ! taxonomy_exists( $tax ) ) {
			return 0;
		}
		$terms = wp_get_object_terms( $pid, $tax, array( 'fields' => 'ids' ) );
		return ( ! is_wp_error( $terms ) && $terms ) ? (int) $terms[0] : 0;
	}

	/** Categoria principale: quella scelta in Rank Math, altrimenti la più specifica, esclusa "Senza categoria". */
	private static function main_category( int $pid ): int {
		$primary = (int) get_post_meta( $pid, 'rank_math_primary_product_cat', true );
		if ( $primary && has_term( $primary, 'product_cat', $pid ) ) {
			return $primary;
		}
		$terms = wp_get_object_terms( $pid, 'product_cat' );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return 0;
		}
		$default = (int) get_option( 'default_product_cat' );
		$best    = 0;
		$depth   = -1;
		foreach ( $terms as $t ) {
			if ( (int) $t->term_id === $default ) {
				continue;
			}
			$d = count( get_ancestors( $t->term_id, 'product_cat', 'taxonomy' ) );
			if ( $d > $depth ) {
				$depth = $d;
				$best  = (int) $t->term_id;
			}
		}
		return $best;
	}

	/* ---------------------------------------------------------------- Redirect */

	/**
	 * Prodotti pubblicati che restano nel termine dopo la rimozione (esclusi quelli del lavoro).
	 * @return array<int,int> term_id => prodotti rimanenti
	 */
	private static function remaining( int $job_id, string $column, string $tax ): array {
		global $wpdb;
		$items = LU3G_RP_DB::items();
		$terms = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$items} WHERE job_id = %d AND {$column} > 0 AND status IN ('ready','trashed','deleted','error')", $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $terms as $term_id ) {
			$term = get_term( (int) $term_id, $tax );
			if ( ! $term || is_wp_error( $term ) ) {
				$out[ (int) $term_id ] = 0;
				continue;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ (int) $term_id ] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT tr.object_id) FROM {$wpdb->term_relationships} tr
					JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product' AND p.post_status = 'publish'
					LEFT JOIN {$items} i ON i.product_id = p.ID AND i.job_id = %d AND i.status IN ('ready','trashed','deleted','error')
					WHERE tr.term_taxonomy_id = %d AND i.id IS NULL",
					$job_id,
					(int) $term->term_taxonomy_id
				)
			);
			// phpcs:enable
		}
		return $out;
	}

	private static function term_url( int $term_id, string $tax ): string {
		if ( ! $term_id || '' === $tax || ! taxonomy_exists( $tax ) || ! is_taxonomy_viewable( $tax ) ) {
			return '';
		}
		$link = get_term_link( $term_id, $tax );
		return is_wp_error( $link ) ? '' : (string) $link;
	}

	/**
	 * Calcola il redirect di ogni prodotto secondo le impostazioni del lavoro e prepara il riepilogo
	 * (brand e collezioni che restano senza prodotti). Si può ripetere quando cambiano le impostazioni.
	 */
	/** Opzione con le destinazioni caricate da file (vecchio percorso → nuovo indirizzo). */
	public static function map_option( int $job_id ): string {
		return 'lu3g_rp_map_' . $job_id;
	}

	/**
	 * Legge le righe di un file di redirect: colonna A indirizzo del prodotto, colonna B destinazione.
	 * @return array{rows:int, saved:int, bad:int, bad_sample:array}
	 */
	public static function import_map( int $job_id, array $rows, string $file_name ): array {
		$map  = array();
		$bad  = array();
		$n    = 0;
		foreach ( $rows as $i => $r ) {
			$from = trim( (string) ( $r[0] ?? '' ) );
			$to   = trim( (string) ( $r[1] ?? '' ) );
			if ( '' === $from && '' === $to ) {
				continue;
			}
			// intestazione (prima riga senza indirizzi)
			if ( 0 === $i && ! preg_match( '#^(https?://|/)#i', $from ) ) {
				continue;
			}
			++$n;
			$path = strtolower( LU3G_RP_Redirects::path( $from ) );
			if ( '' !== $to && 0 === strpos( $to, '/' ) ) {
				$to = home_url( $to );
			}
			if ( '' === $path || ! preg_match( '#^https?://#i', $to ) || ! wp_http_validate_url( $to ) && ! preg_match( '#^https?://[^/\s]+#i', $to ) ) {
				if ( count( $bad ) < 5 ) {
					$bad[] = 'riga ' . ( $i + 1 ) . ': ' . $from . ( '' !== $to ? ' → ' . $to : ' (destinazione vuota)' );
				}
				continue;
			}
			$map[ $path ] = esc_url_raw( $to );
		}
		update_option( self::map_option( $job_id ), $map, false );
		$job                  = self::get( $job_id );
		$summary              = $job['summary'];
		$summary['map_file']  = $file_name;
		$summary['map_rows']  = $n;
		$summary['map_saved'] = count( $map );
		$summary['map_bad']   = $n - count( $map );
		$summary['map_bad_sample'] = $bad;
		self::update( $job_id, array( 'summary' => $summary ) );
		return array( 'rows' => $n, 'saved' => count( $map ), 'bad' => $n - count( $map ), 'bad_sample' => $bad );
	}

	public static function compute_redirects( int $job_id ): void {
		global $wpdb;
		$job   = self::get( $job_id );
		$s     = $job['settings'];
		$items = LU3G_RP_DB::items();

		$left = array(
			'brand'      => self::remaining( $job_id, 'brand_id', (string) $s['brand_tax'] ),
			'collection' => self::remaining( $job_id, 'collection_id', (string) $s['collection_tax'] ),
			'category'   => self::remaining( $job_id, 'category_id', 'product_cat' ),
		);

		$keep = array();
		foreach ( preg_split( '/[\r\n,;\s]+/', (string) $s['keep_urls'] ) as $u ) {
			$p = LU3G_RP_Redirects::path( trim( $u ) );
			if ( '' !== $p ) {
				$keep[ strtolower( $p ) ] = true;
			}
		}

		$urls = array();
		$url  = function ( string $kind, int $term_id, string $tax ) use ( &$urls, $left ) {
			if ( ! $term_id || empty( $left[ $kind ][ $term_id ] ) ) {
				return '';
			}
			$key = $kind . $term_id;
			if ( ! isset( $urls[ $key ] ) ) {
				$urls[ $key ] = self::term_url( $term_id, $tax );
			}
			return $urls[ $key ];
		};

		// destinazioni da file: si controlla che non rimandino a un prodotto che viene rimosso
		$file    = 'file' === $s['redirect_mode'];
		$map     = $file ? (array) get_option( self::map_option( $job_id ), array() ) : array();
		$removed = array();
		if ( $file ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT LOWER(path) FROM {$items} WHERE job_id = %d AND status IN ('ready','trashed','deleted') AND path <> ''", $job_id ) ) as $p ) {
				$removed[ $p ] = true;
			}
		}
		$mstat = array( 'matched' => 0, 'missing' => 0, 'missing_sample' => array(), 'chain' => 0, 'chain_sample' => array(), 'targets' => array() );

		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, path, brand_id, collection_id, category_id FROM {$items} WHERE job_id = %d AND status = 'ready' AND id > %d ORDER BY id LIMIT 1000", $job_id, $last ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$last  = (int) $r['id'];
				$use   = 'all' === $s['redirect_mode'] || ( 'list' === $s['redirect_mode'] && isset( $keep[ strtolower( $r['path'] ) ] ) );
				$code  = 410;
				$to    = '';
				if ( $file ) {
					$k = strtolower( (string) $r['path'] );
					if ( isset( $map[ $k ] ) ) {
						$to = $map[ $k ];
						if ( isset( $removed[ strtolower( LU3G_RP_Redirects::path( $to ) ) ] ) ) {
							++$mstat['chain'];
							if ( count( $mstat['chain_sample'] ) < 5 ) {
								$mstat['chain_sample'][] = '/' . $r['path'] . '/ → ' . $to;
							}
							$to = ''; // rimanderebbe a un prodotto rimosso: 410
						} else {
							++$mstat['matched'];
							$mstat['targets'][ $to ] = ( $mstat['targets'][ $to ] ?? 0 ) + 1;
						}
					} else {
						++$mstat['missing'];
						if ( count( $mstat['missing_sample'] ) < 5 ) {
							$mstat['missing_sample'][] = home_url( '/' . $r['path'] . '/' );
						}
					}
					if ( '' === $to && '' !== trim( (string) $s['fallback'] ) ) {
						$to = esc_url_raw( trim( (string) $s['fallback'] ) );
					}
					$code = '' === $to ? 410 : 301;
				} elseif ( $use ) {
					$to = $url( 'collection', (int) $r['collection_id'], (string) $s['collection_tax'] );
					if ( '' === $to ) {
						$to = $url( 'brand', (int) $r['brand_id'], (string) $s['brand_tax'] );
					}
					if ( '' === $to ) {
						$to = $url( 'category', (int) $r['category_id'], 'product_cat' );
					}
					if ( '' === $to && '' !== trim( (string) $s['fallback'] ) ) {
						$to = esc_url_raw( trim( (string) $s['fallback'] ) );
					}
					$code = '' === $to ? 410 : 301;
				}
				$wpdb->update( $items, array( 'redirect_code' => $code, 'redirect_to' => $to ), array( 'id' => $last ) );
			}
		} while ( $rows );

		// riepilogo
		$summary          = $job['summary'];
		$summary['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d", $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$summary['codes'] = array(
			'301' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND status = 'ready' AND redirect_code = 301", $job_id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'410' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND status = 'ready' AND redirect_code = 410", $job_id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$summary['keep_matched'] = 0;
		if ( $keep ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$paths = $wpdb->get_col( $wpdb->prepare( "SELECT LOWER(path) FROM {$items} WHERE job_id = %d AND status = 'ready'", $job_id ) );
			$summary['keep_matched'] = count( array_intersect_key( $keep, array_flip( (array) $paths ) ) );
			$summary['keep_total']   = count( $keep );
		}
		$summary['empty'] = array();
		foreach ( array( 'brand' => (string) $s['brand_tax'], 'collection' => (string) $s['collection_tax'] ) as $kind => $tax ) {
			$list = array();
			foreach ( $left[ $kind ] as $term_id => $n ) {
				if ( $n > 0 ) {
					continue;
				}
				$term = get_term( $term_id, $tax );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$col    = 'brand' === $kind ? 'brand_id' : 'collection_id';
				$list[] = array(
					'name'    => html_entity_decode( $term->name, ENT_QUOTES ),
					'url'     => self::term_url( $term_id, $tax ),
					'removed' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND {$col} = %d", $job_id, $term_id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
			}
			usort( $list, function ( $a, $b ) {
				return $b['removed'] <=> $a['removed'];
			} );
			$summary['empty'][ $kind ] = $list;
		}
		if ( $file ) {
			// destinazioni che resteranno senza prodotti (brand o collezioni svuotati da questo lavoro)
			$empty_urls = array();
			foreach ( $summary['empty'] as $list ) {
				foreach ( $list as $e ) {
					$empty_urls[ untrailingslashit( strtolower( $e['url'] ) ) ] = $e['name'];
				}
			}
			$to_empty = array();
			foreach ( $mstat['targets'] as $t => $n ) {
				$k = untrailingslashit( strtolower( $t ) );
				if ( isset( $empty_urls[ $k ] ) ) {
					$to_empty[] = array( 'name' => $empty_urls[ $k ], 'url' => $t, 'n' => $n );
				}
			}
			usort( $to_empty, function ( $a, $b ) {
				return $b['n'] <=> $a['n'];
			} );
			unset( $mstat['targets'] );
			$mstat['unused']   = max( 0, count( $map ) - $mstat['matched'] - $mstat['chain'] );
			$mstat['to_empty'] = $to_empty;
			$summary['map']    = $mstat;
		} else {
			unset( $summary['map'] );
		}
		$summary['images'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND status = 'ready' AND image_ids <> ''", $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::update( $job_id, array( 'summary' => $summary ) );
	}

	/* ---------------------------------------------------------------- Esecuzione */

	/**
	 * Esegue un blocco: redirect, poi cestino o eliminazione definitiva, poi immagini non più usate.
	 * Se il redirect non si salva, il prodotto NON viene toccato (stato "error").
	 */
	public static function run_batch( int $job_id ): array {
		global $wpdb;
		$job   = self::get( $job_id );
		$s     = $job['settings'];
		$items = LU3G_RP_DB::items();
		$mode  = 'delete' === $s['mode'] ? 'delete' : 'trash';
		$from  = 'delete' === $mode ? "'ready','trashed'" : "'ready'";
		$size  = max( 1, min( 200, (int) $s['batch'] ) );

		if ( ! function_exists( 'wc_get_product' ) ) {
			return array( 'error' => 'WooCommerce non è attivo.' );
		}
		if ( 'rankmath' === $s['store'] && ! LU3G_RP_Redirects::rank_math_available() ) {
			return array( 'error' => 'Il modulo Redirezioni di Rank Math non è attivo: attivalo o scegli "redirect gestiti dal plugin".' );
		}

		$with_images = 'delete' === $mode && ! empty( $s['delete_images'] );
		if ( $with_images ) {
			$gate = LU3G_RP_Shared::gate( $job );
			if ( '' !== $gate ) {
				return array( 'error' => $gate );
			}
		}
		$protected = $with_images ? LU3G_RP_Shared::protected_ids( $job_id ) : array();

		self::update( $job_id, array( 'status' => 'running' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$items} WHERE job_id = %d AND status IN ({$from}) ORDER BY id LIMIT %d", $job_id, $size ), ARRAY_A );

		wp_defer_term_counting( true );
		$log = array();
		foreach ( (array) $rows as $r ) {
			$pid  = (int) $r['product_id'];
			$data = array(
				'done_at' => current_time( 'mysql' ),
				'message' => '',
			);
			try {
				$product = wc_get_product( $pid );
				if ( ! $product ) {
					$data += array( 'status' => 'missing', 'message' => 'Prodotto non più presente' );
					$wpdb->update( $items, $data, array( 'id' => (int) $r['id'] ) );
					continue;
				}

				// 1) redirect, prima di toccare il prodotto
				if ( 'none' !== $s['store'] && (int) $r['redirect_code'] && '' === (string) $r['redirect_ref'] ) {
					$ref = LU3G_RP_Redirects::add( (string) $r['path'], (int) $r['redirect_code'], (string) $r['redirect_to'], (string) $s['store'], $job_id );
					if ( is_wp_error( $ref ) ) {
						$data += array( 'status' => 'error', 'message' => $ref->get_error_message() );
						$wpdb->update( $items, $data, array( 'id' => (int) $r['id'] ) );
						$log[] = '#' . $pid . ' ' . $ref->get_error_message();
						continue;
					}
					$data['redirect_ref'] = $ref;
					$wpdb->update( $items, array( 'redirect_ref' => $ref ), array( 'id' => (int) $r['id'] ) );
				}

				$images   = LU3G_RP_Media::product_images( $pid );
				$children = $product->get_children();
				$exclude  = array_merge( array( $pid ), array_map( 'intval', (array) $children ) );

				// 2) prodotto (le funzioni di WooCommerce puliscono meta, termini, tabelle di ricerca e varianti)
				if ( 'trash' === $mode ) {
					$ok             = $product->delete( false );
					$data['status'] = $ok ? 'trashed' : 'error';
				} else {
					$ok             = $product->delete( true );
					$data['status'] = $ok ? 'deleted' : 'error';
				}
				if ( ! $ok ) {
					$data['message'] = 'WooCommerce non ha eliminato il prodotto';
				}

				// 3) immagini, solo con l'eliminazione definitiva
				if ( $ok && $with_images && $images ) {
					$res                    = LU3G_RP_Media::delete_unused( $images, $exclude, $protected );
					$data['images_deleted'] = wp_json_encode( $res['deleted'] );
					if ( $res['kept'] ) {
						$data['message'] = 'Immagini tenute perché usate altrove: ' . implode( ', ', array_keys( $res['kept'] ) );
					}
					if ( $res['shared'] ) {
						$parts = array();
						foreach ( $res['shared'] as $aid => $site ) {
							$parts[] = $aid . ' (' . $site . ')';
						}
						$data['message'] = trim( $data['message'] . ' Immagini tenute perché usate su altri siti: ' . implode( ', ', $parts ) );
					}
				}
			} catch ( \Throwable $e ) {
				$data['status']  = 'error';
				$data['message'] = $e->getMessage();
			}
			$wpdb->update( $items, $data, array( 'id' => (int) $r['id'] ) );
			if ( 'error' === $data['status'] ) {
				$log[] = '#' . $pid . ' ' . $data['message'];
			}
		}
		wp_defer_term_counting( false );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND status IN ({$from})", $job_id ) );
		if ( 0 === $left ) {
			self::finish( $job_id, $mode );
		}
		return array(
			'left'   => $left,
			'counts' => self::counts( $job_id ),
			'log'    => $log,
		);
	}

	/** Fine lavoro: contatori dei termini e cache di WooCommerce. */
	private static function finish( int $job_id, string $mode ): void {
		if ( function_exists( 'wc_recount_all_terms' ) ) {
			wc_recount_all_terms();
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients();
		}
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'products' );
		}
		self::update( $job_id, array( 'status' => 'trash' === $mode ? 'trashed' : 'done' ) );
		/** Dopo un lavoro completato (per reindicizzare ricerche esterne, svuotare cache, …). */
		do_action( 'lu3g_rp_job_finished', $job_id, $mode );
	}

	/** Annulla un lavoro messo nel cestino: ripristina i prodotti con lo stato di prima e toglie i redirect creati. */
	public static function undo_batch( int $job_id, int $size = 50 ): array {
		global $wpdb;
		$items = LU3G_RP_DB::items();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, product_id, redirect_ref FROM {$items} WHERE job_id = %d AND (status = 'trashed' OR (status = 'error' AND redirect_ref LIKE %s)) LIMIT %d", $job_id, '%:%', $size ), ARRAY_A );
		$keep_status = function ( $new, $id, $previous ) {
			return $previous ? $previous : $new;
		};
		add_filter( 'wp_untrash_post_status', $keep_status, 10, 3 );
		foreach ( (array) $rows as $r ) {
			if ( 'trash' === get_post_status( (int) $r['product_id'] ) ) {
				wp_untrash_post( (int) $r['product_id'] );
			}
			if ( $r['redirect_ref'] && 'exists' !== $r['redirect_ref'] ) {
				LU3G_RP_Redirects::remove( (string) $r['redirect_ref'] );
			}
			$wpdb->update( $items, array( 'status' => 'ready', 'redirect_ref' => '', 'message' => 'Ripristinato', 'done_at' => null ), array( 'id' => (int) $r['id'] ) );
		}
		remove_filter( 'wp_untrash_post_status', $keep_status, 10 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND (status = 'trashed' OR (status = 'error' AND redirect_ref LIKE %s))", $job_id, '%:%' ) );
		if ( 0 === $left ) {
			if ( function_exists( 'wc_recount_all_terms' ) ) {
				wc_recount_all_terms();
			}
			self::update( $job_id, array( 'status' => 'ready' ) );
		}
		return array(
			'left'   => $left,
			'counts' => self::counts( $job_id ),
		);
	}

	/* ---------------------------------------------------------------- Export */

	public static function export_csv( int $job_id, string $kind ): void {
		global $wpdb;
		$job = self::get( $job_id );
		if ( ! $job ) {
			wp_die( 'Lavoro non trovato' );
		}
		$s     = $job['settings'];
		$items = LU3G_RP_DB::items();
		$name  = 'redirect' === $kind ? 'redirect' : ( 'images' === $kind ? 'immagini-eliminate' : 'elenco-prodotti' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="lavoro-' . $job_id . '-' . $name . '-' . wp_date( 'Ymd-Hi' ) . '.csv"' );
		$sep = 'redirect' === $kind ? ',' : ';'; // punto e virgola: Excel in italiano apre le colonne già separate
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM per Excel

		if ( 'redirect' === $kind ) {
			fputcsv( $out, array( 'origine', 'destinazione', 'codice' ), ',', '"', '\\' );
		} elseif ( 'images' === $kind ) {
			fputcsv( $out, array( 'ID prodotto', 'ID immagine', 'File eliminato' ), $sep, '"', '\\' );
		} else {
			fputcsv( $out, array( 'ID', 'Riga del tuo file', 'Esito', 'Cosa succede al prodotto', 'Stato sul sito', 'Visibile oggi', 'Titolo', 'SKU', 'Indirizzo del prodotto', 'Dopo la rimozione l\'indirizzo', 'Rimanda a', 'Brand', 'Collezione', 'Categoria', 'Numero immagini', 'ID immagini', 'Note' ), $sep, '"', '\\' );
		}
		$esito = array(
			'new'         => array( 'Anteprima non finita', 'Ancora da analizzare' ),
			'ready'       => array( 'Da rimuovere', 'Verrà rimosso' ),
			'not_product' => array( 'Escluso', 'Non viene toccato: non è un prodotto' ),
			'missing'     => array( 'Escluso', 'Non viene toccato: ID non presente sul sito' ),
			'trashed'     => array( 'Nel cestino', 'Spostato nel cestino (si può ripristinare)' ),
			'deleted'     => array( 'Eliminato', 'Eliminato definitivamente' ),
			'error'       => array( 'Errore', 'Non toccato per un errore (vedi note)' ),
		);
		$visib = array(
			'publish' => array( 'Pubblicato', 'Sì' ),
			'draft'   => array( 'Bozza', 'No' ),
			'pending' => array( 'In attesa di revisione', 'No' ),
			'private' => array( 'Privato', 'No' ),
			'future'  => array( 'Programmato', 'No' ),
			'trash'   => array( 'Nel cestino', 'No' ),
		);

		$names = array();
		$tname = function ( int $id, string $tax ) use ( &$names ) {
			if ( ! $id || '' === $tax ) {
				return '';
			}
			if ( ! isset( $names[ $tax . $id ] ) ) {
				$t                    = get_term( $id, $tax );
				$names[ $tax . $id ] = ( $t && ! is_wp_error( $t ) ) ? html_entity_decode( $t->name, ENT_QUOTES ) : '#' . $id;
			}
			return $names[ $tax . $id ];
		};

		$turls = array();
		$last  = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$items} WHERE job_id = %d AND id > %d ORDER BY id LIMIT 1000", $job_id, $last ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$last = (int) $r['id'];
				if ( 'redirect' === $kind ) {
					if ( (int) $r['redirect_code'] && '' !== $r['path'] && in_array( $r['status'], array( 'ready', 'trashed', 'deleted' ), true ) ) {
						fputcsv( $out, array( '/' . $r['path'] . '/', $r['redirect_to'], $r['redirect_code'] ), ',', '"', '\\' );
					}
				} elseif ( 'images' === $kind ) {
					foreach ( (array) json_decode( (string) $r['images_deleted'], true ) as $aid => $file ) {
						fputcsv( $out, array( $r['product_id'], $aid, $file ), $sep, '"', '\\' );
					}
				} else {
					$st      = (string) $r['status'];
					$e       = $esito[ $st ] ?? array( $st, '' );
					$v       = $visib[ (string) $r['post_status'] ] ?? array( (string) $r['post_status'], '' );
					$touched = in_array( $st, array( 'ready', 'trashed', 'deleted', 'error' ), true );
					$code    = (int) $r['redirect_code'];
					$after   = '';
					if ( $touched && '' !== $r['path'] ) {
						if ( 301 === $code ) {
							$after = 'file' === $s['redirect_mode'] ? '301: rimanda alla pagina indicata nel file' : '301: rimanda a una pagina sostitutiva';
							foreach ( array( array( 'collezione', (int) $r['collection_id'], (string) $s['collection_tax'] ), array( 'brand', (int) $r['brand_id'], (string) $s['brand_tax'] ), array( 'categoria', (int) $r['category_id'], 'product_cat' ) ) as $t ) {
								if ( $t[1] && '' !== $t[2] ) {
									$k = $t[2] . ':' . $t[1];
									if ( ! isset( $turls[ $k ] ) ) {
										$turls[ $k ] = self::term_url( $t[1], $t[2] );
									}
									if ( $turls[ $k ] === $r['redirect_to'] ) {
										$after = '301: rimanda alla ' . ( 'brand' === $t[0] ? 'pagina del brand' : $t[0] ) . ' ' . $tname( $t[1], $t[2] );
										break;
									}
								}
							}
						} elseif ( 410 === $code ) {
							$after = 'publish' === $r['post_status'] ? '410: pagina rimossa, Google la toglie dai risultati' : '410: pagina rimossa (oggi non è visibile)';
						} else {
							$after = 'Nessun redirect: pagina non trovata (404)';
						}
					}
					$imgs = array_filter( explode( ',', (string) $r['image_ids'] ) );
					$note = (string) $r['message'];
					if ( 'not_product' === $st && 'product_variation' === $r['product_type'] ) {
						$note = 'È una variante di un altro prodotto';
					}
					fputcsv(
						$out,
						array(
							$r['product_id'],
							$r['row_num'],
							$e[0],
							$e[1],
							$v[0],
							$v[1],
							html_entity_decode( (string) $r['title'], ENT_QUOTES ),
							$r['sku'],
							$touched && $r['path'] ? home_url( '/' . $r['path'] . '/' ) : '',
							$after,
							301 === $code ? $r['redirect_to'] : '',
							$tname( (int) $r['brand_id'], (string) $s['brand_tax'] ),
							$tname( (int) $r['collection_id'], (string) $s['collection_tax'] ),
							$tname( (int) $r['category_id'], 'product_cat' ),
							$touched ? count( $imgs ) : '',
							implode( ', ', $imgs ),
							$note,
						),
						$sep,
						'"',
						'\\'
					);
				}
			}
		} while ( $rows );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
