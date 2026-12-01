<?php
/**
 * Immagini dei prodotti.
 *
 * Le immagini restano allegati di WordPress anche quando i file stanno su S3: un plugin di "offload"
 * (WP Offload Media, Media Cloud, …) sposta i file nel bucket e, quando l'allegato viene eliminato con
 * wp_delete_attachment(), li toglie anche dal bucket. Questo plugin quindi elimina l'allegato nel modo
 * normale di WordPress e lascia al plugin di offload la parte S3.
 *
 * Un'immagine si elimina solo se nessun altro contenuto la usa ancora (immagine in evidenza o galleria
 * di un altro prodotto o variante, anche nel cestino). Se più prodotti dell'elenco condividono la stessa
 * immagine, viene eliminata con l'ultimo di loro.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Media {

	/** Plugin di offload riconosciuto: [ nome, rimuove anche dal bucket? ] oppure null. */
	public static function offload(): ?array {
		if ( isset( $GLOBALS['as3cf'] ) || class_exists( 'Amazon_S3_And_CloudFront' ) || function_exists( 'as3cf_init' ) ) {
			return array( 'WP Offload Media', true );
		}
		if ( defined( 'MEDIA_CLOUD_VERSION' ) || class_exists( '\MediaCloud\Plugin\Tools\Storage\StorageTool' ) || class_exists( '\ILAB\MediaCloud\Tools\Storage\StorageTool' ) ) {
			return array( 'Media Cloud', true );
		}
		if ( class_exists( 'Ngnix_S3_Uploads' ) || class_exists( 'S3_Uploads\Plugin' ) || class_exists( 'S3_Uploads' ) ) {
			return array( 'S3 Uploads', true );
		}
		if ( defined( 'ADVMO_VERSION' ) || class_exists( 'Advmo' ) ) {
			return array( 'Advanced Media Offloader', true );
		}
		return null;
	}

	/** Immagini del prodotto: in evidenza, galleria e immagini delle varianti. */
	public static function product_images( int $product_id ): array {
		$ids   = array();
		$ids[] = (int) get_post_thumbnail_id( $product_id );
		foreach ( explode( ',', (string) get_post_meta( $product_id, '_product_image_gallery', true ) ) as $g ) {
			$ids[] = (int) $g;
		}
		$children = get_posts(
			array(
				'post_type'      => 'product_variation',
				'post_parent'    => $product_id,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		foreach ( $children as $child ) {
			$ids[] = (int) get_post_thumbnail_id( $child );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * L'immagine è usata da un contenuto diverso da quelli indicati?
	 * Controlla immagine in evidenza (tutti i tipi di contenuto) e gallerie dei prodotti.
	 */
	public static function used_elsewhere( int $attachment_id, array $exclude_post_ids ): bool {
		global $wpdb;
		$exclude = array_map( 'intval', $exclude_post_ids );
		$not_in  = $exclude ? ' AND pm.post_id NOT IN (' . implode( ',', $exclude ) . ')' : '';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $not_in contiene solo interi
		$thumb = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s {$not_in} LIMIT 1",
				(string) $attachment_id
			)
		);
		if ( $thumb || $wpdb->last_error ) {
			return true; // con un errore del database l'immagine si tiene
		}
		// gallerie: candidati con LIKE (funziona su ogni database), poi controllo esatto della lista di ID in PHP
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_product_image_gallery' AND pm.meta_value LIKE %s {$not_in}",
				'%' . $wpdb->esc_like( (string) $attachment_id ) . '%'
			)
		);
		// phpcs:enable
		if ( $wpdb->last_error ) {
			return true; // nel dubbio l'immagine si tiene
		}
		foreach ( (array) $rows as $row ) {
			if ( in_array( (string) $attachment_id, array_map( 'trim', explode( ',', (string) $row->meta_value ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Elimina le immagini indicate se non servono più a nessuno.
	 * @param array<int,string> $protected immagini in uso su altri siti che condividono il bucket: id => sito
	 * @return array{deleted: array<int,string>, kept: array<int,string>, shared: array<int,string>} id => indirizzo del file (per il registro)
	 */
	public static function delete_unused( array $attachment_ids, array $exclude_post_ids, array $protected = array() ): array {
		$out = array( 'deleted' => array(), 'kept' => array(), 'shared' => array() );
		foreach ( $attachment_ids as $aid ) {
			$aid = (int) $aid;
			if ( ! $aid || 'attachment' !== get_post_type( $aid ) ) {
				continue;
			}
			if ( isset( $protected[ $aid ] ) ) {
				$out['shared'][ $aid ] = $protected[ $aid ];
				continue;
			}
			$url = (string) wp_get_attachment_url( $aid );
			if ( self::used_elsewhere( $aid, $exclude_post_ids ) ) {
				$out['kept'][ $aid ] = $url;
				continue;
			}
			/**
			 * Filtro per escludere un'immagine dall'eliminazione (per esempio immagini usate in pagine Elementor).
			 * @param bool $delete
			 * @param int  $aid
			 */
			if ( ! apply_filters( 'lu3g_rp_delete_attachment', true, $aid ) ) {
				$out['kept'][ $aid ] = $url;
				continue;
			}
			if ( wp_delete_attachment( $aid, true ) ) {
				$out['deleted'][ $aid ] = $url;
			} else {
				$out['kept'][ $aid ] = $url;
			}
		}
		return $out;
	}
}
