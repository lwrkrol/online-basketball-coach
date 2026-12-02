<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Pdf;

defined( 'ABSPATH' ) || exit;

/** Word import (two steps: preview the headings, then create a draft) and the PDF of a plan. */
final class PlanImport {

	public function __construct( private Context $ctx ) {}

	/**
	 * Splits a .docx into sections at its level-1 headings (level 2 when the document has no level-1 headings).
	 * Lists become "- " lines, tables "a | b | c" lines. Images are skipped.
	 *
	 * @return array<int, array{title:string, body:string}>
	 */
	public static function sections( string $path ): array {
		if ( ! class_exists( '\ZipArchive' ) || ! class_exists( '\DOMDocument' ) ) {
			throw ApiException::invalid( 'unsupported', __( 'Word-bestanden lezen is op deze server niet mogelijk (zip of dom ontbreekt).', 'online-basketball-coach' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path ) || false === ( $xml = $zip->getFromName( 'word/document.xml' ) ) ) {
			throw ApiException::invalid( 'file_type', __( 'Dit is geen leesbaar Word-bestand (.docx).', 'online-basketball-coach' ) );
		}
		$zip->close();
		$dom = new \DOMDocument();
		$dom->loadXML( $xml, LIBXML_NONET ); // no network access; external entities are not loaded
		$x   = new \DOMXPath( $dom );
		$x->registerNamespace( 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );
		$blocks = [];
		foreach ( $x->query( '/w:document/w:body/*' ) as $node ) {
			if ( 'tbl' === $node->localName ) {
				foreach ( $x->query( './/w:tr', $node ) as $tr ) {
					$cells    = array_map( static fn( $tc ) => trim( $tc->textContent ), iterator_to_array( $x->query( './w:tc', $tr ) ) );
					$blocks[] = [ 0, implode( ' | ', $cells ) ];
				}
				continue;
			}
			if ( 'p' !== $node->localName ) {
				continue;
			}
			$text  = trim( implode( '', array_map( static fn( $t ) => $t->textContent, iterator_to_array( $x->query( './/w:t', $node ) ) ) ) );
			$st    = $x->query( './w:pPr/w:pStyle/@w:val', $node )->item( 0 );
			$style = $st ? (string) $st->nodeValue : '';
			$level = preg_match( '/^(heading|kop)\s*([12])$/i', $style, $m ) ? (int) $m[2] : ( preg_match( '/^(title|titel)$/i', $style ) ? 1 : 0 );
			$list  = $x->query( './w:pPr/w:numPr', $node )->length > 0;
			if ( '' !== $text ) {
				$blocks[] = [ $level, $list && ! $level ? '- ' . $text : $text ];
			}
		}
		$split = array_filter( $blocks, static fn( $b ) => 1 === $b[0] ) ? 1 : 2;
		$out   = [];
		$cur   = null;
		foreach ( $blocks as [ $level, $text ] ) {
			if ( $level && $level <= $split ) {
				if ( $cur ) {
					$out[] = $cur;
				}
				$cur = [ 'title' => mb_substr( $text, 0, 160 ), 'body' => '' ];
				continue;
			}
			$cur         ??= [ 'title' => __( 'Inleiding', 'online-basketball-coach' ), 'body' => '' ];
			$cur['body'] .= ( '' === $cur['body'] ? '' : "\n" ) . $text;
		}
		if ( $cur ) {
			$out[] = $cur;
		}
		return $out;
	}

	/** POST plan/import (file): preview of the sections; nothing is created yet. */
	public function preview( ?array $file ): array {
		if ( ! $this->ctx->can( 'document.write' ) ) {
			throw ApiException::forbidden();
		}
		if ( ! $file || empty( $file['tmp_name'] ) || ! preg_match( '/\.docx$/i', (string) ( $file['name'] ?? '' ) ) ) {
			throw ApiException::invalid( 'file_type', __( 'Kies een Word-bestand (.docx).', 'online-basketball-coach' ) );
		}
		$sections = self::sections( (string) $file['tmp_name'] );
		if ( ! $sections ) {
			throw ApiException::invalid( 'empty', __( 'In dit document staat geen tekst.', 'online-basketball-coach' ) );
		}
		$stored = AttachmentStore::store( $this->ctx->club, $file );
		$token  = wp_generate_password( 20, false, false );
		set_transient( 'obc_planimp_' . $this->ctx->club . '_' . $this->ctx->user . '_' . $token, [ 'sections' => $sections, 'path' => $stored['path'], 'filename' => $stored['filename'] ], HOUR_IN_SECONDS );
		return [
			'token'    => $token,
			'filename' => $stored['filename'],
			'sections' => array_map( static fn( $s, $n ) => [ 'index' => $n, 'title' => $s['title'], 'chars' => mb_strlen( $s['body'] ), 'preview' => mb_substr( $s['body'], 0, 160 ) ], $sections, array_keys( $sections ) ),
			'chapters' => array_column( PlanService::default_chapters(), 1 ),
		];
	}

	/** POST plan/import/apply {token, sections: [{index, include, title}]}: a new draft with the chosen sections. */
	public function apply( array $in ): array {
		if ( ! $this->ctx->can( 'document.write' ) ) {
			throw ApiException::forbidden();
		}
		$key  = 'obc_planimp_' . $this->ctx->club . '_' . $this->ctx->user . '_' . preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $in['token'] ?? '' ) );
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			throw ApiException::conflict( 'expired', __( 'De voorbereiding is verlopen. Kies het bestand opnieuw.', 'online-basketball-coach' ) );
		}
		$choice = [];
		foreach ( (array) ( $in['sections'] ?? [] ) as $s ) {
			if ( isset( $s['index'] ) && ! empty( $s['include'] ) && isset( $data['sections'][ (int) $s['index'] ] ) ) {
				$choice[] = [ 'title' => sanitize_text_field( (string) ( $s['title'] ?? '' ) ) ?: $data['sections'][ (int) $s['index'] ]['title'], 'body' => $data['sections'][ (int) $s['index'] ]['body'] ];
			}
		}
		if ( ! $choice ) {
			throw ApiException::invalid( 'nothing_selected', __( 'Kies minstens één onderdeel.', 'online-basketball-coach' ) );
		}
		$season = \OBC\Domain\Core\SeasonService::current( $this->ctx );
		$id     = Db::transaction(
			function () use ( $choice, $season, $data ) {
				$id = $this->ctx->repo( 'plans' )->insert( [ 'season_id' => $season ? (int) $season['id'] : null, 'title' => sprintf( __( 'Technisch opleidingsplan %s', 'online-basketball-coach' ), $season['name'] ?? '' ), 'status' => 'draft', 'source_file' => $data['path'], 'created_by' => $this->ctx->user ] );
				$n  = 0;
				foreach ( $choice as $c ) {
					$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $id, 'kind' => 'text', 'title' => mb_substr( $c['title'], 0, 160 ), 'body' => $c['body'], 'sort' => ++$n ] );
				}
				$this->ctx->repo( 'plan_chapters' )->insert( [ 'plan_id' => $id, 'kind' => 'skills', 'title' => __( 'Opleidingslijn', 'online-basketball-coach' ), 'body' => '', 'sort' => ++$n ] );
				return $id;
			}
		);
		delete_transient( $key );
		AuditLogger::log( $this->ctx->club, 'plan.imported', 'plan', $id, [ 'sections' => count( $choice ) ] );
		return ( new PlanService( $this->ctx ) )->detail( $id, [ 'notice' => __( 'Geïmporteerd als concept. Verplaats de opleidingslijn naar de juiste plek en vul de vaardigheden in.', 'online-basketball-coach' ) ] );
	}

	/* ---------- PDF ---------- */

	public function pdf( int $id ): void {
		if ( ! Pdf::available() ) {
			throw ApiException::conflict( 'pdf_unavailable', Pdf::unavailable_message( __( 'Pdf maken is op deze server niet ingesteld. Gebruik Afdrukken in de browser.', 'online-basketball-coach' ) ) );
		}
		$p    = ( new PlanService( $this->ctx ) )->detail( $id )['plan'];
		$e    = static fn( $s ) => esc_html( (string) $s );
		$club = (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT name FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $this->ctx->club ) ); // phpcs:ignore
		$h    = '<div class="kicker">' . $e( $club . ( $p['season'] ? ' · ' . $p['season']['name'] : '' ) ) . '</div><h1>' . $e( $p['title'] ) . '</h1>';
		$h   .= '<p class="muted">' . ( 'adopted' === $p['status'] || 'archived' === $p['status'] ? $e( sprintf( __( 'Vastgesteld op %1$s%2$s', 'online-basketball-coach' ), get_date_from_gmt( (string) $p['adopted_at'], 'j-n-Y' ), $p['decision'] ? ' · ' . $p['decision']['ref'] : '' ) ) : $e( __( 'Concept', 'online-basketball-coach' ) ) ) . '</p>';
		foreach ( $p['chapters'] as $n => $c ) {
			$h .= '<h2>' . ( $n + 1 ) . '. ' . $e( $c['title'] ) . '</h2>';
			if ( '' !== trim( $c['body'] ) ) {
				$h .= '<div class="chapter">' . \OBC\Infrastructure\Html::clean( $c['body'] ) . '</div>';
			}
			if ( 'skills' === $c['kind'] ) {
				foreach ( $p['categories'] as $cat ) {
					$list = array_values( array_filter( $p['skills'], static fn( $s ) => $s['category_id'] === $cat['id'] ) );
					if ( ! $list ) {
						continue;
					}
					$h .= '<h3>' . $e( $cat['name'] ) . '</h3><table class="list">';
					foreach ( $list as $s ) {
						$h .= '<tr><td style="width:46mm"><b>' . $e( $s['title'] ) . '</b>' . ( $s['repeats_of'] ? '<br><span class="tag">' . $e( __( 'herhaling', 'online-basketball-coach' ) ) . '</span>' : '' ) . '</td><td style="width:26mm" class="small">' . $e( $s['type']['name'] ?? '' ) . '</td><td>' . ( $s['accent'] ? nl2br( $e( $s['accent'] ) ) : SkillLibrary::description_html( $s['description'] ) ) . ( ! $s['accent'] && $s['points'] ? '<ul class="small">' . implode( '', array_map( static fn( $x ) => '<li>' . $e( $x ) . '</li>', $s['points'] ) ) . '</ul>' : '' ) . implode( '', array_map( static fn( $m ) => '<br><span class="small muted">' . $e( $m['url'] ) . '</span>', array_filter( $s['media'], static fn( $m ) => 'video' === $m['kind'] ) ) ) . '</td></tr>';
					}
					$h .= '</table>';
				}
			}
		}
		$foot = '<div class="pdf-foot"><table><tr><td>' . $e( $club ) . '</td><td style="text-align:right">' . $e( __( 'Pagina', 'online-basketball-coach' ) ) . ' {PAGENO} / {nbpg}</td></tr></table></div>';
		AuditLogger::log( $this->ctx->club, 'plan.pdf_downloaded', 'plan', $id );
		Pdf::stream( Pdf::render( Pdf::base_css(), $h, [ 'title' => $p['title'], 'club' => $this->ctx->club, 'footer' => $foot, 'watermark' => 'draft' === $p['status'] ? __( 'CONCEPT', 'online-basketball-coach' ) : '' ] ), sanitize_title( $p['title'] ) . '.pdf' );
	}
}
