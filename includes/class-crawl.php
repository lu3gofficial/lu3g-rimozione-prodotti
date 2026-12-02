<?php
/**
 * Controllo pubblico delle immagini sugli altri siti che usano lo stesso bucket.
 *
 * Il sito che elimina legge i contenuti pubblici dell'altro sito. Prima prova l'API pubblica di WordPress (la stessa
 * che usano temi e app, senza accesso): contenuti di ogni tipo, libreria media, descrizioni dei termini e commenti,
 * 50-100 per richiesta; poi apre la home e una pagina di esempio per tipo, con i fogli di stile, per vedere i modelli
 * del tema. Se l'API è chiusa, parte da robots.txt e dalle sitemap (Rank Math, Yoast, WordPress) e apre ogni pagina.
 * Cerca indirizzi e nomi di file delle immagini del lavoro. Sull'altro sito non serve installare niente né
 * dare password. Non vede bozze, pagine private, opzioni non pubblicate e file che nessuna pagina carica.
 *
 * Si contattano solo i domini indicati nel lavoro (e il loro www), solo indirizzi pubblici (wp_http_validate_url).
 * Lo stato del controllo resta in un'opzione per lavoro e sito, così il pannello lo fa avanzare a blocchi.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Crawl {

	const MAX_URLS   = 30000; // indirizzi al massimo per sito
	const MAX_LINKS  = 5000;  // pagine al massimo seguendo i link, se il sito non ha sitemap
	const PARALLEL   = 8;
	const BUDGET     = 7;     // secondi per passo
	const MAX_BODY   = 20971520;
	const USER_AGENT = 'LU3G Rimozione Prodotti (controllo immagini)';

	private static function option( int $job_id, string $site ): string {
		return 'lu3g_rp_crawl_' . $job_id . '_' . md5( $site );
	}

	/** Controllo interrotto da riprendere: lette, totale, immagini in uso, ultimo passo. */
	public static function progress( int $job_id, string $site ): ?array {
		$state = get_option( self::option( $job_id, $site ) );
		if ( ! is_array( $state ) || empty( $state['base'] ) ) {
			return null;
		}
		return array(
			'pos'     => (int) $state['pos'],
			'total'   => count( $state['queue'] ),
			'found'   => count( $state['found'] ),
			'updated' => (int) ( $state['updated'] ?? 0 ),
		);
	}

	/** Toglie i controlli lasciati a metà di un lavoro. */
	public static function forget( int $job_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'lu3g_rp_crawl_' . $job_id . '_' ) . '%' ) );
	}

	/** Lo stesso sito (con o senza www)? */
	private static function same_site( string $url, string $site ): bool {
		return LU3G_RP_Shared::host( $url ) === $site;
	}

	/** Indirizzo assoluto a partire da quello della pagina. */
	private static function absolute( string $href, string $base ): string {
		$href = trim( html_entity_decode( $href, ENT_QUOTES ) );
		if ( '' === $href || preg_match( '#^(mailto|tel|javascript|data):#i', $href ) ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $href ) ) {
			$url = $href;
		} elseif ( 0 === strpos( $href, '//' ) ) {
			$url = (string) wp_parse_url( $base, PHP_URL_SCHEME ) . ':' . $href;
		} else {
			$p    = wp_parse_url( $base );
			$root = $p['scheme'] . '://' . $p['host'] . ( empty( $p['port'] ) ? '' : ':' . $p['port'] );
			if ( 0 === strpos( $href, '/' ) ) {
				$url = $root . $href;
			} else {
				$dir = preg_replace( '#/[^/]*$#', '/', (string) ( $p['path'] ?? '/' ) );
				$url = $root . $dir . $href;
			}
		}
		return (string) preg_replace( '/#.*$/', '', $url );
	}

	/** Indirizzi usabili: pubblici e sullo stesso sito. */
	private static function allowed( string $url, string $site ): bool {
		return '' !== $url && self::same_site( $url, $site ) && false !== wp_http_validate_url( $url );
	}

	/** Prepara il controllo: indice delle immagini del lavoro e prime pagine da leggere. @return array|WP_Error */
	private static function init_state( array $job, string $site, string $mode ) {
		// l'indice delle immagini si prepara a blocchi nei passi successivi (con migliaia di prodotti sono decine di migliaia)
		$all = array_map( 'intval', array_keys( LU3G_RP_Shared::job_images( (int) $job['id'] ) ) );
		if ( ! $all ) {
			return new WP_Error( 'lu3g_rp_crawl', 'Il lavoro non ha immagini da controllare.' );
		}

		// indirizzo di partenza: https, con o senza www (http solo se https non risponde)
		$base = '';
		$last = '';
		foreach ( array( 'https', 'http' ) as $scheme ) {
			foreach ( array( $site, 'www.' . $site ) as $host ) {
				$try = $scheme . '://' . $host . '/';
				if ( false === wp_http_validate_url( $try ) ) {
					$last = 'indirizzo non pubblico';
					continue;
				}
				$res = wp_safe_remote_get( $try, array( 'timeout' => 12, 'redirection' => 3, 'user-agent' => self::USER_AGENT ) );
				if ( is_wp_error( $res ) ) {
					$last = $res->get_error_message();
					continue;
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				if ( $code >= 200 && $code < 400 ) {
					$base = $try;
					break 2;
				}
				$last = 'codice ' . $code;
			}
		}
		if ( '' === $base ) {
			return new WP_Error( 'lu3g_rp_crawl', 'Il sito ' . $site . ' non risponde (' . $last . '). Controlla di averlo scritto bene.' );
		}
		if ( LU3G_RP_Shared::host( $base ) === LU3G_RP_Shared::host( home_url() ) ) {
			return new WP_Error( 'lu3g_rp_crawl', 'Il sito indicato è questo stesso sito.' );
		}

		$state = array(
			'base'   => $base,
			'keys'   => array(),
			'names'  => array(),
			'all'    => $all,
			'idx'    => 0, // immagini già messe nell'indice
			'queue'  => array(),
			'seen'   => array(),
			'pos'    => 0,
			'found'  => array(),
			'pages'  => 0,
			'smaps'  => 0, // pagine trovate nelle sitemap
			'links'  => false,
			'failed' => 0,
			'rest'   => false,
			'items'  => 0, // contenuti letti dall'API
		);
		if ( 'pagine' === $mode ) {
			self::fallback( $state, $site );
		} else {
			self::enqueue( $state, self::rest_url( $base, '/wp/v2/types' ), 'types', $site );
		}
		self::enqueue( $state, $base, 'page', $site );
		return $state;
	}

	/** Aggiunge all'indice un blocco di immagini del lavoro (indirizzo e nome del file). */
	private static function index_chunk( array &$state, int $size = 500 ): void {
		$chunk = array_slice( $state['all'], (int) $state['idx'], $size );
		if ( ! $chunk ) {
			return;
		}
		_prime_post_caches( $chunk, false, true );
		foreach ( $chunk as $aid ) {
			$url = (string) wp_get_attachment_url( $aid );
			if ( '' === $url ) {
				$url = (string) get_post_meta( $aid, '_wp_attached_file', true );
			}
			if ( '' === $url ) {
				continue;
			}
			$k                                     = LU3G_RP_Shared::key( $url );
			$state['keys'][ $k ][]                 = (int) $aid;
			$state['names'][ LU3G_RP_Shared::name( $k ) ][] = (int) $aid;
		}
		$state['idx'] = (int) $state['idx'] + count( $chunk );
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime(); // solo la memoria di questa richiesta, non la cache persistente
		}
	}

	/** Indirizzo dell'API pubblica (rest_route funziona anche senza permalink). */
	private static function rest_url( string $base, string $route, array $args = array() ): string {
		return add_query_arg( $args, $base . '?rest_route=' . $route );
	}

	/** Senza API: sitemap e pagine una per una. */
	private static function fallback( array &$state, string $site ): void {
		self::enqueue( $state, $state['base'] . 'robots.txt', 'robots', $site );
		foreach ( array( 'sitemap_index.xml', 'wp-sitemap.xml', 'sitemap.xml' ) as $s ) {
			self::enqueue( $state, $state['base'] . $s, 'sitemap', $site );
		}
	}

	/** Prima pagina di un elenco dell'API. */
	private static function rest_list( array &$state, string $site, string $route, string $fields, int $per_page ): void {
		self::enqueue( $state, self::rest_url( $state['base'], $route, array( 'per_page' => $per_page, 'page' => 1, '_fields' => $fields ) ), 'rest', $site );
	}

	private static function handle_rest( array &$state, string $site, string $url, string $type, string $body, int $total_pages ): void {
		$data = json_decode( $body, true );
		if ( 'types' === $type ) {
			if ( ! is_array( $data ) || ! $data || isset( $data['code'] ) ) {
				self::fallback( $state, $site );
				return;
			}
			$state['rest'] = true;
			$skip          = array( 'attachment', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'elementor_library', 'jet-engine', 'jet-theme-core' );
			foreach ( $data as $slug => $t ) {
				if ( in_array( $slug, $skip, true ) || empty( $t['rest_base'] ) ) {
					continue;
				}
				$ns = ! empty( $t['rest_namespace'] ) ? $t['rest_namespace'] : 'wp/v2';
				self::rest_list( $state, $site, '/' . $ns . '/' . $t['rest_base'], 'id,link,content,excerpt', 50 );
			}
			self::rest_list( $state, $site, '/wp/v2/media', 'id,link,source_url', 100 );
			self::rest_list( $state, $site, '/wp/v2/comments', 'id,link,content', 100 );
			self::enqueue( $state, self::rest_url( $state['base'], '/wp/v2/taxonomies' ), 'taxes', $site );
			return;
		}
		if ( ! is_array( $data ) || isset( $data['code'] ) ) {
			return; // tipo non pubblico o elenco vuoto
		}
		if ( 'taxes' === $type ) {
			foreach ( $data as $t ) {
				if ( ! empty( $t['rest_base'] ) && 'nav_menu' !== ( $t['slug'] ?? '' ) ) {
					$ns = ! empty( $t['rest_namespace'] ) ? $t['rest_namespace'] : 'wp/v2';
					self::rest_list( $state, $site, '/' . $ns . '/' . $t['rest_base'], 'id,link,description', 100 );
				}
			}
			return;
		}
		// elenco: altre pagine dell'elenco e una pagina di esempio per vedere il modello del tema
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		if ( 1 === (int) ( $q['page'] ?? 0 ) ) {
			for ( $p = 2; $p <= min( $total_pages, 2000 ); $p++ ) {
				self::enqueue( $state, add_query_arg( 'page', $p, $url ), 'rest', $site );
			}
			if ( ! empty( $data[0]['link'] ) && false === strpos( (string) ( $q['rest_route'] ?? '' ), '/media' ) ) {
				self::enqueue( $state, (string) $data[0]['link'], 'page', $site );
			}
		}
		$route = (string) ( $q['rest_route'] ?? '' );
		$label = false !== strpos( $route, '/media' ) ? 'libreria media ' : ( false !== strpos( $route, '/comments' ) ? 'commento su ' : ( isset( $data[0]['description'] ) ? 'archivio ' : 'pagina ' ) );
		foreach ( $data as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			++$state['items'];
			$link = (string) ( $item['link'] ?? '' );
			$path = '' !== $link ? (string) wp_parse_url( $link, PHP_URL_PATH ) : '';
			unset( $item['link'] );
			self::match( $state, (string) wp_json_encode( $item ), $label . ( '' !== $path ? $path : '#' . (int) ( $item['id'] ?? 0 ) ) );
		}
	}

	private static function enqueue( array &$state, string $url, string $type, string $site ): bool {
		if ( ! self::allowed( $url, $site ) || count( $state['queue'] ) >= self::MAX_URLS ) {
			return false;
		}
		$h = substr( md5( $type . '|' . $url ), 0, 16 );
		if ( isset( $state['seen'][ $h ] ) ) {
			return false;
		}
		$state['seen'][ $h ] = 1;
		$state['queue'][]    = array( $url, $type );
		return true;
	}

	/** Cerca le immagini del lavoro in un testo (pagina, sitemap, foglio di stile). */
	private static function match( array &$state, string $body, string $where ): void {
		$body = str_replace( array( '\\/', '&quot;', '&#039;', '&#39;' ), array( '/', '"', "'", "'" ), $body );
		if ( ! preg_match_all( '~[^\s"\'()<>,;=\\\\]+?\.(?:jpe?g|png|gif|webp|avif|svg)(?:\.webp)?(?![a-z0-9])~i', $body, $m ) ) {
			return;
		}
		foreach ( array_unique( $m[0] ) as $u ) {
			$k = LU3G_RP_Shared::key( $u );
			if ( isset( $state['keys'][ $k ] ) ) {
				foreach ( $state['keys'][ $k ] as $aid ) {
					if ( empty( $state['found'][ $aid ] ) || 'esatta' !== $state['found'][ $aid ][0] ) {
						$state['found'][ $aid ] = array( 'esatta', $where );
					}
				}
				continue;
			}
			$n = LU3G_RP_Shared::name( $k );
			if ( isset( $state['names'][ $n ] ) ) {
				foreach ( $state['names'][ $n ] as $aid ) {
					if ( empty( $state['found'][ $aid ] ) ) {
						$state['found'][ $aid ] = array( 'nome_file', $where );
					}
				}
			}
		}
	}

	/** Dove è stata trovata, in breve: percorso della pagina. */
	private static function where( string $url, string $type ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$q    = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$path = ( '' === $path ? '/' : $path ) . ( '' !== $q ? '?' . $q : '' );
		$map  = array( 'sitemap' => 'sitemap ', 'css' => 'foglio di stile ', 'robots' => '' );
		return ( $map[ $type ] ?? 'pagina ' ) . $path;
	}

	private static function handle( array &$state, string $site, string $url, string $type, int $code, string $body, string $location, string $ctype, int $total_pages = 0 ): void {
		if ( 'types' === $type && ( $code < 200 || $code >= 300 ) ) {
			self::fallback( $state, $site ); // API chiusa
			return;
		}
		if ( $code >= 300 && $code < 400 && '' !== $location ) {
			self::enqueue( $state, self::absolute( $location, $url ), $type, $site );
			return;
		}
		if ( $code < 200 || $code >= 300 ) {
			if ( 'page' === $type || 'css' === $type ) {
				++$state['failed'];
			}
			return;
		}
		if ( strlen( $body ) > self::MAX_BODY ) {
			$body = substr( $body, 0, self::MAX_BODY );
		}
		if ( in_array( $type, array( 'types', 'taxes', 'rest' ), true ) ) {
			self::handle_rest( $state, $site, $url, $type, $body, $total_pages );
			return;
		}

		if ( 'robots' === $type ) {
			if ( preg_match_all( '/^\s*sitemap:\s*(\S+)/im', $body, $m ) ) {
				foreach ( $m[1] as $s ) {
					self::enqueue( $state, self::absolute( $s, $url ), 'sitemap', $site );
				}
			}
			return;
		}

		if ( 'sitemap' === $type ) {
			if ( false === stripos( $body, '<urlset' ) && false === stripos( $body, '<sitemapindex' ) ) {
				return; // non è una sitemap (es. pagina 404 servita con codice 200)
			}
			self::match( $state, $body, self::where( $url, 'sitemap' ) ); // immagini indicate nella sitemap (image:loc)
			$index = false !== stripos( $body, '<sitemapindex' );
			if ( preg_match_all( '~<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)~i', $body, $m ) ) {
				foreach ( $m[1] as $loc ) {
					$loc = self::absolute( $loc, $url );
					if ( $index ) {
						self::enqueue( $state, $loc, 'sitemap', $site );
					} elseif ( ! preg_match( '~\.(?:jpe?g|png|gif|webp|avif|svg)$~i', $loc ) && self::enqueue( $state, $loc, 'page', $site ) ) {
						++$state['smaps'];
					}
				}
			}
			return;
		}

		if ( 'page' === $type && '' !== $ctype && false === stripos( $ctype, 'html' ) ) {
			return;
		}
		++$state['pages'];
		self::match( $state, $body, self::where( $url, $type ) );
		if ( 'css' === $type ) {
			if ( preg_match_all( '~@import\s+(?:url\()?["\']?([^"\')\s;]+\.css[^"\')\s;]*)~i', $body, $m ) ) {
				foreach ( $m[1] as $href ) {
					self::enqueue( $state, self::absolute( $href, $url ), 'css', $site );
				}
			}
			return;
		}
		// fogli di stile del sito (immagini di sfondo del tema)
		if ( preg_match_all( '~<link\b[^>]*>~i', $body, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( preg_match( '~rel=["\']?stylesheet~i', $tag ) && preg_match( '~href=["\']([^"\']+)~i', $tag, $h ) ) {
					self::enqueue( $state, self::absolute( $h[1], $url ), 'css', $site );
				}
			}
		}
		// senza sitemap si seguono i link interni
		if ( $state['links'] && count( $state['queue'] ) < self::MAX_LINKS && preg_match_all( '~<a\b[^>]*href=["\']([^"\'#]+)~i', $body, $m ) ) {
			foreach ( array_unique( $m[1] ) as $href ) {
				$link = self::absolute( $href, $url );
				if ( preg_match( '~/(wp-admin|wp-login\.php|wp-json|feed|xmlrpc\.php)|[?&](add-to-cart|replytocom|s|orderby|filter_[a-z_]+)=|\.(?:jpe?g|png|gif|webp|avif|svg|pdf|zip|xml|mp4|mp3|docx?|xlsx?)$~i', $link ) ) {
					continue;
				}
				self::enqueue( $state, $link, 'page', $site );
			}
		}
	}

	/** Legge più indirizzi insieme. @return array<int,array{0:int,1:string,2:string,3:string}> codice, corpo, location, content-type */
	private static function fetch( array $urls ): array {
		$out   = array();
		$class = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : ( class_exists( 'Requests' ) ? 'Requests' : '' );
		if ( '' === $class ) {
			foreach ( $urls as $i => $url ) {
				$res       = wp_safe_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0, 'user-agent' => self::USER_AGENT, 'limit_response_size' => self::MAX_BODY ) );
				$out[ $i ] = is_wp_error( $res ) ? array( 0, '', '', '', 0 ) : array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ), (string) wp_remote_retrieve_header( $res, 'location' ), (string) wp_remote_retrieve_header( $res, 'content-type' ), (int) wp_remote_retrieve_header( $res, 'x-wp-totalpages' ) );
			}
			return $out;
		}
		$reqs = array();
		foreach ( $urls as $i => $url ) {
			$reqs[ $i ] = array( 'url' => $url, 'type' => 'GET' );
		}
		$opts = array(
			'timeout'          => 15,
			'connect_timeout'  => 8,
			'useragent'        => self::USER_AGENT,
			'follow_redirects' => false,
			'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			'headers'          => array( 'Accept' => 'text/html,application/xhtml+xml,application/xml,text/css,*/*;q=0.5' ),
		);
		try {
			$res = $class::request_multiple( $reqs, $opts );
		} catch ( \Throwable $e ) {
			$res = array();
		}
		foreach ( $urls as $i => $url ) {
			$r = $res[ $i ] ?? null;
			if ( ! is_object( $r ) || ! isset( $r->status_code ) ) {
				$out[ $i ] = array( 0, '', '', '', 0 );
				continue;
			}
			$out[ $i ] = array( (int) $r->status_code, (string) $r->body, (string) ( $r->headers['location'] ?? '' ), (string) ( $r->headers['content-type'] ?? '' ), (int) ( $r->headers['x-wp-totalpages'] ?? 0 ) );
		}
		return $out;
	}

	/**
	 * Un passo del controllo, chiamato più volte dal pannello. op: start (ricomincia) | step (continua).
	 * @return array|WP_Error { next, pct, label }
	 */
	public static function step( array $job, string $site, string $op, string $mode = 'rapido' ) {
		if ( ! in_array( $site, LU3G_RP_Shared::sites( (string) $job['settings']['shared_sites'] ), true ) ) {
			return new WP_Error( 'lu3g_rp_crawl', 'Questo sito non è tra quelli indicati nel lavoro.' );
		}
		$id  = (int) $job['id'];
		$opt = self::option( $id, $site );

		if ( 'start' === $op ) {
			delete_option( $opt );
			$state = self::init_state( $job, $site, 'pagine' === $mode ? 'pagine' : 'rapido' );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			$state['updated'] = time();
			update_option( $opt, $state, false );
			return array( 'next' => 'step', 'pct' => 1, 'label' => 'Collegato a ' . LU3G_RP_Shared::host( $state['base'] ) . ': cerco i contenuti…' );
		}

		$state = get_option( $opt );
		if ( ! is_array( $state ) || empty( $state['base'] ) ) {
			return new WP_Error( 'lu3g_rp_crawl', 'Non c\'è un controllo da riprendere: premi "Controlla il sito".' );
		}

		// una sola scheda alla volta sullo stesso controllo
		$lock = 'lu3g_rp_crawl_lock_' . md5( $opt );
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'lu3g_rp_busy', 'Il passo precedente sta ancora finendo sul server, aspetto e continuo…' );
		}
		set_transient( $lock, 1, 60 );

		$t0 = microtime( true );
		if ( ! isset( $state['idx'] ) ) {
			$state['idx'] = count( $state['all'] ); // controllo iniziato con la versione precedente: indice già pronto
		}
		while ( $state['idx'] < count( $state['all'] ) && microtime( true ) - $t0 < self::BUDGET ) {
			self::index_chunk( $state );
		}
		if ( $state['idx'] < count( $state['all'] ) ) {
			delete_transient( $lock );
			$state['updated'] = time();
			update_option( $opt, $state, false );
			return array(
				'next'  => 'step',
				'pct'   => 1,
				'label' => sprintf( 'Preparo l\'elenco delle immagini da cercare: %1$s di %2$s…', number_format_i18n( $state['idx'] ), number_format_i18n( count( $state['all'] ) ) ),
			);
		}
		while ( microtime( true ) - $t0 < self::BUDGET ) {
			if ( $state['pos'] >= count( $state['queue'] ) ) {
				// nessuna pagina dalle sitemap: si riparte dalla home seguendo i link
				if ( ! $state['links'] && 0 === $state['smaps'] && empty( $state['rest'] ) ) {
					$state['links'] = true;
					self::enqueue( $state, $state['base'], 'page+', $site );
					continue;
				}
				break;
			}
			$batch = array_slice( $state['queue'], $state['pos'], self::PARALLEL );
			$res   = self::fetch( array_column( $batch, 0 ) );
			foreach ( $batch as $i => $item ) {
				list( $code, $body, $loc, $ctype, $tp ) = $res[ $i ];
				$type                                    = 'page+' === $item[1] ? 'page' : $item[1];
				self::handle( $state, $site, $item[0], $type, $code, $body, $loc, $ctype, (int) $tp );
			}
			$state['pos'] += count( $batch );
		}

		delete_transient( $lock );
		$total = count( $state['queue'] );
		if ( $state['pos'] < $total || ( ! $state['links'] && 0 === $state['smaps'] && empty( $state['rest'] ) ) ) {
			$state['updated'] = time();
			update_option( $opt, $state, false );
			return array(
				'next'  => 'step',
				'pct'   => min( 99, 2 + (int) floor( 97 * $state['pos'] / max( 1, $total ) ) ),
				'label' => ( empty( $state['rest'] )
					? sprintf( 'Lette %1$s pagine di %2$s', number_format_i18n( $state['pos'] ), number_format_i18n( $total ) )
					: sprintf( 'Lettura rapida: %1$s richieste di %2$s, %3$s contenuti letti', number_format_i18n( $state['pos'] ), number_format_i18n( $total ), number_format_i18n( $state['items'] ) ) )
					. ( $state['found'] ? ' · ' . number_format_i18n( count( $state['found'] ) ) . ' immagini in uso' : '' ),
			);
		}

		// fine: esito per ogni immagine del lavoro
		$list = array();
		foreach ( $state['all'] as $aid ) {
			$f      = $state['found'][ $aid ] ?? null;
			$list[] = array( $aid, $f ? 1 : 0, $f ? $f[0] : '', $f ? $f[1] : '' );
		}
		$pg   = 1 === (int) $state['pages'] ? '1 pagina' : number_format_i18n( $state['pages'] ) . ' pagine';
		$read = empty( $state['rest'] ) ? $pg : ( 1 === (int) $state['items'] ? '1 contenuto' : number_format_i18n( $state['items'] ) . ' contenuti' ) . ' e ' . $pg;
		$kind = empty( $state['rest'] ) ? 'pagina per pagina' : 'rapido';

		// fatto anche l'altro controllo: un'immagine resta in uso se almeno uno dei due l'ha trovata
		$prev  = (string) ( LU3G_RP_Jobs::get( $id )['summary']['shared'][ $site ]['file'] ?? '' );
		$other = 'rapido' === $kind ? 'pagina per pagina' : 'rapido';
		$both  = false !== strpos( $prev, 'rapido e pagina per pagina' ) || 0 === strpos( $prev, 'controllo ' . $other );
		if ( $both ) {
			global $wpdb;
			$table = LU3G_RP_DB::shared();
			$old   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, match_type, detail FROM {$table} WHERE job_id = %d AND site = %s AND in_use = 1", $id, $site ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $list as &$row ) {
				if ( ! $row[1] && isset( $old[ $row[0] ] ) ) {
					$row = array( $row[0], 1, $old[ $row[0] ]->match_type, $old[ $row[0] ]->detail );
				}
			}
			unset( $row );
			$kind = 'rapido e pagina per pagina';
		}
		$note = 'controllo ' . $kind . ', ' . $read;
		$saved = LU3G_RP_Shared::save_result( $id, $site, $list, $note );
		delete_option( $opt );
		$warn = '';
		if ( $state['pages'] + (int) ( $state['items'] ?? 0 ) < 2 ) {
			$warn = ' Attenzione: ho letto pochissime pagine, controlla che il sito sia raggiungibile e non protetto.';
		} elseif ( $total >= self::MAX_URLS || ( $state['links'] && $total >= self::MAX_LINKS ) ) {
			$warn = ' Il sito è molto grande: ho letto le prime ' . number_format_i18n( $total ) . ' pagine.';
		}
		return array(
			'next'  => '',
			'pct'   => 100,
			'label' => 'Fatto. ' . LU3G_RP_Shared::outcome_text( (int) $saved['rows'], (int) $saved['in_use'], $site ) . ' Letti ' . $read . '.' . $warn,
		);
	}
}
