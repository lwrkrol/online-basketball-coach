<?php
namespace OBC\Domain\Wiki;

use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * The whole wiki (or one page with its subpages) as one PDF: cover with table of contents, pages in tree order
 * with numbers (1, 1.1, 1.2 …), each main page on a new sheet. Images come from the private store; [[links]] become
 * links inside the PDF; videos become their address. Without mPDF the same content opens as a print page.
 */
final class WikiPdf {

	public function __construct( private Context $ctx ) {}

	public function download( int $root = 0, bool $html = false, string $tag = '' ): void {
		$all = $this->ctx->repo( 'wiki_pages' )->all( [], [ 'orderby' => 'sort' ] );
		if ( ! $all ) {
			throw ApiException::not_found();
		}
		$kids = [];
		foreach ( $all as $p ) {
			$kids[ (int) $p['parent_id'] ][] = $p;
		}
		foreach ( $kids as &$list ) {
			usort( $list, static fn( $a, $b ) => [ (int) $a['sort'], (int) $a['id'] ] <=> [ (int) $b['sort'], (int) $b['id'] ] );
		}
		unset( $list );
		$byid  = array_column( $all, null, 'id' );
		$order = [];
		$walk  = static function ( int $pid, string $prefix, int $depth ) use ( &$walk, &$order, $kids ) {
			foreach ( $kids[ $pid ] ?? [] as $n => $p ) {
				$num     = $prefix . ( $n + 1 );
				$order[] = [ $p, $num, $depth ];
				$walk( (int) $p['id'], $num . '.', $depth + 1 );
			}
		};
		if ( '' !== $tag ) {
			// One subject: every page with the tag, in tree order, numbered 1, 2, 3 (no subpages unless they have the tag too).
			$walk( 0, '', 0 );
			$want  = mb_strtolower( trim( $tag ) );
			$order = array_values( array_filter( $order, static fn( $o ) => in_array( $want, array_map( 'mb_strtolower', json_decode( (string) ( $o[0]['tags'] ?? '' ), true ) ?: [] ), true ) ) );
			if ( ! $order ) {
				throw ApiException::not_found();
			}
			foreach ( $order as $n => &$o ) {
				$o[1] = (string) ( $n + 1 );
				$o[2] = 0;
			}
			unset( $o );
		} elseif ( $root ) {
			if ( ! isset( $byid[ $root ] ) ) {
				throw ApiException::not_found();
			}
			$order[] = [ $byid[ $root ], '1', 0 ];
			$walk( $root, '1.', 1 );
		} else {
			$walk( 0, '', 0 );
		}
		$titles = [];
		foreach ( $all as $p ) {
			$titles[ mb_strtolower( trim( $p['title'] ) ) ] = (int) $p['id'];
		}
		$in   = array_flip( array_map( static fn( $o ) => (int) $o[0]['id'], $order ) );
		$e    = static fn( $s ) => esc_html( (string) $s );
		$club = (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT name FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $this->ctx->club ) ); // phpcs:ignore
		$name = '' !== $tag ? sprintf( __( 'Wiki: %s', 'online-basketball-coach' ), $tag ) : ( $root ? $byid[ $root ]['title'] : __( 'Wiki', 'online-basketball-coach' ) );
		$pdf  = ! $html && Pdf::available();

		$h  = '';
		$logo = $pdf ? null : \OBC\Domain\Core\ClubService::logo_path( $this->ctx->club );
		if ( $logo ) {
			$info = @getimagesize( $logo ); // phpcs:ignore
			$h   .= '<img class="club-logo" src="data:' . esc_attr( $info['mime'] ?? 'image/png' ) . ';base64,' . base64_encode( (string) file_get_contents( $logo ) ) . '" alt="">';
		}
		$h .= '<div class="kicker">' . $e( $club ) . '</div><h1>' . $e( $name ) . '</h1>';
		$h .= '<p class="muted small">' . $e( sprintf( __( 'Afgedrukt op %1$s · %2$d pagina\'s', 'online-basketball-coach' ), wp_date( 'j-n-Y' ), count( $order ) ) ) . '</p>';
		$h .= '<h2>' . $e( __( 'Inhoud', 'online-basketball-coach' ) ) . '</h2><table class="toc">';
		foreach ( $order as [ $p, $num, $depth ] ) {
			$h .= '<tr><td class="toc-n" style="padding-left:' . ( $depth * 5 ) . 'mm">' . $e( $num ) . '</td><td' . ( 0 === $depth ? ' class="toc-top"' : '' ) . '><a href="#p' . (int) $p['id'] . '">' . $e( $p['title'] ) . '</a></td></tr>';
		}
		$h .= '</table>';
		foreach ( $order as [ $p, $num, $depth ] ) {
			$tags = json_decode( (string) ( $p['tags'] ?? '' ), true ) ?: [];
			$tag  = 0 === $depth ? 'h2' : 'h3';
			$h   .= ( 0 === $depth && ( '' === $tag || $num !== '1' ) ? '<div class="page-start"></div>' : '' ) . '<a name="p' . (int) $p['id'] . '" id="p' . (int) $p['id'] . '"></a>';
			$h   .= "<{$tag} class=\"wtitle\">" . $e( $num . '  ' . $p['title'] ) . "</{$tag}>";
			if ( $tags ) {
				$h .= '<p class="tag">' . $e( implode( ' · ', $tags ) ) . '</p>';
			}
			$h .= '<div class="wbody">' . $this->body( $p, $titles, $in, $pdf ) . '</div>';
		}

		AuditLogger::log( $this->ctx->club, 'wiki.pdf_downloaded', 'wiki', $root ?: null, array_filter( [ 'pages' => count( $order ), 'tag' => $tag ] ) );
		$css  = Pdf::base_css() . '
.toc td { padding: 1.5pt 0; vertical-align: top; }
.toc td.toc-n { width: 16mm; color: #5b6673; font-size: 9pt; }
.toc td.toc-top { font-weight: bold; }
.toc a { color: inherit; text-decoration: none; }
.page-start { page-break-before: always; }
h2.wtitle { font-size: 15pt; border-bottom: 0.6pt solid #d3d7de; }
h3.wtitle { font-size: 12pt; margin-top: 14pt; }
.wbody h2 { font-size: 11pt; border: 0; margin: 10pt 0 3pt; padding: 0; }
.wbody h3, .wbody h4 { font-size: 10pt; margin: 8pt 0 3pt; }
.wbody ul, .wbody ol { margin: 0 0 6pt; padding-left: 6mm; }
.wbody table { margin: 4pt 0 8pt; }
.wbody th, .wbody td { border: 0.4pt solid #d3d7de; padding: 3pt 4pt; vertical-align: top; text-align: left; }
.wbody th { background: #f1f3f5; }
.wbody blockquote { margin: 0 0 6pt; padding-left: 4mm; border-left: 1.5pt solid #d3d7de; color: #5b6673; }
.wbody img { max-width: 100%; height: auto; }
.wbody a { color: inherit; }
';
		$file = sanitize_title( $club . '-' . $name ) . '.pdf';
		if ( $pdf ) {
			$foot = '<div class="pdf-foot"><table><tr><td>' . $e( $club . ' · ' . $name ) . '</td><td style="text-align:right">' . $e( __( 'Pagina', 'online-basketball-coach' ) ) . ' {PAGENO} / {nbpg}</td></tr></table></div>';
			Pdf::stream( Pdf::render( $css, $h, [ 'title' => $name, 'club' => $this->ctx->club, 'footer' => $foot ] ), $file );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><title>' . $e( $club . ' · ' . $name ) . '</title><style>'
			. 'body{font:11pt/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;max-width:180mm;margin:0 auto;padding:12mm 8mm}' . $css
			. '.club-logo{float:right;height:56px;width:auto;max-width:45mm;margin:0 0 8px 12px;object-fit:contain}'
			. '@media print{body{padding:0}.noprint{display:none}}</style></head><body>'
			. '<p class="noprint muted small">' . $e( __( 'Kies Afdrukken en dan "Opslaan als pdf".', 'online-basketball-coach' ) ) . '</p>'
			. $h . '<script>window.addEventListener("load",function(){window.print();});</script></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput -- body is kses-cleaned, rest escaped
		exit;
	}

	/** Stored page HTML → print HTML: images, [[links]], videos. */
	private function body( array $p, array $titles, array $in, bool $pdf ): string {
		$imgs = json_decode( (string) $p['images'], true ) ?: [];
		$html = (string) $p['body'];
		$html = preg_replace_callback(
			'/src="wikiimg:(\d+)"/',
			function ( $m ) use ( $imgs, $p, $pdf ) {
				$img = $imgs[ $m[1] ] ?? null;
				if ( ! $img ) {
					return 'src=""';
				}
				if ( $pdf ) {
					try {
						return 'src="' . esc_attr( AttachmentStore::file( $this->ctx->club, $img ) ) . '"';
					} catch ( \Throwable $e ) {
						return 'src=""';
					}
				}
				return 'src="' . esc_url( add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( "obc/v1/clubs/{$this->ctx->club}/wiki/{$p['id']}/images/{$m[1]}" ) ) ) . '"';
			},
			$html
		);
		$html = preg_replace( '#<p>\s*(https://[^\s<]+)\s*</p>#', '<p class="small muted">' . esc_html__( 'Video:', 'online-basketball-coach' ) . ' $1</p>', $html );
		return preg_replace_callback(
			'/\[\[([^\]]{1,190})\]\]/',
			static function ( $m ) use ( $titles, $in ) {
				$t = trim( $m[1] );
				if ( preg_match( '/^vaardigheid:\s*(.+)$/i', $t, $s ) ) {
					return $s[1];
				}
				if ( preg_match( '/^document:\s*\d+\s*(?:\|(.*))?$/i', $t, $d ) ) {
					return '<em>' . ( '' !== ( $d[1] ?? '' ) ? $d[1] : esc_html__( 'document', 'online-basketball-coach' ) ) . '</em>';
				}
				$id = $titles[ mb_strtolower( html_entity_decode( $t, ENT_QUOTES ) ) ] ?? 0;
				return $id && isset( $in[ $id ] ) ? '<a href="#p' . $id . '">' . $t . '</a>' : $t;
			},
			$html
		);
	}
}
