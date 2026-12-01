<?php
/**
 * wp-admin → LU3G → Rimozione prodotti (menu di LU3G Hub).
 *
 * Elenco dei lavori, caricamento del file, anteprima con riepilogo, impostazioni dei redirect,
 * export di sicurezza, esecuzione a blocchi e annullamento (solo per il cestino).
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Admin {

	const SLUG = 'lu3g-rimozione-prodotti';
	const CAP  = 'manage_woocommerce';

	public static function init(): void {
		// priorità 20: il menu LU3G di LU3G Hub (priorità 10) esiste già
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_lu3g_rp_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_lu3g_rp_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_lu3g_rp_delete_job', array( __CLASS__, 'handle_delete_job' ) );
		add_action( 'admin_post_lu3g_rp_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'wp_ajax_lu3g_rp_step', array( __CLASS__, 'ajax_step' ) );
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
			add_submenu_page( 'lu3g-hub', $title, __( 'Rimozione prodotti', 'lu3g-rimozione-prodotti' ), self::CAP, self::SLUG, array( __CLASS__, 'page' ) );
		} else {
			$svg = (string) file_get_contents( LU3G_RP_PATH . 'assets/lu3g-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			add_menu_page( $title, $title, self::CAP, self::SLUG, array( __CLASS__, 'page' ), 'data:image/svg+xml;base64,' . base64_encode( $svg ), 58 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Apri</a>' );
		return $links;
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'lu3g-rp-admin', LU3G_RP_URL . 'assets/admin.css', array(), LU3G_RP_VERSION );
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
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Non hai il permesso di farlo.', 403 );
		}
		check_admin_referer( $nonce_action );
	}

	/* ---------------------------------------------------------------- Azioni */

	public static function handle_upload(): void {
		self::check( 'lu3g_rp_upload' );
		$f = $_FILES['lu3g_rp_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			self::back( array( 'msg' => 'upload' ) );
		}
		$column = sanitize_text_field( wp_unslash( $_POST['lu3g_rp_column'] ?? 'auto' ) );
		$res    = LU3G_RP_Reader::read( $f['tmp_name'], sanitize_file_name( $f['name'] ), $column );
		if ( is_wp_error( $res ) ) {
			set_transient( 'lu3g_rp_error_' . get_current_user_id(), $res->get_error_message(), 300 );
			self::back( array( 'msg' => 'error' ) );
		}
		if ( ! $res['ids'] ) {
			set_transient( 'lu3g_rp_error_' . get_current_user_id(), 'Nella colonna ' . $res['column'] . ' non ci sono ID numerici.', 300 );
			self::back( array( 'msg' => 'error' ) );
		}
		$job = LU3G_RP_Jobs::create( sanitize_file_name( $f['name'] ), $res['ids'] );
		$job_data            = LU3G_RP_Jobs::get( $job );
		$summary             = $job_data['summary'];
		$summary['column']   = $res['column'];
		$summary['rows']     = $res['rows'];
		$summary['skipped']  = $res['skipped'];
		$summary['dupes']    = $res['dupes'];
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
		$s['redirect_mode']  = in_array( $p['redirect_mode'] ?? '', array( 'gone', 'list', 'all' ), true ) ? $p['redirect_mode'] : 'list';
		$s['keep_urls']      = sanitize_textarea_field( (string) ( $p['keep_urls'] ?? '' ) );
		$s['fallback']       = esc_url_raw( trim( (string) ( $p['fallback'] ?? '' ) ) );
		$s['store']          = in_array( $p['store'] ?? '', array( 'rankmath', 'plugin', 'none' ), true ) ? $p['store'] : 'plugin';
		$s['mode']           = 'delete' === ( $p['mode'] ?? '' ) ? 'delete' : 'trash';
		$s['delete_images']  = empty( $p['delete_images'] ) ? 0 : 1;
		$s['batch']          = max( 1, min( 200, absint( $p['batch'] ?? 20 ) ) );
		$s['brand_tax']      = sanitize_key( (string) ( $p['brand_tax'] ?? '' ) );
		$s['collection_tax'] = sanitize_key( (string) ( $p['collection_tax'] ?? '' ) );
		LU3G_RP_Jobs::update( $id, array( 'settings' => $s ) );
		if ( 'analyzing' !== $job['status'] ) {
			LU3G_RP_Jobs::compute_redirects( $id );
		}
		self::back( array( 'job' => $id, 'msg' => 'saved' ) );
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
		LU3G_RP_Jobs::export_csv( absint( $_GET['job'] ?? 0 ), $kind );
	}

	public static function ajax_step(): void {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'lu3g_rp_step', 'nonce', false ) ) {
			wp_send_json_error( array( 'error' => 'Sessione scaduta o permessi insufficienti: ricarica la pagina.' ), 403 );
		}
		$id   = absint( $_POST['job'] ?? 0 );
		$step = sanitize_key( (string) ( $_POST['step'] ?? '' ) );
		$job  = LU3G_RP_Jobs::get( $id );
		if ( ! $job ) {
			wp_send_json_error( array( 'error' => 'Lavoro non trovato.' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( 'analyze' === $step ) {
			$res = LU3G_RP_Jobs::analyze_batch( $id );
		} elseif ( 'run' === $step ) {
			$res = LU3G_RP_Jobs::run_batch( $id );
		} elseif ( 'undo' === $step ) {
			if ( 'delete' === $job['settings']['mode'] && 'done' === $job['status'] ) {
				wp_send_json_error( array( 'error' => 'L\'eliminazione definitiva non si può annullare.' ) );
			}
			$res = LU3G_RP_Jobs::undo_batch( $id );
		} else {
			wp_send_json_error( array( 'error' => 'Passo sconosciuto.' ) );
		}
		if ( ! empty( $res['error'] ) ) {
			wp_send_json_error( $res );
		}
		wp_send_json_success( $res );
	}

	private static function back( array $args = array() ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/* ---------------------------------------------------------------- Pagine */

	public static function page(): void {
		echo '<div class="wrap lu3g-admin lu3g-rp">';
		$job_id = absint( $_GET['job'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job    = $job_id ? LU3G_RP_Jobs::get( $job_id ) : null;
		self::notices();
		if ( ! function_exists( 'wc_get_product' ) ) {
			echo '<div class="notice notice-error"><p>WooCommerce non è attivo: il plugin non può fare nulla.</p></div>';
		}
		if ( $job ) {
			self::page_job( $job );
		} else {
			self::page_list();
		}
		echo '<p class="lu3g-foot">LU3G Rimozione Prodotti ' . esc_html( LU3G_RP_VERSION ) . ' · LU3G Agenzia Web</p></div>';
	}

	private static function notices(): void {
		$msg = sanitize_key( (string) ( $_GET['msg'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'saved' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>Impostazioni salvate e redirect ricalcolati.</p></div>';
		} elseif ( 'upload' === $msg ) {
			echo '<div class="notice notice-error"><p>Caricamento non riuscito: riprova con un file .xlsx o .csv.</p></div>';
		} elseif ( 'error' === $msg ) {
			$e = get_transient( 'lu3g_rp_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $e ? $e : 'Errore nella lettura del file.' ) . '</p></div>';
		}
	}

	private static function head( string $title, string $back = '' ): void {
		echo '<header class="lu3g-head"><h1 class="lu3g-head__title">';
		if ( $back ) {
			echo '<a class="lu3g-back" href="' . esc_url( $back ) . '" aria-label="Indietro">←</a>';
		}
		echo esc_html( $title ) . '</h1><div class="lu3g-head__brand"><span class="lu3g-logo"></span>LU3G</div></header>';
	}

	private static function status_label( string $status ): array {
		$map = array(
			'analyzing' => array( __( 'Anteprima in corso', 'lu3g-rimozione-prodotti' ), 'blue' ),
			'ready'     => array( __( 'Pronto', 'lu3g-rimozione-prodotti' ), 'green' ),
			'running'   => array( __( 'In esecuzione', 'lu3g-rimozione-prodotti' ), 'amber' ),
			'trashed'   => array( __( 'Nel cestino', 'lu3g-rimozione-prodotti' ), 'amber' ),
			'done'      => array( __( 'Completato', 'lu3g-rimozione-prodotti' ), 'grey' ),
		);
		return $map[ $status ] ?? array( $status, 'grey' );
	}

	private static function page_list(): void {
		self::head( __( 'Rimozione massiva prodotti', 'lu3g-rimozione-prodotti' ) );
		$offload = LU3G_RP_Media::offload();
		?>
		<div class="lu3g-cols">
			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2>Nuovo elenco</h2></header>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'lu3g_rp_upload' ); ?>
					<input type="hidden" name="action" value="lu3g_rp_upload">
					<p><label class="lu3g-label" for="lu3g_rp_file">File con gli ID dei prodotti (.xlsx o .csv)</label>
					<input type="file" id="lu3g_rp_file" name="lu3g_rp_file" accept=".xlsx,.csv,.txt" required></p>
					<p><label class="lu3g-label" for="lu3g_rp_column">Colonna degli ID</label>
					<input type="text" id="lu3g_rp_column" name="lu3g_rp_column" value="auto" class="small-text">
					<span class="lu3g-help">"auto" cerca la colonna con intestazione ID. Altrimenti scrivi la lettera (A, B, …) o l'intestazione esatta.</span></p>
					<p><button class="button button-primary">Carica e prepara l'anteprima</button></p>
					<p class="lu3g-help">Caricare il file non modifica niente: prima si vede l'anteprima, poi si decide.</p>
				</form>
			</section>
			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2>Ambiente</h2></header>
				<?php
				self::kv( __( 'WooCommerce', 'lu3g-rimozione-prodotti' ), function_exists( 'wc_get_product' ) ? self::badge( __( 'Attivo', 'lu3g-rimozione-prodotti' ), 'green' ) : self::badge( __( 'Non attivo', 'lu3g-rimozione-prodotti' ), 'red' ) );
				self::kv( __( 'Redirezioni Rank Math', 'lu3g-rimozione-prodotti' ), LU3G_RP_Redirects::rank_math_available() ? self::badge( __( 'Disponibili', 'lu3g-rimozione-prodotti' ), 'green' ) : self::badge( __( 'Non disponibili: redirect gestiti dal plugin', 'lu3g-rimozione-prodotti' ), 'amber' ) );
				self::kv( __( 'Immagini su storage esterno', 'lu3g-rimozione-prodotti' ), $offload ? self::badge( $offload[0], 'green' ) . '<span class="lu3g-help">Eliminando un\'immagine da WordPress, ' . esc_html( $offload[0] ) . ' la toglie anche dal bucket.</span>' : self::badge( __( 'Nessun plugin di offload riconosciuto', 'lu3g-rimozione-prodotti' ), 'amber' ) . '<span class="lu3g-help">Le immagini verranno eliminate da WordPress; se i file sono su S3 senza un plugin di offload, resteranno nel bucket. A fine lavoro c\'è l\'elenco dei file da scaricare.</span>' );
				?>
			</section>
		</div>
		<?php self::guide( ! LU3G_RP_Jobs::all() ); ?>
		<section class="lu3g-card lu3g-card--flush">
			<header class="lu3g-card__head lu3g-pad"><h2>Lavori</h2></header>
			<?php
			$jobs = LU3G_RP_Jobs::all();
			if ( ! $jobs ) {
				echo '<p class="lu3g-empty">Nessun elenco caricato.</p>';
			} else {
				echo '<table class="widefat striped lu3g-table"><thead><tr><th>#</th><th>File</th><th>Caricato</th><th>ID</th><th>Stato</th></tr></thead><tbody>';
				foreach ( $jobs as $j ) {
					$sum = (array) json_decode( (string) $j['summary'], true );
					$st  = self::status_label( (string) $j['status'] );
					echo '<tr><td>' . (int) $j['id'] . '</td><td><a class="lu3g-strong" href="' . esc_url( self::url( array( 'job' => (int) $j['id'] ) ) ) . '">' . esc_html( $j['file_name'] ) . '</a></td><td>' . esc_html( mysql2date( 'd/m/Y H:i', $j['created'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ) . '</td><td>' . self::badge( $st[0], $st[1] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo '</tbody></table>';
			}
			?>
		</section>
		<?php
	}

	private static function page_job( array $job ): void {
		$id     = (int) $job['id'];
		$s      = $job['settings'];
		$sum    = $job['summary'];
		$counts = LU3G_RP_Jobs::counts( $id );
		$st     = self::status_label( (string) $job['status'] );
		$locked = in_array( $job['status'], array( 'running', 'done' ), true );
		self::head( $job['file_name'], self::url() );

		$n = function ( string $k ) use ( $counts ) {
			return (int) ( $counts[ $k ] ?? 0 );
		};
		?>
		<div class="lu3g-rp-job" data-job="<?php echo esc_attr( (string) $id ); ?>" data-status="<?php echo esc_attr( $job['status'] ); ?>">

		<div class="lu3g-stats">
			<div class="lu3g-stat"><span>ID nel file</span><strong><?php echo esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ); ?></strong></div>
			<div class="lu3g-stat"><span>Prodotti da rimuovere</span><strong data-count="ready"><?php echo esc_html( number_format_i18n( $n( 'ready' ) ) ); ?></strong></div>
			<div class="lu3g-stat <?php echo ( $n( 'missing' ) + $n( 'not_product' ) ) ? 'is-warn' : ''; ?>"><span>Non trovati o non prodotti</span><strong data-count="skip"><?php echo esc_html( number_format_i18n( $n( 'missing' ) + $n( 'not_product' ) ) ); ?></strong></div>
			<div class="lu3g-stat is-info"><span>Nel cestino / eliminati</span><strong data-count="done"><?php echo esc_html( number_format_i18n( $n( 'trashed' ) ) . ' / ' . number_format_i18n( $n( 'deleted' ) ) ); ?></strong></div>
			<div class="lu3g-stat <?php echo $n( 'error' ) ? 'is-warn' : ''; ?>"><span>Errori</span><strong data-count="error"><?php echo esc_html( number_format_i18n( $n( 'error' ) ) ); ?></strong></div>
		</div>

		<p class="lu3g-rp-guide-link"><a href="<?php echo esc_url( self::url() . '#lu3g-rp-guida' ); ?>"><?php esc_html_e( 'Come funziona: la guida passo per passo', 'lu3g-rimozione-prodotti' ); ?> →</a></p>

		<section class="lu3g-card lu3g-rp-progress" hidden>
			<header class="lu3g-card__head"><h2 class="lu3g-rp-progress__title">Lavoro in corso</h2><span class="lu3g-rp-progress__num"></span></header>
			<progress max="100" value="0"></progress>
			<p class="lu3g-help">Lascia aperta questa pagina finché non finisce. Se la chiudi, il lavoro si ferma e riprende da dove era arrivato quando torni e premi di nuovo il pulsante.</p>
			<ul class="lu3g-rp-log"></ul>
		</section>

		<?php if ( 'analyzing' === $job['status'] ) : ?>
			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2>Anteprima</h2><?php echo self::badge( $st[0], $st[1] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></header>
				<p>Letti <?php echo esc_html( number_format_i18n( (int) ( $sum['total'] ?? 0 ) ) ); ?> ID dalla colonna <strong><?php echo esc_html( (string) ( $sum['column'] ?? '' ) ); ?></strong><?php echo ! empty( $sum['dupes'] ) ? esc_html( ' (' . (int) $sum['dupes'] . ' duplicati ignorati)' ) : ''; ?><?php echo ! empty( $sum['skipped'] ) ? esc_html( ', ' . (int) $sum['skipped'] . ' righe senza un ID numerico ignorate' ) : ''; ?>.</p>
				<p>L'anteprima legge ogni prodotto (indirizzo, brand, collezione, categoria, immagini) senza modificare nulla.</p>
				<p><button type="button" class="button button-primary" data-step="analyze">Avvia l'anteprima</button></p>
			</section>
		<?php else : ?>

			<div class="lu3g-cols">
				<section class="lu3g-card">
					<header class="lu3g-card__head"><h2>Riepilogo</h2><?php echo self::badge( $st[0], $st[1] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></header>
					<?php
					self::kv( __( 'Redirect 301', 'lu3g-rimozione-prodotti' ), esc_html( number_format_i18n( (int) ( $sum['codes']['301'] ?? 0 ) ) ) . '<span class="lu3g-help">verso collezione, brand o categoria che restano con prodotti</span>' );
					self::kv( __( 'Codice 410', 'lu3g-rimozione-prodotti' ), esc_html( number_format_i18n( (int) ( $sum['codes']['410'] ?? 0 ) ) ) . '<span class="lu3g-help">"rimosso definitivamente": Google toglie la pagina dall\'indice</span>' );
					if ( isset( $sum['keep_total'] ) ) {
						self::kv( __( 'Indirizzi con traffico', 'lu3g-rimozione-prodotti' ), esc_html( (int) $sum['keep_matched'] . ' trovati nell\'elenco su ' . (int) $sum['keep_total'] . ' indicati' ) );
					}
					self::kv( __( 'Prodotti con immagini', 'lu3g-rimozione-prodotti' ), esc_html( number_format_i18n( (int) ( $sum['images'] ?? 0 ) ) ) );
					?>
					<p class="lu3g-rp-actions">
						<a class="button" href="<?php echo esc_url( self::export_url( $id, 'items' ) ); ?>">Scarica elenco completo (CSV)</a>
						<a class="button" href="<?php echo esc_url( self::export_url( $id, 'redirect' ) ); ?>">Scarica redirect (CSV)</a>
						<?php if ( $n( 'deleted' ) ) : ?>
							<a class="button" href="<?php echo esc_url( self::export_url( $id, 'images' ) ); ?>">Scarica immagini eliminate (CSV)</a>
						<?php endif; ?>
					</p>
					<p class="lu3g-help">Scarica l'elenco completo <strong>prima</strong> di eseguire: dopo l'eliminazione definitiva indirizzi e dati dei prodotti non sono più recuperabili.</p>
				</section>

				<section class="lu3g-card">
					<header class="lu3g-card__head"><h2>Pagine che restano vuote</h2></header>
					<?php
					foreach ( array( 'brand' => 'Brand', 'collection' => 'Collezioni' ) as $k => $label ) {
						$list = (array) ( $sum['empty'][ $k ] ?? array() );
						echo '<h3 class="lu3g-sub-h">' . esc_html( $label . ' (' . count( $list ) . ')' ) . '</h3>';
						if ( ! $list ) {
							echo '<p class="lu3g-muted">Nessuna.</p>';
							continue;
						}
						echo '<ul class="lu3g-rp-empty">';
						foreach ( array_slice( $list, 0, 200 ) as $t ) {
							$name = $t['url'] ? '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $t['name'] ) . '</a>' : esc_html( $t['name'] );
							echo '<li>' . $name . ' <span class="lu3g-muted">· ' . (int) $t['removed'] . ' prodotti</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput
						}
						echo '</ul>';
					}
					?>
					<p class="lu3g-help">Queste pagine dopo la rimozione non avranno più prodotti: vanno tolte da menu e pagine che le collegano e, se servono, reindirizzate a mano. Il plugin non le modifica.</p>
				</section>
			</div>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2>Impostazioni</h2></header>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-rp-settings">
					<?php wp_nonce_field( 'lu3g_rp_settings' ); ?>
					<input type="hidden" name="action" value="lu3g_rp_settings">
					<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
					<fieldset <?php disabled( $locked ); ?>>
					<div class="lu3g-rp-grid">
						<div>
							<p class="lu3g-label">Redirect</p>
							<?php
							self::radio( 'redirect_mode', 'list', $s['redirect_mode'], __( '301 solo per gli indirizzi elencati qui sotto, 410 per gli altri (consigliato)', 'lu3g-rimozione-prodotti' ) );
							self::radio( 'redirect_mode', 'all', $s['redirect_mode'], __( '301 per tutti verso la pagina più vicina (collezione → brand → categoria)', 'lu3g-rimozione-prodotti' ) );
							self::radio( 'redirect_mode', 'gone', $s['redirect_mode'], __( '410 per tutti', 'lu3g-rimozione-prodotti' ) );
							?>
							<p><label class="lu3g-label" for="keep_urls">Indirizzi con traffico o link esterni</label>
							<textarea id="keep_urls" name="keep_urls" rows="6" class="large-text code" placeholder="https://sito.it/prodotto/nome/&#10;/prodotto/altro/"><?php echo esc_textarea( (string) $s['keep_urls'] ); ?></textarea>
							<span class="lu3g-help">Uno per riga, con o senza dominio (per esempio dall'export Pagine di Search Console). Per questi il 301 va alla collezione, se resta con prodotti, altrimenti al brand, altrimenti alla categoria.</span></p>
							<p><label class="lu3g-label" for="fallback">Destinazione di riserva dei 301</label>
							<input type="url" id="fallback" name="fallback" value="<?php echo esc_attr( (string) $s['fallback'] ); ?>" class="regular-text" placeholder="vuoto = 410">
							<span class="lu3g-help">Usata quando collezione, brand e categoria restano tutti vuoti.</span></p>
						</div>
						<div>
							<p class="lu3g-label">Dove salvare i redirect</p>
							<?php
							self::radio( 'store', 'rankmath', $s['store'], __( 'Rank Math → Redirezioni (consigliato)', 'lu3g-rimozione-prodotti' ), ! LU3G_RP_Redirects::rank_math_available() );
							self::radio( 'store', 'plugin', $s['store'], __( 'Gestiti da questo plugin (deve restare attivo)', 'lu3g-rimozione-prodotti' ) );
							self::radio( 'store', 'none', $s['store'], __( 'Nessun redirect (i prodotti risponderanno 404)', 'lu3g-rimozione-prodotti' ) );
							?>
							<p class="lu3g-label">Rimozione</p>
							<?php
							self::radio( 'mode', 'trash', $s['mode'], __( 'Sposta nel cestino (si può annullare)', 'lu3g-rimozione-prodotti' ) );
							self::radio( 'mode', 'delete', $s['mode'], __( 'Elimina definitivamente', 'lu3g-rimozione-prodotti' ) );
							?>
							<p><label><input type="checkbox" name="delete_images" value="1" <?php checked( ! empty( $s['delete_images'] ) ); ?>> Con l'eliminazione definitiva, elimina anche le immagini non usate da altri contenuti</label></p>
							<p><label class="lu3g-label" for="batch">Prodotti per blocco</label>
							<input type="number" id="batch" name="batch" min="1" max="200" value="<?php echo esc_attr( (string) $s['batch'] ); ?>" class="small-text">
							<span class="lu3g-help">Abbassalo se il server va in timeout.</span></p>
							<details><summary>Tassonomie</summary>
								<p><label class="lu3g-label" for="brand_tax">Brand</label><input type="text" id="brand_tax" name="brand_tax" value="<?php echo esc_attr( (string) $s['brand_tax'] ); ?>" class="regular-text code"></p>
								<p><label class="lu3g-label" for="collection_tax">Collezione</label><input type="text" id="collection_tax" name="collection_tax" value="<?php echo esc_attr( (string) $s['collection_tax'] ); ?>" class="regular-text code"></p>
								<span class="lu3g-help">Cambiandole, rifai l'anteprima con un nuovo caricamento del file.</span>
							</details>
						</div>
					</div>
					<p><button class="button">Salva e ricalcola i redirect</button></p>
					</fieldset>
				</form>
			</section>

			<section class="lu3g-card lu3g-card--danger">
				<header class="lu3g-card__head"><h2>Esecuzione</h2></header>
				<?php if ( 'done' === $job['status'] ) : ?>
					<p>Lavoro completato. Gli eventuali errori sono nell'elenco completo (colonna "messaggio").</p>
				<?php else : ?>
					<?php
					$to_do = 'delete' === $s['mode'] ? $n( 'ready' ) + $n( 'trashed' ) : $n( 'ready' );
					$verb  = 'delete' === $s['mode'] ? 'eliminare definitivamente' : 'spostare nel cestino';
					?>
					<p>Stai per <strong><?php echo esc_html( $verb ); ?></strong> <strong><?php echo esc_html( number_format_i18n( $to_do ) ); ?></strong> prodotti<?php echo 'delete' === $s['mode'] && ! empty( $s['delete_images'] ) ? ' e le loro immagini non usate altrove' : ''; ?>. Per ogni prodotto il redirect si salva prima della rimozione; se non si salva, il prodotto resta dov'è.</p>
					<ol class="lu3g-help lu3g-rp-checklist">
						<li>Backup completo del database fatto.</li>
						<li>Elenco completo scaricato.</li>
						<li>Provato prima su una copia del sito.</li>
					</ol>
					<p><label for="lu3g-rp-confirm">Per confermare scrivi <code><?php echo 'delete' === $s['mode'] ? 'ELIMINA' : 'CESTINO'; ?></code></label><br>
					<input type="text" id="lu3g-rp-confirm" class="regular-text" autocomplete="off" data-word="<?php echo 'delete' === $s['mode'] ? 'ELIMINA' : 'CESTINO'; ?>"></p>
					<p class="lu3g-rp-actions">
						<button type="button" class="button button-primary lu3g-rp-danger" data-step="run" disabled <?php echo 0 === $to_do ? 'data-empty' : ''; ?>><?php echo 'delete' === $s['mode'] ? 'Elimina definitivamente' : 'Sposta nel cestino'; ?></button>
						<?php if ( $n( 'trashed' ) ) : ?>
							<button type="button" class="button" data-step="undo">Annulla: ripristina i prodotti e togli i redirect</button>
						<?php endif; ?>
					</p>
					<?php if ( 'trashed' === $job['status'] ) : ?>
						<p class="lu3g-help">I prodotti sono nel cestino. Per completare, scegli "Elimina definitivamente" nelle impostazioni, salva ed esegui: verranno eliminati anche dal cestino (con le immagini, se l'opzione è attiva).</p>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		<?php endif; ?>

		<?php if ( ! in_array( $job['status'], array( 'running', 'trashed' ), true ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-rp-delete-job">
				<?php wp_nonce_field( 'lu3g_rp_delete_job' ); ?>
				<input type="hidden" name="action" value="lu3g_rp_delete_job">
				<input type="hidden" name="job" value="<?php echo esc_attr( (string) $id ); ?>">
				<button class="button-link button-link-delete">Togli questo lavoro dall'elenco</button>
				<span class="lu3g-help">Toglie solo il registro del lavoro: non tocca prodotti né redirect.</span>
			</form>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Guida "Come funziona", nella pagina principale del pannello. Aperta se non c'è ancora nessun lavoro.
	 * Scritta per chi usa il plugin sul sito, non per chi lo sviluppa (per quello c'è il README).
	 */
	private static function guide( bool $open ): void {
		?>
		<details class="lu3g-card lu3g-rp-guide" id="lu3g-rp-guida" <?php echo $open ? 'open' : ''; ?>>
			<summary><h2><?php esc_html_e( 'Come funziona', 'lu3g-rimozione-prodotti' ); ?></h2><span class="lu3g-muted"><?php esc_html_e( 'Leggila prima di usare il plugin su un sito in produzione', 'lu3g-rimozione-prodotti' ); ?></span></summary>
			<div class="lu3g-rp-guide__body">
				<div class="lu3g-rp-guide__warn">
					<strong><?php esc_html_e( 'Prima di iniziare', 'lu3g-rimozione-prodotti' ); ?></strong>
					<ul>
						<li><?php esc_html_e( 'Fai un backup completo del database (e, se puoi, provalo prima su una copia del sito).', 'lu3g-rimozione-prodotti' ); ?></li>
						<li><?php esc_html_e( 'Se hai accesso a Search Console, esporta le pagine prodotto con clic o link esterni degli ultimi 12 mesi: servono al passo 3.', 'lu3g-rimozione-prodotti' ); ?></li>
						<li><?php esc_html_e( 'Caricare il file e guardare l\'anteprima non modifica nulla: si può sempre provare.', 'lu3g-rimozione-prodotti' ); ?></li>
					</ul>
				</div>
				<ol class="lu3g-rp-steps">
					<li>
						<strong><?php esc_html_e( 'Carica l\'elenco', 'lu3g-rimozione-prodotti' ); ?></strong>
						<p><?php esc_html_e( 'Un file Excel (.xlsx, viene letto il primo foglio) o .csv con una colonna di ID prodotto, con intestazione "ID". Se la colonna ha un altro nome, scrivi la lettera (A, B, …). Righe vuote, testi e ID ripetuti vengono ignorati.', 'lu3g-rimozione-prodotti' ); ?></p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Controlla l\'anteprima', 'lu3g-rimozione-prodotti' ); ?></strong>
						<p><?php esc_html_e( 'Il plugin legge ogni prodotto senza toccarlo e ti dice quanti sono, quali ID non esistono o non sono prodotti e quali brand e collezioni resterebbero senza prodotti. Quelle pagine vanno poi tolte a mano da menu e link: il plugin non le modifica.', 'lu3g-rimozione-prodotti' ); ?></p>
						<p><?php esc_html_e( 'Scarica subito "Elenco completo (CSV)": è il backup di indirizzi e dati dei prodotti.', 'lu3g-rimozione-prodotti' ); ?></p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Scegli i redirect', 'lu3g-rimozione-prodotti' ); ?></strong>
						<p><?php esc_html_e( 'Per un prodotto eliminato senza sostituto, Google consiglia il codice 410 ("rimosso definitivamente"): la pagina esce dall\'indice senza penalizzare il sito. Mandare migliaia di prodotti alla home o a una categoria generica non aiuta, perché Google li tratta come errori.', 'lu3g-rimozione-prodotti' ); ?></p>
						<p><?php esc_html_e( 'Per le pagine che hanno ancora visite o link da altri siti conviene invece un 301 verso la pagina più vicina: incolla i loro indirizzi nel riquadro "Indirizzi con traffico". Il plugin sceglie da solo la collezione, se resta con prodotti, altrimenti il brand, altrimenti la categoria.', 'lu3g-rimozione-prodotti' ); ?></p>
						<p><?php esc_html_e( 'I redirect si salvano in Rank Math → Redirezioni, dove puoi vederli e modificarli. Senza Rank Math li gestisce il plugin, che in quel caso deve restare attivo.', 'lu3g-rimozione-prodotti' ); ?></p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Sposta nel cestino', 'lu3g-rimozione-prodotti' ); ?></strong>
						<p><?php esc_html_e( 'Primo giro consigliato: i prodotti vanno nel cestino e i redirect diventano attivi. Controlla il sito (qualche indirizzo eliminato, le categorie, la ricerca). Se qualcosa non va, "Annulla" rimette tutti i prodotti com\'erano e toglie i redirect creati.', 'lu3g-rimozione-prodotti' ); ?></p>
					</li>
					<li>
						<strong><?php esc_html_e( 'Elimina definitivamente', 'lu3g-rimozione-prodotti' ); ?></strong>
						<p><?php esc_html_e( 'Quando è tutto a posto, scegli "Elimina definitivamente" nelle impostazioni, salva ed esegui. Con l\'opzione attiva vengono eliminate anche le immagini che nessun altro contenuto usa. Se le immagini sono su S3 con un plugin di offload, vengono tolte anche dal bucket. Questo passo non si può annullare.', 'lu3g-rimozione-prodotti' ); ?></p>
					</li>
				</ol>
				<div class="lu3g-rp-guide__faq">
					<p><strong><?php esc_html_e( 'Si è interrotto a metà?', 'lu3g-rimozione-prodotti' ); ?></strong> <?php esc_html_e( 'Riapri il lavoro e premi di nuovo il pulsante: riprende dal punto in cui si era fermato. Se il server va in timeout, abbassa "Prodotti per blocco".', 'lu3g-rimozione-prodotti' ); ?></p>
					<p><strong><?php esc_html_e( 'Un prodotto è in errore?', 'lu3g-rimozione-prodotti' ); ?></strong> <?php esc_html_e( 'Se il redirect non si salva, il prodotto non viene toccato. Il motivo è nella colonna "messaggio" dell\'elenco completo.', 'lu3g-rimozione-prodotti' ); ?></p>
					<p><strong><?php esc_html_e( 'Dopo la rimozione', 'lu3g-rimozione-prodotti' ); ?></strong> <?php esc_html_e( 'Nelle settimane successive controlla in Search Console le pagine non trovate e il traffico organico. La sitemap di Rank Math si aggiorna da sola.', 'lu3g-rimozione-prodotti' ); ?></p>
				</div>
			</div>
		</details>
		<?php
	}

	private static function export_url( int $job, string $kind ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'lu3g_rp_export', 'job' => $job, 'kind' => $kind ), admin_url( 'admin-post.php' ) ), 'lu3g_rp_export' );
	}

	private static function radio( string $name, string $value, string $current, string $label, bool $disabled = false ): void {
		printf(
			'<label class="lu3g-radio"><input type="radio" name="%1$s" value="%2$s" %3$s %4$s> %5$s</label>',
			esc_attr( $name ),
			esc_attr( $value ),
			checked( $current, $value, false ),
			disabled( $disabled, true, false ),
			esc_html( $label . ( $disabled ? ' (non disponibile)' : '' ) )
		);
	}

	private static function kv( string $k, string $v_html ): void {
		echo '<div class="lu3g-kv"><span>' . esc_html( $k ) . '</span><div>' . $v_html . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private static function badge( string $text, string $color ): string {
		return '<span class="lu3g-badge lu3g-badge--' . esc_attr( $color ) . '">' . esc_html( $text ) . '</span>';
	}
}
