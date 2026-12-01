<?php
/**
 * Lettura del file caricato: CSV (separatore , ; o tab, con o senza BOM) oppure XLSX (primo foglio).
 * Restituisce gli ID prodotto trovati nella colonna scelta, con il numero di riga, senza duplicati.
 *
 * L'XLSX si legge senza librerie esterne: è uno zip con XML dentro (ZipArchive + XMLReader, presenti quasi ovunque).
 */

defined( 'ABSPATH' ) || exit;

class LU3G_RP_Reader {

	/**
	 * @param string $path   file temporaneo
	 * @param string $name   nome originale (per l'estensione)
	 * @param string $column 'auto', lettera di colonna (A, B, …) o intestazione esatta
	 * @return array{ids: array<int,int>, header: array, column: string, rows: int, skipped: int, dupes: int}|WP_Error ids: product_id => numero di riga
	 */
	public static function read( string $path, string $name, string $column = 'auto' ) {
		$rows = self::rows( $path, $name );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( ! $rows ) {
			return new WP_Error( 'lu3g_rp_empty', 'Il file è vuoto.' );
		}

		$header = array_map( 'trim', array_map( 'strval', (array) $rows[0] ) );
		$col    = self::find_column( $header, $column );
		if ( null === $col ) {
			return new WP_Error( 'lu3g_rp_col', 'Non trovo la colonna degli ID. Intestazioni lette: ' . implode( ', ', array_filter( $header ) ) . '. Indica la colonna a mano (lettera, per esempio A).' );
		}

		// se la prima riga contiene già un numero nella colonna, non è un'intestazione
		$start   = ctype_digit( trim( (string) ( $rows[0][ $col ] ?? '' ) ) ) ? 0 : 1;
		$ids     = array();
		$skipped = 0;
		$dupes   = 0;
		$count   = count( $rows );
		for ( $i = $start; $i < $count; $i++ ) {
			$v = trim( (string) ( $rows[ $i ][ $col ] ?? '' ) );
			if ( '' === $v ) {
				continue;
			}
			if ( preg_match( '/^\d+(\.0+)?$/', $v ) ) {
				$id = (int) $v;
				if ( $id > 0 && ! isset( $ids[ $id ] ) ) {
					$ids[ $id ] = $i + 1;
				} elseif ( $id > 0 ) {
					++$dupes;
				}
			} else {
				++$skipped;
			}
		}

		return array(
			'ids'     => $ids,
			'header'  => $header,
			'column'  => self::letter( $col ) . ( isset( $header[ $col ] ) && 1 === $start ? ' (' . $header[ $col ] . ')' : '' ),
			'rows'    => $count - $start,
			'skipped' => $skipped,
			'dupes'   => $dupes,
		);
	}

	/** Tutte le righe del file (CSV o primo foglio XLSX), come array di celle. */
	public static function rows( string $path, string $name ) {
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( 'xlsx' === $ext ) {
			return self::xlsx_rows( $path );
		}
		if ( in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			return self::csv_rows( $path );
		}
		return new WP_Error( 'lu3g_rp_ext', 'Formato non supportato: carica un file .xlsx o .csv.' );
	}

	private static function find_column( array $header, string $column ): ?int {
		$column = trim( $column );
		if ( '' !== $column && 'auto' !== strtolower( $column ) ) {
			if ( preg_match( '/^[A-Za-z]{1,3}$/', $column ) ) {
				return self::index( strtoupper( $column ) );
			}
			foreach ( $header as $i => $h ) {
				if ( 0 === strcasecmp( $h, $column ) ) {
					return (int) $i;
				}
			}
			return null;
		}
		foreach ( $header as $i => $h ) {
			if ( preg_match( '/^(id|id ?prodotto|product ?id|post ?id)$/i', $h ) ) {
				return (int) $i;
			}
		}
		// nessuna intestazione: prima colonna, se contiene un numero
		if ( isset( $header[0] ) && ctype_digit( $header[0] ) ) {
			return 0;
		}
		return null;
	}

	/** Lettera di colonna (A, B, …, AA) → indice da 0. */
	public static function index( string $letters ): int {
		$n = 0;
		foreach ( str_split( $letters ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return $n - 1;
	}

	public static function letter( int $index ): string {
		$s = '';
		for ( $n = $index + 1; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
			$s = chr( 65 + ( $n - 1 ) % 26 ) . $s;
		}
		return $s;
	}

	private static function csv_rows( string $path ) {
		$fh = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			return new WP_Error( 'lu3g_rp_open', 'Non riesco ad aprire il file.' );
		}
		$first = (string) fgets( $fh );
		$first = preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$delim = ',';
		$best  = 0;
		foreach ( array( ',', ';', "\t" ) as $d ) {
			$n = substr_count( $first, $d );
			if ( $n > $best ) {
				$best  = $n;
				$delim = $d;
			}
		}
		rewind( $fh );
		$rows = array();
		while ( false !== ( $r = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) ) {
			if ( ! $rows && isset( $r[0] ) ) {
				$r[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $r[0] );
			}
			$rows[] = $r;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $rows;
	}

	private static function xlsx_rows( string $path ) {
		if ( ! class_exists( 'ZipArchive' ) || ! class_exists( 'XMLReader' ) ) {
			return new WP_Error( 'lu3g_rp_zip', 'Sul server manca l\'estensione PHP zip o xmlreader: salva il file come CSV e ricaricalo.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'lu3g_rp_zip', 'Il file XLSX non si apre: è danneggiato o protetto da password?' );
		}

		// testi condivisi
		$strings = array();
		$xml     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( false !== $xml ) {
			$r = new XMLReader();
			$r->XML( $xml, null, LIBXML_NONET );
			$cur = null;
			while ( $r->read() ) {
				if ( XMLReader::ELEMENT === $r->nodeType && 'si' === $r->localName ) {
					$cur = '';
				} elseif ( XMLReader::ELEMENT === $r->nodeType && 't' === $r->localName && null !== $cur ) {
					$cur .= $r->readString();
				} elseif ( XMLReader::END_ELEMENT === $r->nodeType && 'si' === $r->localName ) {
					$strings[] = $cur;
					$cur       = null;
				}
			}
			$r->close();
		}

		// primo foglio, secondo l'ordine del workbook
		$sheet = self::first_sheet( $zip );
		$xml   = false === $sheet ? false : $zip->getFromName( $sheet );
		$zip->close();
		if ( false === $xml ) {
			return new WP_Error( 'lu3g_rp_sheet', 'Nel file XLSX non trovo nessun foglio.' );
		}

		$rows = array();
		$r    = new XMLReader();
		$r->XML( $xml, null, LIBXML_NONET | LIBXML_PARSEHUGE );
		$row = null;
		while ( $r->read() ) {
			if ( XMLReader::ELEMENT === $r->nodeType && 'row' === $r->localName ) {
				$row = array();
				if ( $r->isEmptyElement ) {
					$rows[] = $row;
					$row    = null;
				}
			} elseif ( XMLReader::ELEMENT === $r->nodeType && 'c' === $r->localName && null !== $row ) {
				$ref  = (string) $r->getAttribute( 'r' );
				$type = (string) $r->getAttribute( 't' );
				$col  = preg_match( '/^([A-Z]+)/', $ref, $m ) ? self::index( $m[1] ) : count( $row );
				$val  = '';
				if ( ! $r->isEmptyElement ) {
					$node = new SimpleXMLElement( $r->readOuterXml() );
					if ( 'inlineStr' === $type ) {
						$val = isset( $node->is ) ? self::inline( $node->is ) : '';
					} else {
						$val = (string) $node->v;
						if ( 's' === $type ) {
							$val = $strings[ (int) $val ] ?? '';
						}
					}
				}
				$row[ $col ] = $val;
			} elseif ( XMLReader::END_ELEMENT === $r->nodeType && 'row' === $r->localName && null !== $row ) {
				$rows[] = $row;
				$row    = null;
			}
		}
		$r->close();
		return $rows;
	}

	private static function inline( SimpleXMLElement $is ): string {
		$s = (string) $is->t;
		foreach ( $is->r as $run ) {
			$s .= (string) $run->t;
		}
		return $s;
	}

	private static function first_sheet( ZipArchive $zip ) {
		$wb   = $zip->getFromName( 'xl/workbook.xml' );
		$rels = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );
		if ( false !== $wb && false !== $rels ) {
			$wbx = @simplexml_load_string( $wb, 'SimpleXMLElement', LIBXML_NONET ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$rx  = @simplexml_load_string( $rels, 'SimpleXMLElement', LIBXML_NONET ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $wbx && $rx && isset( $wbx->sheets->sheet[0] ) ) {
				$attrs = $wbx->sheets->sheet[0]->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' );
				$rid   = (string) ( $attrs['id'] ?? '' );
				foreach ( $rx->Relationship as $rel ) {
					if ( (string) $rel['Id'] === $rid ) {
						$target = ltrim( (string) $rel['Target'], '/' );
						return 0 === strpos( $target, 'xl/' ) ? $target : 'xl/' . $target;
					}
				}
			}
		}
		return false !== $zip->locateName( 'xl/worksheets/sheet1.xml' ) ? 'xl/worksheets/sheet1.xml' : false;
	}
}
