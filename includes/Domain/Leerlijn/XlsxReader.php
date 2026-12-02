<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the cell values of an .xlsx file: per sheet name, rows of values (strings, numbers, null for empty cells).
 * Only the stored values: formulas are never evaluated, macros and external links are ignored.
 */
final class XlsxReader {

	private const MAX_BYTES = 5 * 1024 * 1024;
	private const MAX_ROWS  = 5000;
	private const MAX_COLS  = 40;
	private const NS        = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const NS_REL    = 'http://schemas.openxmlformats.org/package/2006/relationships';

	/** @return array<string, array<int, array<int, mixed>>> sheet name → rows (0-based) → columns (0-based). */
	public static function read( string $file ): array {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw ApiException::invalid( 'no_zip', __( 'De server kan geen Excel-bestanden lezen (ZipArchive ontbreekt).', 'online-basketball-coach' ) );
		}
		if ( ! is_readable( $file ) || filesize( $file ) > self::MAX_BYTES ) {
			throw ApiException::invalid( 'invalid_file', __( 'Kies een Excel-bestand (.xlsx) van maximaal 5 MB.', 'online-basketball-coach' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			throw ApiException::invalid( 'invalid_file', __( 'Dit is geen geldig Excel-bestand (.xlsx).', 'online-basketball-coach' ) );
		}
		try {
			$xml = static function ( string $name ) use ( $zip ): ?\SimpleXMLElement {
				$raw = $zip->getFromName( $name );
				if ( false === $raw || strlen( $raw ) > 50 * 1024 * 1024 ) {
					return null;
				}
				$raw  = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
				$prev = libxml_use_internal_errors( true );
				$x    = simplexml_load_string( $raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT );
				libxml_use_internal_errors( $prev );
				return false === $x ? null : $x;
			};
			$book = $xml( 'xl/workbook.xml' );
			$rels = $xml( 'xl/_rels/workbook.xml.rels' );
			if ( null === $book || null === $rels ) {
				throw ApiException::invalid( 'invalid_file', __( 'Dit is geen geldig Excel-bestand (.xlsx).', 'online-basketball-coach' ) );
			}
			$targets = [];
			foreach ( $rels->children( self::NS_REL )->Relationship as $r ) {
				$ra = $r->attributes();
				$targets[ (string) $ra['Id'] ] = ltrim( preg_replace( '#^/?xl/#', '', (string) $ra['Target'] ), '/' );
			}
			$strings = [];
			$ss      = $xml( 'xl/sharedStrings.xml' );
			if ( null !== $ss ) {
				foreach ( $ss->children( self::NS )->si as $si ) {
					$strings[] = self::text( $si );
				}
			}
			$out = [];
			foreach ( $book->children( self::NS )->sheets->children( self::NS )->sheet as $sh ) {
				$rid  = (string) $sh->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
				$path = $targets[ $rid ] ?? '';
				$doc  = '' !== $path ? $xml( 'xl/' . $path ) : null;
				$rows = [];
				$sd   = null !== $doc ? $doc->children( self::NS )->sheetData : null;
				if ( null !== $sd && null !== $sd[0] ) {
					foreach ( $sd->children( self::NS )->row as $row ) {
						$rn = (int) $row->attributes()['r'] - 1;
						if ( $rn < 0 || $rn >= self::MAX_ROWS ) {
							continue;
						}
						foreach ( $row->children( self::NS )->c as $cell ) {
							$c   = $cell->children( self::NS );
							$att = $cell->attributes();
							$col = self::col( (string) $att['r'] );
							if ( $col < 0 || $col >= self::MAX_COLS ) {
								continue;
							}
							$t = (string) $att['t'];
							if ( 's' === $t ) {
								$v = $strings[ (int) $c->v ] ?? '';
							} elseif ( 'inlineStr' === $t ) {
								$v = self::text( $c->is );
							} elseif ( 'str' === $t || 'e' === $t ) {
								$v = (string) $c->v;
							} elseif ( 'b' === $t ) {
								$v = '1' === (string) $c->v;
							} elseif ( isset( $c->v ) && '' !== (string) $c->v ) {
								$n = (string) $c->v;
								$v = is_numeric( $n ) ? ( (float) $n == (int) $n ? (int) $n : (float) $n ) : $n;
							} else {
								$v = null;
							}
							if ( is_string( $v ) ) {
								$v = trim( $v );
								$v = '' === $v ? null : $v;
							}
							$rows[ $rn ][ $col ] = $v;
						}
					}
				}
				$clean = [];
				if ( $rows ) {
					for ( $i = 0, $max = max( array_keys( $rows ) ); $i <= $max; $i++ ) {
						$r = $rows[ $i ] ?? [];
						if ( ! $r ) {
							$clean[] = [];
							continue;
						}
						$line = array_fill( 0, max( array_keys( $r ) ) + 1, null );
						foreach ( $r as $k => $v ) {
							$line[ $k ] = $v;
						}
						$clean[] = $line;
					}
				}
				$out[ (string) $sh->attributes()['name'] ] = $clean;
			}
			return $out;
		} finally {
			$zip->close();
		}
	}

	private static function text( \SimpleXMLElement $si ): string {
		$k = $si->children( self::NS );
		if ( isset( $k->t ) ) {
			return (string) $k->t;
		}
		$s = '';
		foreach ( $k->r as $r ) {
			$s .= (string) $r->children( self::NS )->t;
		}
		return $s;
	}

	/** "AB12" → 27 (0-based column). */
	private static function col( string $ref ): int {
		if ( ! preg_match( '/^([A-Z]+)/', $ref, $m ) ) {
			return -1;
		}
		$n = 0;
		foreach ( str_split( $m[1] ) as $ch ) {
			$n = $n * 26 + ( ord( $ch ) - 64 );
		}
		return $n - 1;
	}
}
