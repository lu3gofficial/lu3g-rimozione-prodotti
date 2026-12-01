<?php
/**
 * Plugin Name: LU3G Rimozione Prodotti
 * Plugin URI:  https://github.com/lu3gofficial/lu3g-rimozione-prodotti
 * Description: Rimozione massiva di prodotti WooCommerce da un elenco di ID (CSV o XLSX), con anteprima, export di sicurezza, cestino o eliminazione definitiva a blocchi, redirect 301/410 (Rank Math o interni) ed eliminazione delle immagini non più usate, anche su S3 tramite il plugin di offload, con verifica sugli altri siti che condividono il bucket.
 * Version:     0.4.0
 * Author:      LU3G Agenzia Web
 * Author URI:  https://lu3g.it
 * License:     GPL-2.0-or-later
 * Text Domain: lu3g-rimozione-prodotti
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 6.4
 * Update URI:  https://github.com/lu3gofficial/lu3g-rimozione-prodotti
 */

defined( 'ABSPATH' ) || exit;

define( 'LU3G_RP_VERSION', '0.4.0' );
define( 'LU3G_RP_FILE', __FILE__ );
define( 'LU3G_RP_PATH', plugin_dir_path( __FILE__ ) ); // nome standard dei plugin LU3G
define( 'LU3G_RP_URL', plugin_dir_url( __FILE__ ) );

require_once LU3G_RP_PATH . 'includes/class-updater.php';
LU3G_RP_Updater::init( __FILE__ ); // aggiornamenti dalle release GitHub (anche da LU3G Hub)

require_once LU3G_RP_PATH . 'includes/class-db.php';
require_once LU3G_RP_PATH . 'includes/class-reader.php';
require_once LU3G_RP_PATH . 'includes/class-media.php';
require_once LU3G_RP_PATH . 'includes/class-shared.php';
require_once LU3G_RP_PATH . 'includes/class-remote.php';
require_once LU3G_RP_PATH . 'includes/class-redirects.php';
require_once LU3G_RP_PATH . 'includes/class-jobs.php';
require_once LU3G_RP_PATH . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'LU3G_RP_DB', 'install' ) );

add_action( 'plugins_loaded', function () {
	load_plugin_textdomain( 'lu3g-rimozione-prodotti', false, dirname( plugin_basename( LU3G_RP_FILE ) ) . '/languages' );
	LU3G_RP_DB::maybe_upgrade();
	LU3G_RP_Redirects::init();
	LU3G_RP_Remote::init();
	if ( is_admin() ) {
		LU3G_RP_Admin::init();
	}
} );
