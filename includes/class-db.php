<?php
/**
 * Tabelle del plugin.
 *
 * - lu3g_rp_jobs:      una riga per ogni file caricato (un "lavoro"), con impostazioni e stato.
 * - lu3g_rp_items:     una riga per ogni ID del file: dati letti in anteprima, redirect calcolato, esito.
 * - lu3g_rp_redirects: redirect serviti dal plugin stesso quando Rank Math non c'è o non si vuole usare.
 * - lu3g_rp_shared:    esiti della verifica delle immagini fatta sugli altri siti che usano lo stesso bucket.
 * - lu3g_rp_checks e lu3g_rp_check_items: verifiche fatte su questo sito per le immagini di un altro sito.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_DB {

	const VERSION = '2';

	public static function jobs(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_jobs';
	}

	public static function items(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_items';
	}

	public static function redirects(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_redirects';
	}

	public static function shared(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_shared';
	}

	public static function checks(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_checks';
	}

	public static function check_items(): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_rp_check_items';
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'lu3g_rp_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		dbDelta( 'CREATE TABLE ' . self::jobs() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			file_name varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'analyzing',
			settings longtext NULL,
			summary longtext NULL,
			PRIMARY KEY  (id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::items() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			row_num int(10) unsigned NOT NULL DEFAULT 0,
			product_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'new',
			post_status varchar(20) NOT NULL DEFAULT '',
			product_type varchar(30) NOT NULL DEFAULT '',
			title text NULL,
			sku varchar(190) NOT NULL DEFAULT '',
			path varchar(500) NOT NULL DEFAULT '',
			brand_id bigint(20) unsigned NOT NULL DEFAULT 0,
			collection_id bigint(20) unsigned NOT NULL DEFAULT 0,
			category_id bigint(20) unsigned NOT NULL DEFAULT 0,
			image_ids text NULL,
			term_tt_ids text NULL,
			redirect_code smallint(5) unsigned NOT NULL DEFAULT 0,
			redirect_to varchar(500) NOT NULL DEFAULT '',
			redirect_ref varchar(40) NOT NULL DEFAULT '',
			images_deleted text NULL,
			message text NULL,
			done_at datetime NULL,
			PRIMARY KEY  (id),
			KEY job_status (job_id,status),
			KEY product_id (product_id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::redirects() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			path varchar(500) NOT NULL,
			path_hash char(32) NOT NULL,
			code smallint(5) unsigned NOT NULL DEFAULT 410,
			target varchar(500) NOT NULL DEFAULT '',
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL,
			last_hit datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY path_hash (path_hash)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::shared() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			site varchar(190) NOT NULL DEFAULT '',
			attachment_id bigint(20) unsigned NOT NULL,
			in_use tinyint(1) unsigned NOT NULL DEFAULT 1,
			match_type varchar(20) NOT NULL DEFAULT '',
			detail varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY job_site (job_id,site),
			KEY job_attachment (job_id,attachment_id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::checks() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			file_name varchar(255) NOT NULL DEFAULT '',
			source_site varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'scanning',
			summary longtext NULL,
			scan_pos varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id)
		) $c;" );

		dbDelta( 'CREATE TABLE ' . self::check_items() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			check_id bigint(20) unsigned NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			url varchar(1000) NOT NULL DEFAULT '',
			akey varchar(500) NOT NULL DEFAULT '',
			aname varchar(190) NOT NULL DEFAULT '',
			found tinyint(1) unsigned NOT NULL DEFAULT 0,
			match_type varchar(20) NOT NULL DEFAULT '',
			where_found varchar(500) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY check_key (check_id,akey(180)),
			KEY check_name (check_id,aname)
		) $c;" );

		update_option( 'lu3g_rp_db_version', self::VERSION, false );
	}
}
