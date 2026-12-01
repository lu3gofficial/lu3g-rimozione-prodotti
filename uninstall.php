<?php
/**
 * Eliminazione del plugin (Plugin → Elimina): toglie impostazioni, registro dei lavori e cache dell'updater.
 *
 * La tabella dei redirect gestiti dal plugin (wp_lu3g_rp_redirects) resta di proposito: senza di lei
 * gli indirizzi dei prodotti rimossi tornerebbero 404. I redirect salvati in Rank Math non vengono toccati.
 * Per togliere anche quella, in wp-config.php
 *   define( 'LU3G_RP_UNINSTALL_DATA', true );
 * prima di eliminare il plugin.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lu3g_rp_items' ); // phpcs:ignore WordPress.DB
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lu3g_rp_jobs' ); // phpcs:ignore WordPress.DB
delete_site_transient( 'lu3g_rimozione_prodotti_release' );

if ( defined( 'LU3G_RP_UNINSTALL_DATA' ) && LU3G_RP_UNINSTALL_DATA ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lu3g_rp_redirects' ); // phpcs:ignore WordPress.DB
	delete_option( 'lu3g_rp_has_redirects' );
	delete_option( 'lu3g_rp_db_version' );
} else {
	// le tabelle dei lavori sono state tolte: alla prossima installazione vanno ricreate
	update_option( 'lu3g_rp_db_version', '0', false );
}
