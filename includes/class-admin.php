<?php
/**
 * wp-admin → LU3G → Rimozione prodotti (menu di LU3G Hub).
 *
 * Schede: Lavori (elenco, caricamento, anteprima, redirect, verifica immagini, esecuzione),
 * Verifica immagini (per le immagini di un altro sito che usa lo stesso bucket) e Guida.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Admin {

	const SLUG = 'lu3g-rimozione-prodotti';

	/** Con WooCommerce: chi gestisce il negozio. Senza (siti usati solo per la verifica delle immagini): amministratori. */
	public static function cap(): string {
		return function_exists( 'wc_get_product' ) ? 'manage_woocommerce' : 'manage_options';
	}

	public static function init(): void {
		// priorità 20: il menu LU3G di LU3G Hub (priorità 10) esiste già
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		foreach ( array( 'upload', 'settings', 'delete_job', 'export', 'shared_settings', 'shared_import', 'check_upload', 'check_delete' ) as $a ) {
			add_action( 'admin_post_lu3g_rp_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_action( 'wp_ajax_lu3g_rp_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_lu3g_rp_crawl', array( __CLASS__, 'ajax_crawl' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LU3G_RP_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** Sotto il menu "LU3G" di LU3G Hub, come gli altri plugin LU3G; senza Hub, voce propria "LU3G Rimozione Prodotti". */
	public static function menu(): void {
		global $admin_page_hooks;
		$title = __( 'LU3G Rimozione Prodotti', 'lu3g-rimozione-prodotti' );
		if ( isset( $admin_page_hooks['lu3g-hub'] ) ) {
			add_submenu_page( 'lu3g-hub', $title, __( 'Rimozione prodotti', 'lu3g-rimozione-prodotti' ), self::cap(), self::SLUG, array( __CLASS__, 'page' ) );
		} else {
			$svg = (string) file_get_contents( LU3G_RP_PATH . 'assets/lu3g-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			add_menu_page( $title, $title, self::cap(), self::SLUG, array( __CLASS__, 'page' ), 'data:image/svg+xml;base64,' . base64_encode( $svg ), 58 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Apri</a>' );
		return $links;
	}

	public static function body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return ( $screen && false !== strpos( (string) $screen->id, self::SLUG ) ) ? $classes . ' lu3g-rp-page' : $classes;
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'lu3g-rp-admin', LU3G_RP_URL . 'assets/admin.css', array(), LU3G_RP_VERSION );
		// stesso carattere di LU3G Hub (Manrope, incluso nel plugin: nessuna richiesta a servizi esterni)
		wp_add_inline_style( 'lu3g-rp-admin', '@font-face{font-family:"LU3G Manrope";src:url(' . esc_url( LU3G_RP_URL . 'assets/fonts/manrope-latin-wght.woff2' ) . ') format("woff2");font-weight:200 800;font-display:swap}' );
		wp_enqueue_script( 'lu3g-rp-admin', LU3G_RP_URL . 'assets/admin.js', array(), LU3G_RP_VERSION, true );
		wp_localize_script(
			'lu3g-rp-admin',
			'LU3G_RP',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'lu3g_rp_step' ),
			)
		);
	}

	private static function check( string $nonce_action ): void {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( 'Non hai il permesso di farlo.', 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function fail( string $message, array $args ): void {
		set_transient( 'lu3g_rp_error_' . get_current_user_id(), $message, 300 );
		self::back( array_merge( $args, array( 'msg' => 'error' ) ) );
	}

	/** File caricato valido (singolo o voce $i di un campo multiplo). */
	private static function uploaded( string $field, ?int $i = null ): ?array {
		$f = $_FILES[ $field ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $f ) {
			return null;
		}
		if ( null !== $i ) {
			$f = array(
				'name'     => $f['name'][ $i ] ?? '',
				'tmp_name' => $f['tmp_name'][ $i ] ?? '',
				'error'    => $f['error'][ $i ] ?? UPLOAD_ERR_NO_FILE,
			);
		}
		if ( UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return null;
		}
		$f['name'] = sanitize_file_name( (string) $f['name'] );
		return $f;
	}

	/* ---------------------------------------------------------------- Azioni: lavori */

	public static function handle_upload(): void {
		self::check( 'lu3g_rp_upload' );
		$f = self::uploaded( 'lu3g_rp_file' );
		if ( ! $f ) {
			self::back( array( 'msg' => 'upload' ) );
		}
		$column = sanitize_text_field( wp_unslash( $_POST['lu3g_rp_column'] ?? 'auto' ) );
		$res    = LU3G_RP_Reader::read( $f['tmp_name'], $f['name'], $column );
		if ( is_wp_error( $res ) ) {
			self::fail( $res->get_error_message(), array() );
		}
		if ( ! $res['ids'] ) {
			self::fail( 'Nella colonna ' . $res['column'] . ' non ci sono ID numerici.', array() );
		}
		$job                = LU3G_RP_Jobs::create( $f['name'], $res['ids'] );
		$job_data           = LU3G_RP_Jobs::get( $job );
		$summary            = $job_data['summary'];
		$summary['column']  = $res['column'];
		$summary['rows']    = $res['rows'];
		$summary['skipped'] = $res['skipped'];
		$summary['dupes']   = $res['dupes'];
		LU3G_RP_Jobs::update( $job, array( 'summary' => $summary ) );
		self::back( array( 'job' => $job ) );
	}

	public static function handle_settings(): void {
		self::check( 'lu3g_rp_settings' );
		$id  = absint( $_POST['job'] ?? 0 );
		$job = LU3G_RP_Jobs::get( $id );
		if ( ! $job || in_array( $job['status'], array( 'running', 'done' ), true ) ) {
			self::back( array( 'job' => $id ) );
		}
		$p = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$s = $job['settings'];
		$s['redirect_mode']  = in_array( $p['redirect_mode'] ?? '', array( 'gone', 'list', 'all', 'file' ), true ) ? $p['redirect_mode'] : 'list';
		if ( 'file' === $s['redirect_mode'] ) {
			$f = self::uploaded( 'redirect_file' );
			if ( $f ) {
				$rows = LU3G_RP_Reader::rows( $f['tmp_name'], $f['name'] );
				if ( is_wp_error( $rows ) ) {
					self::fail( $rows->get_error_message(), array( 'job' => $id, 'step' => 2 ) );
				}
				$res = LU3G_RP_Jobs::import_map( $id, (array) $rows, $f['name'] );
				if ( ! $res['saved'] ) {
					self::fail( 'Nel file non ho trovato righe valide: serve l\'indirizzo del prodotto nella colonna A e la destinazione (indirizzo completo) nella colonna B.', array( 'job' => $id, 'step' => 2 ) );
				}
			} elseif ( ! get_option( LU3G_RP_Jobs::map_option( $id ) ) ) {
				self::fail( 'Hai scelto le destinazioni da un file: carica il file (colonna A indirizzo del prodotto, colonna B destinazione).', array( 'job' => $id, 'step' => 2 ) );
			}
		}
		$s['keep_urls']      = sanitize_textarea_field( (string) ( $p['keep_urls'] ?? '' ) );
		$s['fallback']       = esc_url_raw( trim( (string) ( $p['fallback'] ?? '' ) ) );
		$s['store']          = in_array( $p['store'] ?? '', array( 'rankmath', 'plugin', 'none' ), true ) ? $p['store'] : 'plugin';
		$s['batch']          = max( 1, min( 200, absint( $p['batch'] ?? 20 ) ) );
		$s['brand_tax']      = sanitize_key( (string) ( $p['brand_tax'] ?? '' ) );
		$s['collection_tax'] = sanitize_key( (string) ( $p['collection_tax'] ?? '' ) );
		LU3G_RP_Jobs::update( $id, array( 'settings' => $s ) );
		if ( 'analyzing' !== $job['status'] ) {
			LU3G_RP_Jobs::compute_redirects( $id );
		}
		self::mark( $id, 'redirect_saved' );
		self::back( array( 'job' => $id, 'step' => empty( $p['next'] ) ? 2 : 3, 'msg' => 'saved' ) );
	}

	public static function handle_delete_job(): void {
		self::check( 'lu3g_rp_delete_job' );
		$id  = absint( $_POST['job'] ?? 0 );
		$job = LU3G_RP_Jobs::get( $id );
		// un lavoro con prodotti nel cestino si elimina solo dopo averlo annullato o completato
		if ( $job && 'trashed' !== $job['status'] && 'running' !== $job['status'] ) {
			LU3G_RP_Jobs::delete_job( $id );
		}
		self::back();
	}

	public static function handle_export(): void {
		self::check( 'lu3g_rp_export' );
		$kind = sanitize_key( (string) ( $_GET['kind'] ?? 'items' ) );
		if ( 'shared' === $kind ) {
			LU3G_RP_Shared::export_job_images( absint( $_GET['job'] ?? 0 ) );
		}
		if ( 'check' === $kind ) {
			LU3G_RP_Shared::export_check( absint( $_GET['check'] ?? 0 ) );
		}
		if ( 'items' === $kind ) {
			self::mark( absint( $_GET['job'] ?? 0 ), 'downloaded' );
		}
		LU3G_RP_Jobs::export_csv( absint( $_GET['job'] ?? 0 ), $kind );
	}

	/* ---------------------------------------------------------------- Azioni: bucket condiviso */

	public static function handle_shared_settings(): void {
		self::check( 'lu3g_rp_shared_settings' );
		$id  = absint( $_POST['job'] ?? 0 );
		$job = LU3G_RP_Jobs::get( $id );
		if ( ! $job || in_array( $job['status'], array( 'running', 'done' ), true ) ) {
			self::back( array( 'job' => $id ) );
		}
		$s                  = $job['settings'];
		$s['delete_images'] = '0' === ( $_POST['delete_images'] ?? '1' ) ? 0 : 1;
		if ( isset( $_POST['bucket'] ) ) {
			$s['bucket'] = 'not_shared' === $_POST['bucket'] ? 'not_shared' : 'shared';
		}
		if ( isset( $_POST['shared_sites'] ) ) {
			$s['shared_sites'] = implode( "\n", LU3G_RP_Shared::sites( sanitize_textarea_field( wp_unslash( (string) $_POST['shared_sites'] ) ) ) );
		}
		LU3G_RP_Jobs::update( $id, array( 'settings' => $s ) );
		self::mark( $id, 'images_saved' );
		self::back( array( 'job' => $id, 'step' => 3, 'msg' => 'shared_saved' ) );
	}

	/** Segna nel riepilogo del lavoro un passo fatto (per le verifiche automatiche). */
	private static function mark( int $id, string $key ): void {
		$job = LU3G_RP_Jobs::get( $id );
		if ( $job ) {
			$sum         = $job['summary'];
			$sum[ $key ] = current_time( 'mysql' );
			LU3G_RP_Jobs::update( $id, array( 'summary' => $sum ) );
		}
	}

	public static function handle_shared_import(): void {
		self::check( 'lu3g_rp_shared_import' );
		$id  = absint( $_POST['job'] ?? 0 );
		$job = LU3G_RP_Jobs::get( $id );
		if ( ! $job || 'done' === $job['status'] ) {
			self::back( array( 'job' => $id ) );
		}
		$names = (array) ( $_FILES['lu3g_rp_results']['name'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$done  = array();
		$errs  = array();
		foreach ( array_keys( $names ) as $i ) {
			$f = self::uploaded( 'lu3g_rp_results', (int) $i );
			if ( ! $f ) {
				continue;
			}
			$res = LU3G_RP_Shared::import_result( $id, $f['tmp_name'], $f['name'] );
			if ( is_wp_error( $res ) ) {
				$errs[] = $f['name'] . ': ' . $res->get_error_message();
			} else {
				$done[] = $res['site'] . ' (' . number_format_i18n( $res['rows'] ) . ' immagini, ' . number_format_i18n( $res['in_use'] ) . ' in uso)';
			}
		}
		if ( $errs ) {
			self::fail( implode( ' · ', $errs ), array( 'job' => $id, 'step' => 3 ) );
		}
		if ( ! $done ) {
			self::back( array( 'job' => $id, 'step' => 3, 'msg' => 'upload' ) );
		}
		set_transient( 'lu3g_rp_info_' . get_current_user_id(), 'Esito caricato: ' . implode( ', ', $done ) . '.', 300 );
		self::back( array( 'job' => $id, 'step' => 3, 'msg' => 'info' ) );
	}

	public static function handle_check_upload(): void {
		self::check( 'lu3g_rp_check_upload' );
		$f = self::uploaded( 'lu3g_rp_file' );
		if ( ! $f ) {
			self::back( array( 'tab' => 'verifica', 'msg' => 'upload' ) );
		}
		$res = LU3G_RP_Shared::create_check( $f['tmp_name'], $f['name'] );
		if ( is_wp_error( $res ) ) {
			self::fail( $res->get_error_message(), array( 'tab' => 'verifica' ) );
		}
		self::back( array( 'check' => $res ) );
	}

	public static function handle_check_delete(): void {
		self::check( 'lu3g_rp_check_delete' );
		LU3G_RP_Shared::delete_check( absint( $_POST['check'] ?? 0 ) );
		self::back( array( 'tab' => 'verifica' ) );
	}

	/* ---------------------------------------------------------------- Passi a blocchi */

	public static function ajax_step(): void {
		if ( ! current_user_can( self::cap() ) || ! check_ajax_referer( 'lu3g_rp_step', 'nonce', false ) ) {
			wp_send_json_error( array( 'error' => 'Sessione scaduta o permessi insufficienti: ricarica la pagina.' ), 403 );
		}
		$step = sanitize_key( (string) ( $_POST['step'] ?? '' ) );
		$id   = absint( $_POST['id'] ?? 0 );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( 'scan' === $step ) {
			$res = LU3G_RP_Shared::scan_batch( $id );
		} else {
			$job = LU3G_RP_Jobs::get( $id );
			if ( ! $job ) {
				wp_send_json_error( array( 'error' => 'Lavoro non trovato.' ) );
			}
			if ( 'analyze' === $step ) {
				$res = LU3G_RP_Jobs::analyze_batch( $id );
			} elseif ( 'trash' === $step || 'delete' === $step ) {
				$counts = LU3G_RP_Jobs::counts( $id );
				if ( 'delete' === $step && empty( $counts['trashed'] ) && empty( $counts['deleted'] ) ) {
					wp_send_json_error( array( 'error' => 'Prima sposta i prodotti nel cestino e controlla il sito.' ) );
				}
				if ( $job['settings']['mode'] !== $step ) {
					$s         = $job['settings'];
					$s['mode'] = $step;
					LU3G_RP_Jobs::update( $id, array( 'settings' => $s ) );
				}
				$res = LU3G_RP_Jobs::run_batch( $id );
			} elseif ( 'undo' === $step ) {
				if ( 'delete' === $job['settings']['mode'] && 'done' === $job['status'] ) {
					wp_send_json_error( array( 'error' => 'L\'eliminazione definitiva non si può annullare.' ) );
				}
				$res = LU3G_RP_Jobs::undo_batch( $id );
			} else {
				wp_send_json_error( array( 'error' => 'Passo sconosciuto.' ) );
			}
		}
		if ( ! empty( $res['error'] ) ) {
			wp_send_json_error( $res );
		}
		wp_send_json_success( $res );
	}

	/** Controllo pubblico di un altro sito: un passo per chiamata, lo stato resta sul server. */
	public static function ajax_crawl(): void {
		if ( ! current_user_can( self::cap() ) || ! check_ajax_referer( 'lu3g_rp_step', 'nonce', false ) ) {
			wp_send_json_error( array( 'error' => 'Sessione scaduta o permessi insufficienti: ricarica la pagina.' ), 403 );
		}
		$job = LU3G_RP_Jobs::get( absint( $_POST['id'] ?? 0 ) );
		if ( ! $job || 'done' === $job['status'] ) {
			wp_send_json_error( array( 'error' => 'Lavoro non trovato o già completato.' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		wp_raise_memory_limit( 'admin' );
		$res = LU3G_RP_Crawl::step(
			$job,
			LU3G_RP_Shared::host( sanitize_text_field( wp_unslash( (string) ( $_POST['site'] ?? '' ) ) ) ),
			'start' === ( $_POST['op'] ?? '' ) ? 'start' : 'step',
			'pagine' === ( $_POST['mode'] ?? '' ) ? 'pagine' : 'rapido'
		);
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'error' => $res->get_error_message(), 'busy' => 'lu3g_rp_busy' === $res->get_error_code() ) );
		}
		wp_send_json_success( $res );
	}

	private static function back( array $args = array() ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/* ---------------------------------------------------------------- Pagine */

	public static function page(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$job_id   = absint( $_GET['job'] ?? 0 );
		$check_id = absint( $_GET['check'] ?? 0 );
		$tab      = sanitize_key( (string) ( $_GET['tab'] ?? '' ) );
		// phpcs:enable
		$job   = $job_id ? LU3G_RP_Jobs::get( $job_id ) : null;
		$check = $check_id ? LU3G_RP_Shared::get_check( $check_id ) : null;
		$wc    = function_exists( 'wc_get_product' );
		if ( '' === $tab ) {
			$tab = $wc ? 'lavori' : 'verifica';
		}

		echo '<div class="wrap lu3g-rp">';
		echo '<h1 class="screen-reader-text">LU3G Rimozione Prodotti</h1>';
		if ( $job ) {
			self::hero( (string) $job['file_name'], sprintf( 'Lavoro #%1$d · caricato il %2$s', (int) $job['id'], mysql2date( 'd/m/Y H:i', $job['created'] ) ), self::url() );
		} elseif ( $check ) {
			self::hero( 'Verifica immagini', 'Immagini di ' . ( $check['source_site'] ? LU3G_RP_Shared::host( $check['source_site'] ) : 'un altro sito' ) . ' cercate su questo sito', self::url( array( 'tab' => 'verifica' ) ) );
		} else {
			self::hero( __( 'Rimozione prodotti', 'lu3g-rimozione-prodotti' ), __( 'Rimozione massiva da un elenco di ID, con redirect SEO e pulizia delle immagini', 'lu3g-rimozione-prodotti' ) );
			self::tabs( $tab, $wc );
		}
		self::notices();

		if ( $job ) {
			self::page_job( $job );
		} elseif ( $check ) {
			self::page_check( $check );
		} elseif ( 'verifica' === $tab ) {
			self::page_checks();
		} elseif ( 'guida' === $tab ) {
			self::guide();
		} else {
			self::page_list();
		}
		echo '<p class="lu3g-foot">LU3G Rimozione Prodotti ' . esc_html( LU3G_RP_VERSION ) . ' · LU3G Agenzia Web</p></div>';
	}

	private static function notices(): void {
		$msg = sanitize_key( (string) ( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map = array(
			'saved'        => array( 'success', 'Redirect salvati.' ),
			'shared_saved' => array( 'success', 'Scelte sulle immagini salvate.' ),
			'upload'       => array( 'error', 'Caricamento non riuscito: riprova con un file .xlsx o .csv.' ),
		);
		if ( 'error' === $msg ) {
			$e   = get_transient( 'lu3g_rp_error_' . get_current_user_id() );
			$map = array( 'error' => array( 'error', $e ? $e : 'Errore nella lettura del file.' ) );
		}
		if ( 'info' === $msg ) {
			$e   = get_transient( 'lu3g_rp_info_' . get_current_user_id() );
			$map = array( 'info' => array( 'success', $e ? $e : 'Fatto.' ) );
		}
		if ( isset( $map[ $msg ] ) ) {
			echo '<div class="lu3g-alert lu3g-alert--' . esc_attr( $map[ $msg ][0] ) . '"><span class="lu3g-alert__icon" aria-hidden="true"></span><p>' . esc_html( $map[ $msg ][1] ) . '</p></div>';
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			echo '<div class="lu3g-alert lu3g-alert--info"><span class="lu3g-alert__icon" aria-hidden="true"></span><p>WooCommerce non è attivo su questo sito: è disponibile solo la verifica delle immagini per un altro sito che usa lo stesso bucket.</p></div>';
		}
	}

	/** Testata come quella di LU3G Hub: logo LU3G, sfondo nero, bagliore che ruota. */
	private static function hero( string $title, string $sub, string $back = '' ): void {
		$offload = LU3G_RP_Media::offload();
		$logo    = (string) file_get_contents( LU3G_RP_PATH . 'assets/lu3g-logo.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file locale del plugin
		?>
		<header class="lu3g-hero">
			<div class="lu3g-hero__glow" aria-hidden="true"></div>
			<div class="lu3g-hero__brand">
				<?php if ( $back ) : ?>
					<a class="lu3g-hero__back" href="<?php echo esc_url( $back ); ?>" aria-label="Indietro"><svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true"><path d="M12.5 4.5 7 10l5.5 5.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
				<?php endif; ?>
				<span class="lu3g-hero__logo" aria-hidden="true"><?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG del plugin ?></span>
				<div class="lu3g-hero__text">
					<p class="lu3g-hero__eyebrow">LU3G Agenzia Web · Rimozione prodotti</p>
					<h2 class="lu3g-hero__title"><?php echo esc_html( $title ); ?></h2>
					<p class="lu3g-hero__sub"><?php echo esc_html( $sub ); ?></p>
				</div>
			</div>
			<ul class="lu3g-hero__chips">
				<li><?php echo function_exists( 'wc_get_product' ) ? '<i class="is-on"></i>WooCommerce' : '<i></i>WooCommerce assente'; // phpcs:ignore WordPress.Security.EscapeOutput ?></li>
				<li><?php echo LU3G_RP_Redirects::rank_math_available() ? '<i class="is-on"></i>Rank Math' : '<i></i>Redirect interni'; // phpcs:ignore WordPress.Security.EscapeOutput ?></li>
				<li><?php echo $offload ? '<i class="is-on"></i>' . esc_html( $offload[0] ) : '<i></i>Media locali'; // phpcs:ignore WordPress.Security.EscapeOutput ?></li>
				<li>v<?php echo esc_html( LU3G_RP_VERSION ); ?></li>
			</ul>
		</header>
		<?php
	}

	private static function tabs( string $current, bool $wc ): void {
		$tabs = array(
			'lavori'   => __( 'Lavori', 'lu3g-rimozione-prodotti' ),
			'verifica' => __( 'Verifica immagini', 'lu3g-rimozione-prodotti' ),
			'guida'    => __( 'Guida', 'lu3g-rimozione-prodotti' ),
		);
		if ( ! $wc ) {
			unset( $tabs['lavori'] );
		}
		echo '<nav class="lu3g-tabs" aria-label="Sezioni">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%1$s" class="%2$s"%3$s>%4$s</a>', esc_url( self::url( array( 'tab' => $k ) ) ), $k === $current ? 'is-active' : '', $k === $current ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav>';
	}

	private static function status_label( string $status ): array {
		$map = array(
			'analyzing' => array( __( 'Anteprima in corso', 'lu3g-rimozione-prodotti' ), 'blue' ),
			'ready'     => array( __( 'Pronto', 'lu3g-rimozione-prodotti' ), 'green' ),
			'running'   => array( __( 'In esecuzione', 'lu3g-rimozione-prodotti' ), 'amber' ),
			'trashed'   => array( __( 'Nel cestino', 'lu3g-rimozione-prodotti' ), 'amber' ),
			'done'      => array( __( 'Completato', 'lu3g-rimozione-prodotti' ), 'grey' ),
			'scanning'  => array( __( 'In corso', 'lu3g-rimozione-prodotti' ), 'blue' ),
		);
		return $map[ $status ] ?? array( $status, 'grey' );
	}

	/* ---------------------------------------------------------------- Lavori */

	private static function page_list(): void {
		$jobs = LU3G_RP_Jobs::all();
		?>
		<div class="lu3g-grid lu3g-grid--2">
			<section class="lu3g-card">
				<header class="lu3g-card__head"><div><h3>Nuovo elenco</h3><p>Caricare il file non modifica niente: prima si vede l'anteprima, poi si decide.</p></div></header>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="lu3g-form">
					<?php wp_nonce_field( 'lu3g_rp_upload' ); ?>
					<input type="hidden" name="action" value="lu3g_rp_upload">
					<?php self::drop( 'lu3g_rp_file', 'File con gli ID dei prodotti', '.xlsx o .csv, viene letto il primo foglio' ); ?>
					<div class="lu3g-field lu3g-field--inline">
						<label for="lu3g_rp_column">Colonna degli ID</label>
						<input type="text" id="lu3g_rp_column" name="lu3g_rp_column" value="auto" class="lu3g-input lu3g-input--s">
						<span class="lu3g-help">"auto" cerca l'intestazione ID. Altrimenti la lettera (A, B, …) o l'intestazione esatta.</span>
					</div>
					<button class="lu3g-btn lu3g-btn--primary">Carica e prepara l'anteprima</button>
				</form>
			</section>
			<section class="lu3g-card lu3g-card--soft">
				<header class="lu3g-card__head"><div><h3>Come si procede</h3><p>Il plugin ti guida in cinque passi, uno per schermata, con le verifiche da fare prima di ogni azione.</p></div></header>
				<ol class="lu3g-mini-steps">
					<li><span><b>Anteprima</b> dei prodotti, senza toccarli</span></li>
					<li><span><b>Redirect</b> 410 o 301 verso la pagina più vicina</span></li>
					<li><span><b>Immagini</b>: cosa eliminare, con verifica sugli altri siti del bucket</span></li>
					<li><span><b>Cestino</b>, che si può annullare</span></li>
					<li><span><b>Eliminazione definitiva</b>, con le immagini</span></li>
				</ol>
				<a class="lu3g-link" href="<?php echo esc_url( self::url( array( 'tab' => 'guida' ) ) ); ?>">Leggi la guida completa →</a>
			</section>
		</div>
		<section class="lu3g-card lu3g-card--flush">
			<header class="lu3g-card__head"><div><h3>Lavori</h3></div><span class="lu3g-count"><?php echo esc_html( (string) count( $jobs ) ); ?></span></header>
			<?php
			if ( ! $jobs ) {
				echo '<div class="lu3g-empty"><span class="lu3g-empty__icon" aria-hidden="true"></span><p>Nessun elenco caricato.</p></div>';
			} else {
				echo '<div class="lu3g-table-wrap"><table class="lu3g-table"><thead><tr><th>#</th><th>File</th><th>Caricato</th><th class="num">ID</th><th>Stato</th></tr></thead><tbody>';
				foreach ( $jobs as $j ) {
					$sum = (array) json_decode( (string) $j['summary'], true );
					$st  = self::status_label( (string) $j['status'] );
					echo '<tr><td class="lu3g-muted">' . (int) $j['id'] . '</td><td><a class="lu3g-strong" href="' . esc_url( self::url( array( 'job' => (int) $j['id'] ) ) ) . '">' . esc_html( $j['file_name'] ) . '</a></td><td>' . esc_html( mysql2date( 'd/m/Y H:i', $j['created'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ) . '</td><td>' . self::badge( $st[0], $st[1] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo '</tbody></table></div>';
			}
			?>
		</section>
		<?php
	}

	/* ---------------------------------------------------------------- Lavoro: procedura a passi */

	/** Stato dei cinque passi del lavoro. */
	private static function steps_state( array $job, array $counts ): array {
		$s       = $job['settings'];
		$sum     = $job['summary'];
		$status  = (string) $job['status'];
		$trashed = (int) ( $counts['trashed'] ?? 0 );
		$deleted = (int) ( $counts['deleted'] ?? 0 );
		$images  = ! empty( $s['delete_images'] );
		$gate    = LU3G_RP_Shared::gate( array_merge( $job, array( 'settings' => array_merge( $s, array( 'mode' => 'delete' ) ) ) ) );
		$c       = array(
			'preview'    => 'analyzing' !== $status,
			'downloaded' => ! empty( $sum['downloaded'] ),
			'redirect'   => ! empty( $sum['redirect_saved'] ),
			'images'     => ! $images || '' === $gate,
			'trashed'    => $trashed > 0 || $deleted > 0 || 'done' === $status,
			'done'       => 'done' === $status && 'delete' === $s['mode'],
			'gate'       => $gate,
		);
		$c['steps'] = array(
			1 => array( 'Anteprima', 'Cosa verrà rimosso', $c['preview'] && $c['downloaded'] ),
			2 => array( 'Redirect', 'Dove vanno gli indirizzi', $c['redirect'] ),
			3 => array( 'Immagini', 'Cosa eliminare da S3', $c['images'] && ! empty( $sum['images_saved'] ) ),
			4 => array( 'Cestino', 'Prova reversibile', $c['trashed'] ),
			5 => array( 'Eliminazione', 'Definitiva', $c['done'] ),
		);
		return $c;
	}

	private static function stepper( int $id, array $state, int $current ): void {
		echo '<ol class="lu3g-stepper">';
		foreach ( $state['steps'] as $n => $st ) {
			$cls = $n === $current ? 'is-current' : ( $st[2] ? 'is-done' : 'is-todo' );
			$dot = $st[2] && $n !== $current ? '<svg viewBox="0 0 16 16" width="12" height="12" aria-hidden="true"><path d="M3 8.5 6.5 12 13 4.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>' : (string) $n;
			printf(
				'<li class="%1$s"><a href="%2$s"%3$s><span class="lu3g-stepper__dot">%4$s</span><span class="lu3g-stepper__label">%5$s<small>%6$s</small></span></a></li>',
				esc_attr( $cls ),
				esc_url( self::url( array( 'job' => $id, 'step' => $n ) ) ),
				$n === $current ? ' aria-current="step"' : '',
				$dot, // phpcs:ignore WordPress.Security.EscapeOutput -- SVG fisso o numero
				esc_html( $st[0] ),
				esc_html( $st[2] ? 'fatto' : $st[1] )
			);
		}
		echo '</ol>';
	}

	/** Voce di verifica: automatica (✓/✗ dal plugin) o da spuntare. */
	private static function check_item( string $label, ?bool $auto, string $hint = '' ): void {
		if ( null === $auto ) {
			echo '<li class="is-manual"><label><input type="checkbox" data-need> <span>' . esc_html( $label ) . ( $hint ? '<small>' . esc_html( $hint ) . '</small>' : '' ) . '</span></label></li>';
			return;
		}
		echo '<li class="' . ( $auto ? 'is-ok' : 'is-ko' ) . '"><i aria-hidden="true"></i><span>' . esc_html( $label ) . ( $hint ? '<small>' . esc_html( $hint ) . '</small>' : '' ) . '</span></li>';
	}

	private static function nav( int $id, int $step, bool $can_next = true, string $next_label = 'Avanti' ): void {
		echo '<div class="lu3g-nav">';
		if ( $step > 1 ) {
			echo '<a class="lu3g-btn lu3g-btn--ghost" href="' . esc_url( self::url( array( 'job' => $id, 'step' => $step - 1 ) ) ) . '">← Indietro</a>';
		} else {
			echo '<span></span>';
		}
		if ( $step < 5 ) {
			if ( $can_next ) {
				echo '<a class="lu3g-btn lu3g-btn--primary" href="' . esc_url( self::url( array( 'job' => $id, 'step' => $step + 1 ) ) ) . '">' . esc_html( $next_label ) . ' →</a>';
			} else {
				echo '<span class="lu3g-btn lu3g-btn--primary" aria-disabled="true">' . esc_html( $next_label ) . ' →</span>';
			}
		}
		echo '</div>';
	}

	private static function page_job( array $job ): void {
		$id     = (int) $job['id'];
		$s      = $job['settings'];
		$sum    = $job['summary'];
		$counts = LU3G_RP_Jobs::counts( $id );
		$state  = self::steps_state( $job, $counts );
		$n      = function ( string $k ) use ( $counts ) {
			return (int) ( $counts[ $k ] ?? 0 );
		};

		$step = absint( $_GET['step'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $step < 1 || $step > 5 || 'analyzing' === $job['status'] ) {
			$step = 'analyzing' === $job['status'] ? 1 : 5;
			foreach ( $state['steps'] as $k => $st ) {
				if ( ! $st[2] ) {
					$step = $k;
					break;
				}
			}
		}
		$locked = in_array( $job['status'], array( 'running', 'done' ), true );
		?>
		<div class="lu3g-rp-runner" data-step-target="job" data-id="<?php echo esc_attr( (string) $id ); ?>" data-status="<?php echo esc_attr( $job['status'] ); ?>">

		<?php self::stepper( $id, $state, $step ); ?>

		<div class="lu3g-stats lu3g-stats--compact">
			<?php
			self::stat( 'ID nel file', number_format_i18n( (int) ( $sum['total'] ?? 0 ) ), '', 'total' );
			self::stat( 'Da rimuovere', number_format_i18n( $n( 'ready' ) ), 'accent', 'ready' );
			self::stat( 'Non trovati', number_format_i18n( $n( 'missing' ) + $n( 'not_product' ) ), ( $n( 'missing' ) + $n( 'not_product' ) ) ? 'warn' : '', 'skip' );
			self::stat( 'Nel cestino', number_format_i18n( $n( 'trashed' ) ), 'info', 'trashed' );
			self::stat( 'Eliminati', number_format_i18n( $n( 'deleted' ) ), '', 'deleted' );
			self::stat( 'Errori', number_format_i18n( $n( 'error' ) ), $n( 'error' ) ? 'danger' : '', 'error' );
			?>
		</div>

		<?php self::progress_card(); ?>

		<?php
		if ( 'analyzing' === $job['status'] ) {
			?>
			<section class="lu3g-card lu3g-step">
				<header class="lu3g-step__head"><span class="lu3g-step__n">1</span><div><h3>Anteprima in corso</h3><p>Il plugin legge ogni prodotto (indirizzo, brand, collezione, categoria, immagini) senza modificare nulla. Lascia aperta la pagina.</p></div></header>
				<p>Letti <b><?php echo esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ); ?></b> ID dalla colonna <b><?php echo esc_html( (string) ( $sum['column'] ?? '' ) ); ?></b><?php echo ! empty( $sum['dupes'] ) ? esc_html( ' (' . (int) $sum['dupes'] . ' duplicati ignorati)' ) : ''; ?>.</p>
				<button type="button" class="lu3g-btn lu3g-btn--primary" data-step="analyze">Avvia l'anteprima</button>
			</section>
			<?php
		} else {
			$method = 'step_' . $step;
			self::$method( $job, $state, $counts, $locked );
		}
		?>

		<?php if ( ! in_array( $job['status'], array( 'running', 'trashed' ), true ) && ! $n( 'trashed' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-delete-row">
				<?php wp_nonce_field( 'lu3g_rp_delete_job' ); ?>
				<input type="hidden" name="action" value="lu3g_rp_delete_job">
				<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
				<button class="lu3g-textbtn">Togli questo lavoro dall'elenco</button>
				<span class="lu3g-help">Toglie solo il registro del lavoro: non tocca prodotti né redirect.</span>
			</form>
		<?php endif; ?>
		</div>
		<?php
	}

	private static function step_head( int $n, string $title, string $text ): void {
		echo '<header class="lu3g-step__head"><span class="lu3g-step__n">' . (int) $n . '</span><div><h3>' . esc_html( $title ) . '</h3><p>' . esc_html( $text ) . '</p></div></header>';
	}

	/** Passo 1: anteprima e backup dei dati. */
	private static function step_1( array $job, array $state, array $counts, bool $locked ): void {
		$id  = (int) $job['id'];
		$sum = $job['summary'];
		?>
		<section class="lu3g-card lu3g-step">
			<?php self::step_head( 1, 'Controlla cosa verrà rimosso', 'Niente è stato modificato. Guarda i numeri, le pagine che resteranno vuote e scarica l\'elenco completo: è il backup di indirizzi e dati dei prodotti.' ); ?>
			<div class="lu3g-grid lu3g-grid--2">
				<div>
					<div class="lu3g-kpis">
						<div><strong><?php echo esc_html( number_format_i18n( (int) ( $counts['ready'] ?? 0 ) + (int) ( $counts['trashed'] ?? 0 ) ) ); ?></strong><span>Prodotti da rimuovere</span></div>
						<div><strong><?php echo esc_html( number_format_i18n( (int) ( $counts['missing'] ?? 0 ) + (int) ( $counts['not_product'] ?? 0 ) ) ); ?></strong><span>ID non trovati</span><small>restano fuori, nessun problema</small></div>
						<div><strong><?php echo esc_html( number_format_i18n( (int) ( $sum['images'] ?? 0 ) ) ); ?></strong><span>Con immagini</span></div>
					</div>
					<a class="lu3g-btn <?php echo $state['downloaded'] ? '' : 'lu3g-btn--primary'; ?>" href="<?php echo esc_url( self::export_url( array( 'job' => $id, 'kind' => 'items' ) ) ); ?>" data-reload><?php self::icon( 'download' ); ?>Scarica l'elenco completo (CSV)</a>
					<p class="lu3g-help">Si apre con Excel con le colonne già separate. Una riga per ogni ID del tuo file: esito (da rimuovere o escluso e perché), se oggi è visibile, indirizzo e cosa succederà a quell'indirizzo (redirect 301 e verso quale pagina, oppure 410).</p>
				</div>
				<div>
					<?php
					foreach ( array( 'brand' => 'Brand che restano senza prodotti', 'collection' => 'Collezioni che restano senza prodotti' ) as $k => $label ) {
						$list = (array) ( $sum['empty'][ $k ] ?? array() );
						echo '<h4 class="lu3g-h4">' . esc_html( $label ) . ' <span class="lu3g-count">' . count( $list ) . '</span></h4>';
						if ( ! $list ) {
							echo '<p class="lu3g-muted">Nessuna.</p>';
							continue;
						}
						echo '<ul class="lu3g-chips">';
						foreach ( array_slice( $list, 0, 200 ) as $t ) {
							$name = $t['url'] ? '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $t['name'] ) . '</a>' : esc_html( $t['name'] );
							echo '<li>' . $name . '<span>' . (int) $t['removed'] . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
						}
						echo '</ul>';
					}
					?>
					<p class="lu3g-help">Queste pagine vanno tolte a mano da menu e link: il plugin non le modifica.</p>
				</div>
			</div>
			<ul class="lu3g-verify">
				<?php
				self::check_item( 'Anteprima completata', $state['preview'] );
				self::check_item( 'Elenco completo scaricato', $state['downloaded'], 'Si spunta da solo quando scarichi il file.' );
				?>
			</ul>
			<?php self::nav( $id, 1, $state['steps'][1][2] ); ?>
		</section>
		<?php
	}

	/** Passo 2: redirect. */
	private static function step_2( array $job, array $state, array $counts, bool $locked ): void {
		$id  = (int) $job['id'];
		$s   = $job['settings'];
		$sum = $job['summary'];
		?>
		<section class="lu3g-card lu3g-step">
			<?php self::step_head( 2, 'Scegli cosa succede agli indirizzi', 'Per i prodotti eliminati Google consiglia il 410: la pagina esce dall\'indice. Per quelli che hanno ancora visite o link esterni conviene un 301 alla pagina più vicina.' ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<?php wp_nonce_field( 'lu3g_rp_settings' ); ?>
				<input type="hidden" name="action" value="lu3g_rp_settings">
				<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
				<fieldset <?php disabled( $locked ); ?>>
				<div class="lu3g-grid lu3g-grid--settings">
					<div>
						<p class="lu3g-label">Redirect</p>
						<div class="lu3g-opts">
							<?php
							self::opt( 'redirect_mode', 'list', $s['redirect_mode'], '301 solo per gli indirizzi con traffico', '410 per tutti gli altri. Consigliato.' );
							self::opt( 'redirect_mode', 'all', $s['redirect_mode'], '301 per tutti', 'Verso collezione, brand o categoria.' );
							self::opt( 'redirect_mode', 'gone', $s['redirect_mode'], '410 per tutti', 'Nessun redirect.' );
							self::opt( 'redirect_mode', 'file', $s['redirect_mode'], 'Destinazioni da un file', 'Per esempio il file del consulente SEO.' );
							?>
						</div>
						<div class="lu3g-field" data-show-if="redirect_mode=file">
							<label for="redirect_file">File dei redirect (.csv o .xlsx)</label>
							<input type="file" id="redirect_file" name="redirect_file" accept=".csv,.xlsx">
							<span class="lu3g-help">Colonna A: indirizzo del prodotto (es. https://sito.it/prodotto/nome/). Colonna B: dove rimandarlo (indirizzo completo). Ogni prodotto nel file avrà un 301 verso la sua destinazione; quelli non nel file avranno 410 (o la destinazione di riserva, se l'hai indicata).<?php echo ! empty( $sum['map_file'] ) ? ' File caricato: <b>' . esc_html( $sum['map_file'] ) . '</b>. Caricane un altro solo per sostituirlo.' : ''; ?></span>
						</div>
						<div class="lu3g-field">
							<label for="keep_urls">Indirizzi con traffico o link esterni</label>
							<textarea id="keep_urls" name="keep_urls" rows="5" class="lu3g-input code" placeholder="https://sito.it/prodotto/nome/&#10;/prodotto/altro/"><?php echo esc_textarea( (string) $s['keep_urls'] ); ?></textarea>
							<span class="lu3g-help">Uno per riga, per esempio dall'export Pagine di Search Console. Se non li hai, lascia vuoto: saranno tutti 410.</span>
						</div>
					</div>
					<div>
						<p class="lu3g-label">Dove salvarli</p>
						<div class="lu3g-opts">
							<?php
							self::opt( 'store', 'rankmath', $s['store'], 'Rank Math → Redirezioni', 'Visibili e modificabili da Rank Math. Consigliato.', ! LU3G_RP_Redirects::rank_math_available() );
							self::opt( 'store', 'plugin', $s['store'], 'Gestiti da questo plugin', 'Il plugin deve restare attivo.' );
							?>
						</div>
						<details class="lu3g-more"><summary>Opzioni avanzate</summary>
							<div class="lu3g-field"><label for="fallback">Destinazione di riserva dei 301</label><input type="url" id="fallback" name="fallback" value="<?php echo esc_attr( (string) $s['fallback'] ); ?>" class="lu3g-input" placeholder="vuoto = 410"><span class="lu3g-help">Quando collezione, brand e categoria restano tutti vuoti.</span></div>
							<div class="lu3g-field"><label><input type="radio" name="store" value="none" <?php checked( 'none', $s['store'] ); ?>> Nessun redirect (i prodotti risponderanno 404)</label></div>
							<div class="lu3g-field lu3g-field--inline"><label for="batch">Prodotti per blocco</label><input type="number" id="batch" name="batch" min="1" max="200" value="<?php echo esc_attr( (string) $s['batch'] ); ?>" class="lu3g-input lu3g-input--s"><span class="lu3g-help">Abbassalo se il server va in timeout.</span></div>
							<div class="lu3g-field"><label for="brand_tax">Tassonomia dei brand</label><input type="text" id="brand_tax" name="brand_tax" value="<?php echo esc_attr( (string) $s['brand_tax'] ); ?>" class="lu3g-input code"></div>
							<div class="lu3g-field"><label for="collection_tax">Tassonomia delle collezioni</label><input type="text" id="collection_tax" name="collection_tax" value="<?php echo esc_attr( (string) $s['collection_tax'] ); ?>" class="lu3g-input code"></div>
						</details>
						<?php if ( ! empty( $sum['redirect_saved'] ) ) : ?>
							<div class="lu3g-kpis lu3g-kpis--tight">
								<div><strong><?php echo esc_html( number_format_i18n( (int) ( $sum['codes']['301'] ?? 0 ) ) ); ?></strong><span>Redirect 301</span></div>
								<div><strong><?php echo esc_html( number_format_i18n( (int) ( $sum['codes']['410'] ?? 0 ) ) ); ?></strong><span>Codice 410</span></div>
							</div>
							<?php if ( 'file' === $s['redirect_mode'] && ! empty( $sum['map'] ) ) : ?>
								<?php $m = $sum['map']; ?>
								<ul class="lu3g-verify lu3g-verify--compact">
									<?php
									self::check_item( sprintf( '%1$s prodotti con destinazione dal file (%2$s righe lette)', number_format_i18n( (int) $m['matched'] ), number_format_i18n( (int) ( $sum['map_rows'] ?? 0 ) ) ), (int) $m['matched'] > 0 );
									if ( (int) $m['missing'] ) {
										self::check_item( sprintf( '%s prodotti non sono nel file: avranno 410%s', number_format_i18n( (int) $m['missing'] ), '' !== trim( (string) $s['fallback'] ) ? ' o la destinazione di riserva' : '' ), false, implode( ' · ', $m['missing_sample'] ) );
									}
									if ( (int) $m['chain'] ) {
										self::check_item( sprintf( '%s destinazioni sono prodotti che vengono rimossi anche loro: per quelli metto 410', number_format_i18n( (int) $m['chain'] ) ), false, implode( ' · ', $m['chain_sample'] ) );
									}
									if ( ! empty( $sum['map_bad'] ) ) {
										self::check_item( sprintf( '%s righe del file non valide (manca l\'indirizzo o la destinazione)', number_format_i18n( (int) $sum['map_bad'] ) ), false, implode( ' · ', (array) ( $sum['map_bad_sample'] ?? array() ) ) );
									}
									if ( (int) ( $m['unused'] ?? 0 ) ) {
										self::check_item( sprintf( '%s righe del file non corrispondono a prodotti di questo lavoro (ignorate)', number_format_i18n( (int) $m['unused'] ) ), true );
									}
									if ( ! empty( $m['to_empty'] ) ) {
										$names = array();
										foreach ( array_slice( $m['to_empty'], 0, 6 ) as $t ) {
											$names[] = $t['name'] . ' (' . number_format_i18n( $t['n'] ) . ')';
										}
										self::check_item( sprintf( '%s destinazioni sono pagine di brand o collezioni che resteranno senza prodotti', number_format_i18n( count( $m['to_empty'] ) ) ), false, implode( ' · ', $names ) . '. Controlla con il consulente SEO se vanno bene.' );
									}
									?>
								</ul>
							<?php endif; ?>
							<?php if ( isset( $sum['keep_total'] ) ) : ?>
								<p class="lu3g-help">Indirizzi con traffico trovati nell'elenco: <?php echo (int) $sum['keep_matched']; ?> su <?php echo (int) $sum['keep_total']; ?>.</p>
							<?php endif; ?>
							<a class="lu3g-btn" href="<?php echo esc_url( self::export_url( array( 'job' => $id, 'kind' => 'redirect' ) ) ); ?>"><?php self::icon( 'download' ); ?>Scarica i redirect (CSV)</a>
						<?php endif; ?>
					</div>
				</div>
				<div class="lu3g-nav">
					<a class="lu3g-btn lu3g-btn--ghost" href="<?php echo esc_url( self::url( array( 'job' => $id, 'step' => 1 ) ) ); ?>">← Indietro</a>
					<button class="lu3g-btn lu3g-btn--primary" name="next" value="3"><?php echo $locked ? 'Bloccato' : 'Salva e vai avanti →'; ?></button>
				</div>
				</fieldset>
			</form>
		</section>
		<?php
	}

	/** Passo 3: immagini e bucket condiviso. */
	private static function step_3( array $job, array $state, array $counts, bool $locked ): void {
		$id     = (int) $job['id'];
		$s      = $job['settings'];
		$images = ! empty( $s['delete_images'] );
		$shared = 'not_shared' !== $s['bucket'];
		$total  = count( LU3G_RP_Shared::job_images( $id ) );
		$saved  = ! empty( $job['summary']['images_saved'] );
		?>
		<section class="lu3g-card lu3g-step">
			<?php self::step_head( 3, 'Decidi cosa fare delle immagini', 'Con l\'eliminazione definitiva il plugin può eliminare anche le immagini dei prodotti, solo se nessun altro contenuto le usa. Con WP Offload Media vengono tolte anche da S3.' ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'lu3g_rp_shared_settings' ); ?>
				<input type="hidden" name="action" value="lu3g_rp_shared_settings">
				<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
				<fieldset <?php disabled( $locked ); ?>>
				<div class="lu3g-qa">
					<p class="lu3g-label">Elimino anche le immagini? <span class="lu3g-muted">(<?php echo esc_html( number_format_i18n( $total ) ); ?> immagini)</span></p>
					<div class="lu3g-opts lu3g-opts--row">
						<?php
						self::opt( 'delete_images', '1', $images ? '1' : '0', 'Sì, quelle non usate altrove', 'Libera spazio su S3.' );
						self::opt( 'delete_images', '0', $images ? '1' : '0', 'No, lasciale', 'Si eliminano solo i prodotti.' );
						?>
					</div>
				</div>
				<div class="lu3g-qa" data-show-if="delete_images=1">
					<p class="lu3g-label">Il bucket S3 è usato anche da altri siti?</p>
					<div class="lu3g-opts lu3g-opts--row">
						<?php
						self::opt( 'bucket', 'shared', $s['bucket'], 'Sì, è condiviso', 'Prima di eliminare, verifico gli altri siti.' );
						self::opt( 'bucket', 'not_shared', $s['bucket'], 'No, solo questo sito', 'Nessuna verifica sugli altri siti.' );
						?>
					</div>
					<div class="lu3g-field" data-show-if="bucket=shared">
						<label for="shared_sites">Quali siti? Un dominio per riga</label>
						<textarea id="shared_sites" name="shared_sites" rows="2" class="lu3g-input code" placeholder="altrosito.it&#10;terzosito.com"><?php echo esc_textarea( (string) $s['shared_sites'] ); ?></textarea>
					</div>
				</div>
				<div class="lu3g-form-foot"><button class="lu3g-btn <?php echo $saved ? '' : 'lu3g-btn--primary'; ?>">Salva le scelte</button></div>
				</fieldset>
			</form>

			<?php if ( $saved && $images && $shared && LU3G_RP_Shared::sites( (string) $s['shared_sites'] ) ) : ?>
				<div class="lu3g-sub">
					<h4 class="lu3g-h4">Verifica sugli altri siti</h4>
					<p class="lu3g-help lu3g-help--lead">Sugli altri siti non serve installare niente né dare password. Il <b>controllo rapido</b> legge i contenuti dall'API pubblica di WordPress (pagine, prodotti, libreria media, categorie, commenti) e apre la home e una pagina per tipo. Il controllo <b>pagina per pagina</b> apre ogni pagina della sitemap come un visitatore: è più lento ma vede anche i campi mostrati dai modelli del tema (es. JetEngine). Se fai tutti e due, un'immagine resta se almeno uno la trova. Nessuno dei due vede bozze o pagine private: per quelle c'è il controllo con i file.</p>
					<div class="lu3g-sites">
					<?php
					$all_st = LU3G_RP_Shared::status( $job );
					foreach ( $all_st as $site => $st ) {
						$ok     = $st['verified'] >= $st['total'];
						$part   = LU3G_RP_Crawl::progress( $id, $site );
						$in_use = $ok ? LU3G_RP_Shared::in_use_list( $id, $site ) : array();
						?>
						<div class="lu3g-site <?php echo $ok ? 'is-ok' : ''; ?>" data-site="<?php echo esc_attr( $site ); ?>">
							<div class="lu3g-site__head">
								<i aria-hidden="true"></i>
								<div><b><?php echo esc_html( $site ); ?></b>
									<?php if ( $ok ) : ?>
										<span class="lu3g-site__result <?php echo $st['in_use'] ? 'has-used' : ''; ?>"><?php echo esc_html( LU3G_RP_Shared::outcome_text( $st['total'], $st['in_use'], $site ) ); ?></span>
										<small><?php echo esc_html( LU3G_RP_Shared::outcome_meta( $st['file'], $st['date'] ) ); ?></small>
									<?php elseif ( $st['date'] ) : ?>
										<span class="lu3g-site__result">Esito incompleto: controllate <?php echo esc_html( number_format_i18n( $st['verified'] ) ); ?> immagini su <?php echo esc_html( number_format_i18n( $st['total'] ) ); ?>. Ripeti il controllo.</span>
									<?php else : ?>
										<small>Da controllare: scegli uno dei controlli qui sotto.</small>
									<?php endif; ?>
								</div>
							</div>
							<?php if ( 'done' !== $job['status'] ) : ?>
							<div class="lu3g-site__form">
								<?php if ( $part ) : ?>
									<button type="button" class="lu3g-btn lu3g-btn--primary" data-remote-go data-op="step">Riprendi il controllo</button>
									<button type="button" class="lu3g-btn lu3g-btn--ghost" data-remote-go data-op="start">Ricomincia da capo</button>
								<?php else : ?>
									<button type="button" class="lu3g-btn <?php echo $ok ? '' : 'lu3g-btn--primary'; ?>" data-remote-go data-op="start" data-mode="rapido" title="Legge i contenuti dall'API pubblica di WordPress, 50-100 per richiesta"><?php echo $ok ? 'Controllo rapido di nuovo' : 'Controllo rapido'; ?></button>
									<button type="button" class="lu3g-btn lu3g-btn--ghost" data-remote-go data-op="start" data-mode="pagine" title="Apre ogni pagina come un visitatore: vede anche i campi mostrati dai modelli del tema">Pagina per pagina (più lento)</button>
								<?php endif; ?>
							</div>
							<?php $pct = $part ? min( 99, 2 + (int) floor( 97 * $part['pos'] / max( 1, $part['total'] ) ) ) : 0; ?>
							<div class="lu3g-site__progress <?php echo $part ? 'is-paused' : ''; ?>" <?php echo $part ? '' : 'hidden'; ?>><div class="lu3g-bar"><span style="width:<?php echo (int) $pct; ?>%"></span></div><small><?php echo $part ? esc_html( sprintf( 'Controllo fermato il %1$s: lette %2$s pagine di %3$s%4$s. Riprende da qui.', wp_date( 'd/m/Y H:i', $part['updated'] ? $part['updated'] : time() ), number_format_i18n( $part['pos'] ), number_format_i18n( $part['total'] ), $part['found'] ? ', ' . number_format_i18n( $part['found'] ) . ' immagini in uso finora' : '' ) ) : ''; ?></small></div>
							<?php endif; ?>
							<?php if ( $in_use ) : ?>
								<details class="lu3g-more"><summary>Immagini in uso su <?php echo esc_html( $site ); ?> (<?php echo esc_html( number_format_i18n( $st['in_use'] ) ); ?>)</summary>
									<div class="lu3g-table-wrap"><table class="lu3g-table lu3g-table--compact"><thead><tr><th>Allegato</th><th>File</th><th>Trovata</th><th>Dove</th></tr></thead><tbody>
									<?php
									foreach ( $in_use as $r ) {
										echo '<tr><td class="lu3g-muted">#' . (int) $r['attachment_id'] . '</td><td class="lu3g-break">' . esc_html( $r['file'] ) . '</td><td>' . self::badge( 'esatta' === $r['match_type'] ? 'Indirizzo' : 'Nome file', 'esatta' === $r['match_type'] ? 'red' : 'amber' ) . '</td><td class="lu3g-break">' . esc_html( $r['detail'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
									}
									?>
									</tbody></table></div>
									<?php if ( $st['in_use'] > count( $in_use ) ) : ?><p class="lu3g-help">Le altre sono nell'elenco completo, colonna "messaggio", dopo l'eliminazione.</p><?php endif; ?>
								</details>
							<?php endif; ?>
						</div>
						<?php
					}
					?>
					</div>
					<?php
					$all_ok = (bool) $all_st;
					foreach ( $all_st as $st ) {
						$all_ok = $all_ok && $st['verified'] >= $st['total'];
					}
					if ( $all_ok ) {
						$first = reset( $all_st );
						$kept  = count( LU3G_RP_Shared::protected_ids( $id ) );
						echo '<p class="lu3g-sites__total' . ( $kept ? ' has-used' : '' ) . '">' . esc_html( LU3G_RP_Shared::overall_text( (int) $first['total'], $kept ) ) . '</p>';
					}
					?>
					<details class="lu3g-more">
						<summary>Controllo completo con i file (anche bozze e impostazioni)</summary>
						<ol class="lu3g-flow">
							<li><span class="lu3g-flow__n">a</span><div><b>Scarica l'elenco</b> <a class="lu3g-btn" href="<?php echo esc_url( self::export_url( array( 'job' => $id, 'kind' => 'shared' ) ) ); ?>"><?php self::icon( 'download' ); ?>Immagini da verificare (CSV)</a></div></li>
							<li><span class="lu3g-flow__n">b</span><div><b>Sull'altro sito</b><p>LU3G → Rimozione prodotti → Verifica immagini: carica il file e scarica l'esito.</p></div></li>
							<li><span class="lu3g-flow__n">c</span><div><b>Carica qui gli esiti</b>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="lu3g-inline-upload">
								<?php wp_nonce_field( 'lu3g_rp_shared_import' ); ?>
								<input type="hidden" name="action" value="lu3g_rp_shared_import">
								<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
								<input type="file" name="lu3g_rp_results[]" accept=".csv,.xlsx" multiple required <?php disabled( 'done' === $job['status'] ); ?>>
								<button class="lu3g-btn" <?php disabled( 'done' === $job['status'] ); ?>>Carica esiti</button>
							</form></div></li>
						</ol>
					</details>
				</div>
			<?php else : ?>
				<ul class="lu3g-verify">
					<?php
					self::check_item( 'Scelte salvate', $saved );
					if ( $saved && $images && $shared ) {
						self::check_item( 'Altri siti indicati', false, 'Scrivi i domini degli altri siti che usano il bucket e salva.' );
					}
					?>
				</ul>
			<?php endif; ?>
			<?php self::nav( $id, 3, $state['steps'][3][2], $state['steps'][3][2] ? 'Avanti' : 'Completa le verifiche per andare avanti' ); ?>
		</section>
		<?php
	}

	/** Passo 4: cestino. */
	private static function step_4( array $job, array $state, array $counts, bool $locked ): void {
		$id      = (int) $job['id'];
		$ready   = (int) ( $counts['ready'] ?? 0 );
		$trashed = (int) ( $counts['trashed'] ?? 0 );
		$auto_ok = $state['steps'][1][2] && $state['steps'][2][2];
		?>
		<section class="lu3g-card lu3g-step">
			<?php self::step_head( 4, 'Sposta i prodotti nel cestino', 'I prodotti spariscono dal sito e i redirect diventano attivi, ma si può tornare indietro con un clic. Serve per controllare che tutto funzioni prima di eliminare davvero.' ); ?>
			<?php if ( $ready ) : ?>
				<div class="lu3g-go">
					<p class="lu3g-label">Prima di procedere</p>
					<ul class="lu3g-verify">
						<?php
						self::check_item( 'Elenco completo scaricato (passo 1)', $state['steps'][1][2] );
						self::check_item( 'Redirect salvati (passo 2)', $state['steps'][2][2] );
						self::check_item( 'Ho fatto un backup completo del database', null );
						self::check_item( 'Ho provato prima su una copia del sito', null, 'Consigliato soprattutto con migliaia di prodotti.' );
						?>
					</ul>
					<button type="button" class="lu3g-btn lu3g-btn--danger" data-step="trash" disabled <?php echo $auto_ok ? '' : 'data-empty'; ?>>Sposta nel cestino <?php echo esc_html( number_format_i18n( $ready ) ); ?> prodotti</button>
					<?php if ( ! $auto_ok ) : ?>
						<p class="lu3g-help lu3g-warn-text">Completa prima i passi 1 e 2.</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $trashed ) : ?>
				<div class="lu3g-result">
					<p><b><?php echo esc_html( number_format_i18n( $trashed ) ); ?> prodotti sono nel cestino.</b> Ora controlla il sito:</p>
					<ul class="lu3g-verify">
						<?php
						self::check_item( 'Apro qualche indirizzo eliminato e risponde come previsto (redirect o pagina non più disponibile)', null );
						self::check_item( 'Categorie, brand e ricerca del sito funzionano', null );
						?>
					</ul>
					<?php
					$sample = self::sample_paths( $id );
					if ( $sample ) {
						echo '<p class="lu3g-help">Indirizzi da provare: ';
						$links = array();
						foreach ( $sample as $p ) {
							$links[] = '<a href="' . esc_url( home_url( '/' . $p . '/' ) ) . '" target="_blank" rel="noopener">/' . esc_html( $p ) . '/</a>';
						}
						echo implode( ' · ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
					}
					?>
					<div class="lu3g-actions">
						<button type="button" class="lu3g-btn lu3g-btn--ghost" data-step="undo"><?php self::icon( 'undo' ); ?>Qualcosa non va: ripristina tutto</button>
					</div>
				</div>
			<?php endif; ?>
			<?php self::nav( $id, 4, $state['steps'][4][2] ); ?>
		</section>
		<?php
	}

	/** Passo 5: eliminazione definitiva. */
	private static function step_5( array $job, array $state, array $counts, bool $locked ): void {
		$id      = (int) $job['id'];
		$s       = $job['settings'];
		$to_do   = (int) ( $counts['ready'] ?? 0 ) + (int) ( $counts['trashed'] ?? 0 );
		$deleted = (int) ( $counts['deleted'] ?? 0 );
		$images  = ! empty( $s['delete_images'] );
		$auto_ok = $state['steps'][4][2] && $state['steps'][3][2] && (int) ( $counts['trashed'] ?? 0 ) > 0;
		?>
		<section class="lu3g-card lu3g-step lu3g-step--danger">
			<?php self::step_head( 5, 'Elimina definitivamente', 'I prodotti nel cestino vengono eliminati per sempre' . ( $images ? ', con le immagini che nessuno usa più' : '' ) . '. Questo passo non si può annullare.' ); ?>
			<?php if ( 'done' === $job['status'] ) : ?>
				<div class="lu3g-result lu3g-result--ok">
					<p><b>Lavoro completato.</b> <?php echo esc_html( number_format_i18n( $deleted ) ); ?> prodotti eliminati. Gli eventuali errori e le immagini tenute sono nella colonna "messaggio" dell'elenco completo.</p>
					<div class="lu3g-actions">
						<a class="lu3g-btn" href="<?php echo esc_url( self::export_url( array( 'job' => $id, 'kind' => 'items' ) ) ); ?>"><?php self::icon( 'download' ); ?>Elenco completo</a>
						<a class="lu3g-btn" href="<?php echo esc_url( self::export_url( array( 'job' => $id, 'kind' => 'images' ) ) ); ?>"><?php self::icon( 'download' ); ?>Immagini eliminate</a>
					</div>
					<p class="lu3g-help">Nelle prossime settimane controlla in Search Console le pagine non trovate e il traffico organico.</p>
				</div>
			<?php elseif ( $to_do ) : ?>
				<div class="lu3g-go">
					<p class="lu3g-label">Prima di procedere</p>
					<ul class="lu3g-verify">
						<?php
						self::check_item( 'Prodotti nel cestino e sito controllato (passo 4)', $state['steps'][4][2] && (int) ( $counts['trashed'] ?? 0 ) > 0 );
						if ( $images ) {
							self::check_item( 'Immagini verificate (passo 3)', $state['steps'][3][2], '' !== $state['gate'] ? $state['gate'] : '' );
						}
						self::check_item( 'Il backup del database è recente', null );
						self::check_item( 'Ho controllato il sito con i prodotti nel cestino e va tutto bene', null );
						?>
					</ul>
					<div class="lu3g-confirm">
						<label for="lu3g-rp-confirm">Per confermare scrivi <code>ELIMINA</code></label>
						<input type="text" id="lu3g-rp-confirm" class="lu3g-input" autocomplete="off" data-word="ELIMINA">
						<button type="button" class="lu3g-btn lu3g-btn--danger" data-step="delete" disabled <?php echo $auto_ok ? '' : 'data-empty'; ?>>Elimina <?php echo esc_html( number_format_i18n( $to_do ) ); ?> prodotti per sempre</button>
					</div>
					<?php if ( ! $auto_ok ) : ?>
						<p class="lu3g-help lu3g-warn-text">Completa prima i passi precedenti: prima il cestino, poi l'eliminazione.</p>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<p class="lu3g-muted">Nessun prodotto da eliminare.</p>
			<?php endif; ?>
			<?php self::nav( $id, 5 ); ?>
		</section>
		<?php
	}

	/** Alcuni indirizzi del lavoro nel cestino, da aprire per controllo. */
	private static function sample_paths( int $job_id ): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT path FROM ' . LU3G_RP_DB::items() . " WHERE job_id = %d AND status = 'trashed' AND path <> '' ORDER BY redirect_code DESC, id LIMIT 4", $job_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ---------------------------------------------------------------- Verifica immagini (sull'altro sito) */

	private static function page_checks(): void {
		$checks = LU3G_RP_Shared::checks();
		?>
		<div class="lu3g-grid lu3g-grid--2">
			<section class="lu3g-card">
				<header class="lu3g-card__head"><div><h3>Verifica immagini di un altro sito</h3><p>Per quando un altro sito che usa lo stesso bucket S3 deve eliminare delle immagini.</p></div></header>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="lu3g-form">
					<?php wp_nonce_field( 'lu3g_rp_check_upload' ); ?>
					<input type="hidden" name="action" value="lu3g_rp_check_upload">
					<?php self::drop( 'lu3g_rp_file', 'File "immagini da verificare"', 'Il CSV scaricato dal lavoro sull\'altro sito' ); ?>
					<button class="lu3g-btn lu3g-btn--primary">Carica e avvia la verifica</button>
				</form>
			</section>
			<section class="lu3g-card lu3g-card--soft">
				<header class="lu3g-card__head"><div><h3>Cosa controlla</h3><p>Solo letture: questo sito non viene modificato.</p></div></header>
				<ul class="lu3g-list">
					<li>Contenuti di pagine, articoli, prodotti e ogni altro tipo</li>
					<li>Campi personalizzati: Elementor, JetEngine, ACF, gallerie</li>
					<li>Opzioni del tema e dei widget, campi dei termini</li>
					<li>Tabella di WP Offload Media (siti clonati)</li>
				</ul>
				<p class="lu3g-help">Un'immagine è "in uso" se si trova lo stesso indirizzo o anche solo lo stesso nome di file, misure escluse: nel dubbio si tiene.</p>
			</section>
		</div>
		<section class="lu3g-card lu3g-card--flush">
			<header class="lu3g-card__head"><div><h3>Verifiche</h3></div><span class="lu3g-count"><?php echo esc_html( (string) count( $checks ) ); ?></span></header>
			<?php
			if ( ! $checks ) {
				echo '<div class="lu3g-empty"><span class="lu3g-empty__icon" aria-hidden="true"></span><p>Nessuna verifica.</p></div>';
			} else {
				echo '<div class="lu3g-table-wrap"><table class="lu3g-table"><thead><tr><th>#</th><th>Immagini di</th><th>File</th><th>Data</th><th class="num">Immagini</th><th class="num">In uso qui</th><th>Stato</th></tr></thead><tbody>';
				foreach ( $checks as $c ) {
					$sum = (array) json_decode( (string) $c['summary'], true );
					$st  = self::status_label( (string) $c['status'] );
					echo '<tr><td class="lu3g-muted">' . (int) $c['id'] . '</td><td><a class="lu3g-strong" href="' . esc_url( self::url( array( 'check' => (int) $c['id'] ) ) ) . '">' . esc_html( $c['source_site'] ? LU3G_RP_Shared::host( $c['source_site'] ) : '—' ) . '</a></td><td>' . esc_html( $c['file_name'] ) . '</td><td>' . esc_html( mysql2date( 'd/m/Y H:i', $c['created'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ) . '</td><td class="num">' . esc_html( number_format_i18n( (int) ( $sum['found'] ?? 0 ) ) ) . '</td><td>' . self::badge( 'done' === $c['status'] ? 'Finita' : $st[0], 'done' === $c['status'] ? 'green' : $st[1] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo '</tbody></table></div>';
			}
			?>
		</section>
		<?php
	}

	private static function page_check( array $check ): void {
		$id   = (int) $check['id'];
		$sum  = $check['summary'];
		$done = 'done' === $check['status'];
		?>
		<div class="lu3g-rp-runner" data-step-target="check" data-id="<?php echo esc_attr( (string) $id ); ?>" data-status="<?php echo esc_attr( $check['status'] ); ?>">
			<div class="lu3g-stats">
				<?php
				self::stat( 'Immagini da verificare', number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) );
				self::stat( 'In uso su questo sito', number_format_i18n( (int) ( $sum['found'] ?? 0 ) ), ( (int) ( $sum['found'] ?? 0 ) ) ? 'warn' : 'accent', 'found' );
				self::stat( 'Non usate qui', $done ? number_format_i18n( (int) ( $sum['total'] ?? 0 ) - (int) ( $sum['found'] ?? 0 ) ) : '…', 'info' );
				?>
			</div>
			<?php self::progress_card(); ?>
			<section class="lu3g-card">
				<header class="lu3g-card__head"><div><h3>Esito</h3><p><?php echo $done ? 'Verifica finita: scarica l\'esito e caricalo nel lavoro sul sito che elimina i prodotti.' : 'La verifica parte da sola e lavora a blocchi: lascia aperta la pagina.'; ?></p></div><?php echo self::badge( $done ? 'Finita' : 'In corso', $done ? 'green' : 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></header>
				<?php if ( $done ) : ?>
					<div class="lu3g-actions">
						<a class="lu3g-btn lu3g-btn--primary" href="<?php echo esc_url( self::export_url( array( 'check' => $id, 'kind' => 'check' ) ) ); ?>"><?php self::icon( 'download' ); ?>Scarica l'esito (CSV)</a>
					</div>
					<?php
					$sample = LU3G_RP_Shared::found_sample( $id );
					if ( $sample ) {
						echo '<h4 class="lu3g-h4">Immagini in uso qui <span class="lu3g-count">' . (int) $sum['found'] . '</span></h4>';
						echo '<div class="lu3g-table-wrap"><table class="lu3g-table lu3g-table--compact"><thead><tr><th>Allegato</th><th>File</th><th>Corrispondenza</th><th>Dove</th></tr></thead><tbody>';
						foreach ( $sample as $r ) {
							echo '<tr><td class="lu3g-muted">#' . (int) $r['attachment_id'] . '</td><td class="lu3g-break"><a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener">' . esc_html( basename( (string) $r['url'] ) ) . '</a></td><td>' . self::badge( 'esatta' === $r['match_type'] ? 'Indirizzo' : 'Nome file', 'esatta' === $r['match_type'] ? 'red' : 'amber' ) . '</td><td class="lu3g-break">' . esc_html( $r['where_found'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
						}
						echo '</tbody></table></div>';
						if ( (int) $sum['found'] > count( $sample ) ) {
							echo '<p class="lu3g-help">Le altre sono nel file dell\'esito.</p>';
						}
					} else {
						echo '<p class="lu3g-note lu3g-note--ok">Nessuna di queste immagini è usata su questo sito.</p>';
					}
					?>
				<?php else : ?>
					<button type="button" class="lu3g-btn lu3g-btn--primary" data-step="scan">Avvia la verifica</button>
				<?php endif; ?>
			</section>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-delete-row">
				<?php wp_nonce_field( 'lu3g_rp_check_delete' ); ?>
				<input type="hidden" name="action" value="lu3g_rp_check_delete">
				<input type="hidden" name="check" value="<?php echo esc_attr( (string) $id ); ?>">
				<button class="button-link button-link-delete">Togli questa verifica dall'elenco</button>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------- Guida */

	/** Guida per chi usa il plugin sul sito (per chi lo sviluppa c'è il README). */
	private static function guide(): void {
		?>
		<section class="lu3g-card lu3g-guide" id="lu3g-rp-guida">
			<header class="lu3g-card__head"><div><h3><?php esc_html_e( 'Come funziona', 'lu3g-rimozione-prodotti' ); ?></h3><p><?php esc_html_e( 'Leggila prima di usare il plugin su un sito in produzione.', 'lu3g-rimozione-prodotti' ); ?></p></div></header>
			<div class="lu3g-alert lu3g-alert--warn lu3g-alert--inline"><span class="lu3g-alert__icon" aria-hidden="true"></span><div>
				<b><?php esc_html_e( 'Prima di iniziare', 'lu3g-rimozione-prodotti' ); ?></b>
				<ul>
					<li><?php esc_html_e( 'Fai un backup completo del database (e, se puoi, provalo prima su una copia del sito).', 'lu3g-rimozione-prodotti' ); ?></li>
					<li><?php esc_html_e( 'Se hai accesso a Search Console, esporta le pagine prodotto con clic o link esterni degli ultimi 12 mesi: servono al passo 2.', 'lu3g-rimozione-prodotti' ); ?></li>
					<li><?php esc_html_e( 'Caricare il file e guardare l\'anteprima non modifica nulla: si può sempre provare.', 'lu3g-rimozione-prodotti' ); ?></li>
				</ul>
			</div></div>
			<ol class="lu3g-guide__steps">
				<li>
					<h4><?php esc_html_e( 'Carica l\'elenco e controlla l\'anteprima', 'lu3g-rimozione-prodotti' ); ?></h4>
					<p><?php esc_html_e( 'Un file Excel (.xlsx, viene letto il primo foglio) o .csv con una colonna di ID prodotto, con intestazione "ID". Se la colonna ha un altro nome, scrivi la lettera (A, B, …). Righe vuote, testi e ID ripetuti vengono ignorati.', 'lu3g-rimozione-prodotti' ); ?></p>
					<p><?php esc_html_e( 'Il plugin legge ogni prodotto senza toccarlo e ti dice quanti sono, quali ID non esistono o non sono prodotti e quali brand e collezioni resterebbero senza prodotti. Quelle pagine vanno poi tolte a mano da menu e link. Scarica subito "Elenco completo": è il backup di indirizzi e dati dei prodotti.', 'lu3g-rimozione-prodotti' ); ?></p>
				</li>
				<li>
					<h4><?php esc_html_e( 'Scegli i redirect', 'lu3g-rimozione-prodotti' ); ?></h4>
					<p><?php esc_html_e( 'Per un prodotto eliminato senza sostituto, Google consiglia il codice 410 ("rimosso definitivamente"): la pagina esce dall\'indice senza penalizzare il sito. Mandare migliaia di prodotti alla home o a una categoria generica non aiuta, perché Google li tratta come errori.', 'lu3g-rimozione-prodotti' ); ?></p>
					<p><?php esc_html_e( 'Per le pagine che hanno ancora visite o link da altri siti conviene invece un 301 verso la pagina più vicina: incolla i loro indirizzi nel riquadro "Indirizzi con traffico". Il plugin sceglie da solo la collezione, se resta con prodotti, altrimenti il brand, altrimenti la categoria. I redirect si salvano in Rank Math → Redirezioni; senza Rank Math li gestisce il plugin, che in quel caso deve restare attivo.', 'lu3g-rimozione-prodotti' ); ?></p>
				</li>
				<li>
					<h4><?php esc_html_e( 'Verifica le immagini sugli altri siti del bucket', 'lu3g-rimozione-prodotti' ); ?></h4>
					<p><?php esc_html_e( 'Se le immagini sono su un bucket S3 usato anche da altri siti, un\'immagine di questo sito può comparire anche là. Indica gli altri siti nel riquadro "Immagini sul bucket condiviso" del lavoro, scarica "Immagini da verificare" e caricalo su ogni altro sito in LU3G → Rimozione prodotti → Verifica immagini (il plugin si installa da LU3G Hub e lì non serve WooCommerce).', 'lu3g-rimozione-prodotti' ); ?></p>
					<p><?php esc_html_e( 'La verifica cerca indirizzo e nome del file in contenuti, Elementor, JetEngine, opzioni e WP Offload Media, senza modificare nulla. Riporta l\'esito di ogni sito nel lavoro: finché manca anche un solo sito, l\'eliminazione delle immagini resta bloccata, e le immagini in uso altrove non vengono mai eliminate.', 'lu3g-rimozione-prodotti' ); ?></p>
				</li>
				<li>
					<h4><?php esc_html_e( 'Sposta nel cestino', 'lu3g-rimozione-prodotti' ); ?></h4>
					<p><?php esc_html_e( 'Si fa sempre prima dell\'eliminazione: i prodotti vanno nel cestino e i redirect diventano attivi. Controlla il sito (qualche indirizzo eliminato, le categorie, la ricerca). Se qualcosa non va, "Ripristina tutto" rimette tutti i prodotti com\'erano e toglie i redirect creati.', 'lu3g-rimozione-prodotti' ); ?></p>
				</li>
				<li>
					<h4><?php esc_html_e( 'Elimina definitivamente', 'lu3g-rimozione-prodotti' ); ?></h4>
					<p><?php esc_html_e( 'Quando è tutto a posto, vai al passo 5, spunta le verifiche e scrivi ELIMINA. Se hai scelto di eliminare le immagini, vengono eliminate anche le immagini che nessun altro contenuto usa, né qui né sugli altri siti verificati. Se le immagini sono su S3 con un plugin di offload, vengono tolte anche dal bucket. Questo passo non si può annullare.', 'lu3g-rimozione-prodotti' ); ?></p>
				</li>
			</ol>
			<div class="lu3g-faq">
				<details><summary><?php esc_html_e( 'Si è interrotto a metà?', 'lu3g-rimozione-prodotti' ); ?></summary><p><?php esc_html_e( 'Riapri il lavoro e premi di nuovo il pulsante: riprende dal punto in cui si era fermato. Se il server va in timeout, abbassa "Prodotti per blocco".', 'lu3g-rimozione-prodotti' ); ?></p></details>
				<details><summary><?php esc_html_e( 'Un prodotto è in errore?', 'lu3g-rimozione-prodotti' ); ?></summary><p><?php esc_html_e( 'Se il redirect non si salva, il prodotto non viene toccato. Il motivo è nella colonna "messaggio" dell\'elenco completo.', 'lu3g-rimozione-prodotti' ); ?></p></details>
				<details><summary><?php esc_html_e( 'Perché un\'immagine non è stata eliminata?', 'lu3g-rimozione-prodotti' ); ?></summary><p><?php esc_html_e( 'Perché è usata da un altro prodotto di questo sito o è risultata in uso su un altro sito del bucket. Il dettaglio è nella colonna "messaggio" dell\'elenco completo.', 'lu3g-rimozione-prodotti' ); ?></p></details>
				<details><summary><?php esc_html_e( 'Dopo la rimozione', 'lu3g-rimozione-prodotti' ); ?></summary><p><?php esc_html_e( 'Nelle settimane successive controlla in Search Console le pagine non trovate e il traffico organico. La sitemap di Rank Math si aggiorna da sola.', 'lu3g-rimozione-prodotti' ); ?></p></details>
			</div>
		</section>
		<?php
	}

	/* ---------------------------------------------------------------- Pezzi dell'interfaccia */

	private static function progress_card(): void {
		?>
		<section class="lu3g-card lu3g-progress" hidden>
			<header class="lu3g-card__head"><div><h3 class="lu3g-progress__title">Lavoro in corso</h3><p class="lu3g-progress__sub">Lascia aperta questa pagina finché non finisce. Se la chiudi, riprende da dove era arrivato quando premi di nuovo il pulsante.</p></div><span class="lu3g-progress__num"></span></header>
			<div class="lu3g-bar"><span style="width:0%"></span></div>
			<ul class="lu3g-log"></ul>
		</section>
		<?php
	}

	private static function stat( string $label, string $value, string $tone = '', string $key = '' ): void {
		echo '<div class="lu3g-stat' . ( $tone ? ' is-' . esc_attr( $tone ) : '' ) . '"><span>' . esc_html( $label ) . '</span><strong' . ( $key ? ' data-count="' . esc_attr( $key ) . '"' : '' ) . '>' . esc_html( $value ) . '</strong></div>';
	}

	private static function drop( string $name, string $label, string $hint ): void {
		?>
		<label class="lu3g-drop">
			<input type="file" name="<?php echo esc_attr( $name ); ?>" accept=".xlsx,.csv,.txt" required>
			<span class="lu3g-drop__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M12 16V4m0 0-4.5 4.5M12 4l4.5 4.5M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
			<span class="lu3g-drop__text"><b><?php echo esc_html( $label ); ?></b><small data-default="<?php echo esc_attr( $hint ); ?>"><?php echo esc_html( $hint ); ?></small></span>
		</label>
		<?php
	}

	private static function icon( string $name ): void {
		$paths = array(
			'download' => 'M10 3v10m0 0-4-4m4 4 4-4M4 15v1a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-1',
			'undo'     => 'M7 5 3 9l4 4M3 9h9a5 5 0 0 1 0 10h-2',
		);
		echo '<svg class="lu3g-ico" viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="' . esc_attr( $paths[ $name ] ?? '' ) . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	}

	private static function export_url( array $args ): string {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'lu3g_rp_export' ), $args ), admin_url( 'admin-post.php' ) ), 'lu3g_rp_export' );
	}

	/** Opzione a scheda (radio). */
	private static function opt( string $name, string $value, string $current, string $title, string $desc, bool $disabled = false ): void {
		printf(
			'<label class="lu3g-opt%6$s"><input type="radio" name="%1$s" value="%2$s" %3$s %4$s><span><b>%5$s</b><small>%7$s</small></span></label>',
			esc_attr( $name ),
			esc_attr( $value ),
			checked( $current, $value, false ),
			disabled( $disabled, true, false ),
			esc_html( $title ),
			$disabled ? ' is-disabled' : '',
			esc_html( $disabled ? 'Non disponibile su questo sito.' : $desc )
		);
	}

	private static function badge( string $text, string $color ): string {
		return '<span class="lu3g-badge lu3g-badge--' . esc_attr( $color ) . '">' . esc_html( $text ) . '</span>';
	}
}
