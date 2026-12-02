<?php
namespace OBC\Domain\Wiki;

use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Wiki of the coach (overgenomen uit TC Portaal): pages in a tree (parent_id + sort), only for the coach himself. Bodies are HTML cleaned with wp_kses.
 * Images live in the private attachment store and are referenced in the body as src="wikiimg:N" (the app turns that
 * into a download URL). [[Page title]] links and video URLs on their own line are rendered by the app.
 */
final class WikiService {

	public function __construct( private Context $ctx ) {}

	/** The coach writes his own wiki (document.write or club.settings). */
	public function can_write(): bool {
		return $this->ctx->can( 'document.write' ) || $this->ctx->can( 'club.settings' );
	}

	private function need_write(): void {
		if ( ! $this->can_write() ) {
			throw ApiException::forbidden();
		}
	}

	private function all(): array {
		return $this->ctx->repo( 'wiki_pages' )->all( [], [ 'orderby' => 'sort' ] );
	}

	/** Tags as stored: JSON list. */
	private static function tags_of( array $p ): array {
		$t = json_decode( (string) ( $p['tags'] ?? '' ), true );
		return is_array( $t ) ? array_values( array_filter( $t, 'is_string' ) ) : [];
	}

	/** Input (list or comma-separated text) → JSON: trimmed, max 40 characters each, max 15, no duplicates (case-insensitive). */
	private static function tags_in( $raw ): ?string {
		$list = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$out  = [];
		foreach ( $list as $t ) {
			$t = mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $t ) ) ), 0, 40 );
			if ( '' !== $t && ! isset( $out[ mb_strtolower( $t ) ] ) ) {
				$out[ mb_strtolower( $t ) ] = $t;
			}
		}
		$out = array_slice( array_values( $out ), 0, 15 );
		return $out ? wp_json_encode( $out, JSON_UNESCAPED_UNICODE ) : null;
	}

	/** The site's wiki for all coaches lives in the central workspace (ClubService::central_id); 0 when this is that workspace. */
	private function central(): int {
		$c = \OBC\Domain\Core\ClubService::central_id( false );
		return $c && $c !== (int) $this->ctx->club ? $c : 0;
	}

	private function central_repo(): ?\OBC\Infrastructure\Repositories\Repository {
		return $this->central() ? \OBC\Infrastructure\Repositories\Repository::for( 'wiki_pages', $this->central() ) : null;
	}

	/** A page: one of this workspace, or a page of the site wiki (read-only here). [row, central] */
	private function page_any( int $id ): array {
		$own = $this->ctx->repo( 'wiki_pages' )->find( $id );
		if ( $own ) {
			return [ $own, false ];
		}
		$c = $this->central_repo();
		$p = $c ? $c->find( $id ) : null;
		if ( ! $p ) {
			throw ApiException::not_found();
		}
		return [ $p, true ];
	}

	/** GET wiki: own pages plus the pages the site administrator wrote for all coaches (central: true). */
	public function tree(): array {
		$row     = static fn( $p, bool $central ) => [ 'id' => (int) $p['id'], 'parent_id' => $p['parent_id'] ? (int) $p['parent_id'] : null, 'title' => $p['title'], 'tags' => self::tags_of( $p ), 'sort' => (int) $p['sort'], 'central' => $central ];
		$c       = $this->central_repo();
		$central = $c ? array_map( static fn( $p ) => $row( $p, true ), $c->all( [], [ 'orderby' => 'sort' ] ) ) : [];
		return [
			'items'     => array_merge( array_map( static fn( $p ) => $row( $p, false ), $this->all() ), $central ),
			'is_site'   => ! $this->central() && \OBC\Domain\Core\ClubService::central_id( false ) === (int) $this->ctx->club,
			'can_write' => $this->can_write(),
			'pdf_url'   => add_query_arg( array_filter( [ '_wpnonce' => wp_create_nonce( 'wp_rest' ), 'html' => \OBC\Infrastructure\Pdf::available() ? null : 1 ] ), rest_url( "obc/v1/clubs/{$this->ctx->club}/wiki/pdf" ) ),
		];
	}

	/** GET wiki/{id} */
	public function get( int $id, array $extra = [] ): array {
		[ $p, $central ] = $this->page_any( $id );
		$u = $p['updated_by'] ? get_userdata( (int) $p['updated_by'] ) : null;
		return [
			'page' => [
				'id'         => (int) $p['id'],
				'parent_id'  => $p['parent_id'] ? (int) $p['parent_id'] : null,
				'title'      => $p['title'],
				'tags'       => self::tags_of( $p ),
				'body'       => (string) $p['body'],
				'updated_at' => $p['updated_at'],
				'updated_by' => $u ? $u->display_name : null,
				'central'    => $central,
				'image_url'  => add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( "obc/v1/clubs/{$this->ctx->club}/wiki/{$id}/images/0000" ) ),
			],
		] + $this->tree() + $extra;
	}

	/** POST wiki {title, parent_id?, body?, tags?} */
	public function create( array $in ): array {
		$this->need_write();
		$title  = Input::required( Input::str( $in, 'title', 190 ), 'title' );
		$parent = Input::int( $in, 'parent_id' ) ?: null;
		if ( $parent && ! $this->ctx->repo( 'wiki_pages' )->find( $parent ) ) {
			throw ApiException::invalid( 'wiki_parent', __( 'Kies een pagina uit de eigen wiki om deze pagina onder te zetten.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
		}
		$this->unique_title( $title, 0 );
		$id = $this->ctx->repo( 'wiki_pages' )->insert(
			[ 'parent_id' => $parent, 'title' => $title, 'tags' => self::tags_in( $in['tags'] ?? [] ), 'body' => self::clean( (string) ( $in['body'] ?? '' ) ), 'images' => null, 'sort' => $this->next_sort( $parent ), 'created_by' => $this->ctx->user, 'updated_by' => $this->ctx->user ]
		);
		AuditLogger::log( $this->ctx->club, 'wiki.created', 'wiki', $id );
		return $this->get( $id );
	}

	/** PATCH wiki/{id} {title?, body?, parent_id?, tags?} */
	public function update( int $id, array $in ): array {
		$this->need_write();
		$repo = $this->ctx->repo( 'wiki_pages' );
		$p    = $repo->get( $id );
		$data = [ 'updated_by' => $this->ctx->user ];
		if ( isset( $in['title'] ) ) {
			$data['title'] = Input::required( Input::str( $in, 'title', 190 ), 'title' );
			$this->unique_title( $data['title'], $id );
		}
		if ( array_key_exists( 'body', $in ) ) {
			$data['body'] = self::clean( (string) $in['body'] );
		}
		if ( array_key_exists( 'tags', $in ) ) {
			$data['tags'] = self::tags_in( $in['tags'] );
		}
		if ( array_key_exists( 'parent_id', $in ) ) {
			$parent = Input::int( $in, 'parent_id' ) ?: null;
			if ( $parent && ! $repo->find( $parent ) ) {
				throw ApiException::invalid( 'wiki_parent', __( 'Kies een pagina uit de eigen wiki om deze pagina onder te zetten.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
			}
			for ( $walk = $parent, $guard = 0; $walk && $guard < 100; ++$guard ) {
				if ( $walk === $id ) {
					throw ApiException::invalid( 'wiki_cycle', __( 'Een pagina kan niet onder zichzelf of onder een eigen subpagina staan.', 'online-basketball-coach' ), [ 'field' => 'parent_id' ] );
				}
				$walk = (int) ( $repo->find( $walk )['parent_id'] ?? 0 );
			}
			if ( (int) $parent !== (int) $p['parent_id'] ) {
				$data['parent_id'] = $parent;
				$data['sort']      = $this->next_sort( $parent );
			}
		}
		$repo->update( $id, $data );
		AuditLogger::log( $this->ctx->club, 'wiki.updated', 'wiki', $id, [ 'fields' => array_keys( $data ) ] );
		return $this->get( $id, [ 'notice' => __( 'Pagina opgeslagen.', 'online-basketball-coach' ) ] );
	}

	/** POST wiki/{id}/move {dir: up|down}: one place up or down among its siblings. */
	public function move( int $id, array $in ): array {
		$this->need_write();
		$repo = $this->ctx->repo( 'wiki_pages' );
		$p    = $repo->get( $id );
		$sibs = array_values( array_filter( $this->all(), static fn( $x ) => (int) $x['parent_id'] === (int) $p['parent_id'] ) );
		usort( $sibs, static fn( $a, $b ) => [ (int) $a['sort'], (int) $a['id'] ] <=> [ (int) $b['sort'], (int) $b['id'] ] );
		$ids = array_map( static fn( $x ) => (int) $x['id'], $sibs );
		$i   = array_search( $id, $ids, true );
		$j   = 'up' === ( $in['dir'] ?? '' ) ? $i - 1 : $i + 1;
		if ( false !== $i && $j >= 0 && $j < count( $ids ) ) {
			[ $ids[ $i ], $ids[ $j ] ] = [ $ids[ $j ], $ids[ $i ] ];
			foreach ( $ids as $n => $sid ) {
				$repo->update( $sid, [ 'sort' => $n + 1 ] );
			}
		}
		return $this->get( $id );
	}

	/** DELETE wiki/{id}: only without subpages. */
	public function delete( int $id ): array {
		$this->need_write();
		$repo = $this->ctx->repo( 'wiki_pages' );
		$p    = $repo->get( $id );
		if ( array_filter( $this->all(), static fn( $x ) => (int) $x['parent_id'] === $id ) ) {
			throw ApiException::conflict( 'has_children', __( 'Deze pagina heeft subpagina\'s. Verplaats of verwijder die eerst.', 'online-basketball-coach' ) );
		}
		foreach ( (array) ( json_decode( (string) $p['images'], true ) ?: [] ) as $img ) {
			AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $img['path'] ?? '' ] );
		}
		$repo->delete( $id );
		AuditLogger::log( $this->ctx->club, 'wiki.deleted', 'wiki', $id, [ 'title' => $p['title'] ] );
		return $this->tree() + [ 'parent_id' => $p['parent_id'] ? (int) $p['parent_id'] : null ];
	}

	/** GET wiki/search?q= : title, tags and text; title hits first, then tags, with a fragment around the hit. */
	public function search( array $q ): array {
		$term = trim( (string) ( $q['q'] ?? '' ) );
		if ( mb_strlen( $term ) < 2 ) {
			return [ 'items' => [] ];
		}
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, title, tags, body FROM ' . Db::table( 'wiki_pages' ) . ' WHERE club_id IN (%d, %d) AND (title LIKE %s OR tags LIKE %s OR body LIKE %s) ORDER BY club_id = %d DESC, (title LIKE %s) DESC, (tags LIKE %s) DESC, title LIMIT 40', $this->ctx->club, $this->central() ?: $this->ctx->club, $like, $like, $like, $this->ctx->club, $like, $like ), // phpcs:ignore
			ARRAY_A
		) ?: [];
		$out = [];
		foreach ( $rows as $r ) {
			$text  = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', (string) $r['body'] ) ), ENT_QUOTES ) ) );
			$pos   = mb_stripos( $text, $term );
			$title = false !== mb_stripos( $r['title'], $term );
			$tags  = self::tags_of( $r );
			$tag   = array_values( array_filter( $tags, static fn( $t ) => false !== mb_stripos( $t, $term ) ) );
			if ( ! $title && ! $tag && false === $pos ) {
				continue;
			}
			$snip  = false === $pos ? mb_substr( $text, 0, 160 ) : ( $pos > 60 ? '…' : '' ) . mb_substr( $text, max( 0, $pos - 60 ), 180 );
			$out[] = [ 'id' => (int) $r['id'], 'title' => $r['title'], 'tags' => $tags, 'snippet' => ( ! $title && false === $pos ) ? sprintf( __( 'Tag: %s', 'online-basketball-coach' ), implode( ', ', $tag ) ) : $snip . ( mb_strlen( $text ) > 180 ? '…' : '' ) ];
		}
		return [ 'items' => $out ];
	}

	/** POST wiki/{id}/images (file): png or jpg; returns the image number for src="wikiimg:N". */
	public function add_image( int $id, ?array $file ): array {
		$this->need_write();
		$repo = $this->ctx->repo( 'wiki_pages' );
		$p    = $repo->get( $id );
		if ( ! $file || empty( $file['name'] ) ) {
			throw ApiException::invalid( 'no_file', __( 'Kies een afbeelding.', 'online-basketball-coach' ) );
		}
		$row = AttachmentStore::store( $this->ctx->club, $file );
		if ( ! in_array( $row['mime'], [ 'image/png', 'image/jpeg' ], true ) ) {
			AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $row['path'] ] );
			throw ApiException::invalid( 'file_type', __( 'Kies een afbeelding als png of jpg.', 'online-basketball-coach' ) );
		}
		$imgs = json_decode( (string) $p['images'], true ) ?: [];
		$n    = 1 + max( array_merge( [ 0 ], array_map( 'intval', array_keys( $imgs ) ) ) );
		$imgs[ (string) $n ] = [ 'path' => $row['path'], 'mime' => $row['mime'], 'filename' => $row['filename'] ?? 'afbeelding' ];
		$repo->update( $id, [ 'images' => wp_json_encode( (object) $imgs ) ] );
		return [ 'n' => $n ];
	}

	/** GET wiki/{id}/images/{n} */
	public function image( int $id, int $n ): void {
		[ $p, $central ] = $this->page_any( $id );
		$imgs = json_decode( (string) $p['images'], true ) ?: [];
		if ( empty( $imgs[ (string) $n ]['path'] ) ) {
			throw ApiException::not_found();
		}
		AttachmentStore::stream( $central ? $this->central() : $this->ctx->club, [ 'kind' => 'file' ] + $imgs[ (string) $n ] );
	}

	/**
	 * Wiki pages from an exchange file: [{ref, title, parent (ref), tags, body}], parents before children. A page whose
	 * title is already in the wiki is not added again (its children go under that page). Pictures in a body are
	 * <img src="file:KEY"> with KEY in $files; $store turns such a file into a stored png or jpg ([path, mime]) or null.
	 * Returns [added, already there].
	 */
	public function import_pages( array $pages, array $files, bool $dry, callable $store ): array {
		$this->need_write();
		$have = [];
		foreach ( $this->all() as $p ) {
			$have[ mb_strtolower( trim( (string) $p['title'] ) ) ] = (int) $p['id'];
		}
		$repo  = $this->ctx->repo( 'wiki_pages' );
		$ref   = [];
		$added = 0;
		$exist = 0;
		foreach ( $pages as $pg ) {
			$title = mb_substr( trim( sanitize_text_field( (string) ( $pg['title'] ?? '' ) ) ), 0, 190 );
			$key   = mb_strtolower( $title );
			$r     = (string) ( $pg['ref'] ?? '' );
			if ( '' === $title ) {
				continue;
			}
			if ( isset( $have[ $key ] ) ) {
				$ref[ $r ] = $have[ $key ];
				++$exist;
				continue;
			}
			if ( $dry ) {
				$have[ $key ] = -1;
				++$added;
				continue;
			}
			$parent = (int) ( $ref[ (string) ( $pg['parent'] ?? '' ) ] ?? 0 );
			$parent = $parent > 0 ? $parent : null;
			$id     = $repo->insert( [ 'parent_id' => $parent, 'title' => $title, 'tags' => self::tags_in( $pg['tags'] ?? [] ), 'body' => '', 'images' => null, 'sort' => $this->next_sort( $parent ), 'created_by' => $this->ctx->user, 'updated_by' => $this->ctx->user ] );
			$imgs   = [];
			$body   = preg_replace_callback(
				'#<img\b[^>]*?src="file:([A-Za-z0-9_-]+)"[^>]*>#i',
				static function ( $m ) use ( &$imgs, $files, $store ) {
					$row = $store( $files[ $m[1] ] ?? null );
					if ( ! $row ) {
						return '';
					}
					$n                   = count( $imgs ) + 1;
					$imgs[ (string) $n ] = [ 'path' => $row['path'], 'mime' => $row['mime'], 'filename' => 'afbeelding-' . $n ];
					$alt                 = preg_match( '#alt="([^"]*)"#i', $m[0], $a ) ? $a[1] : '';
					return '<img src="wikiimg:' . $n . '" alt="' . $alt . '">';
				},
				(string) ( $pg['body'] ?? '' )
			);
			$repo->update( $id, [ 'body' => self::clean( (string) $body ), 'images' => $imgs ? wp_json_encode( (object) $imgs ) : null ] );
			AuditLogger::log( $this->ctx->club, 'wiki.created', 'wiki', $id );
			$have[ $key ] = $id;
			$ref[ $r ]    = $id;
			++$added;
		}
		return [ $added, $exist ];
	}

	private function next_sort( ?int $parent ): int {
		$sorts = array_map( static fn( $x ) => (int) $x['sort'], array_filter( $this->all(), static fn( $x ) => (int) $x['parent_id'] === (int) $parent ) );
		return 1 + max( array_merge( [ 0 ], $sorts ) );
	}

	/** Titles are unique per club, so [[Title]] links are unambiguous. */
	private function unique_title( string $title, int $except ): void {
		foreach ( $this->all() as $x ) {
			if ( (int) $x['id'] !== $except && 0 === strcasecmp( trim( $x['title'] ), trim( $title ) ) ) {
				throw ApiException::conflict( 'duplicate_title', __( 'Er is al een pagina met deze titel.', 'online-basketball-coach' ), [ 'field' => 'title', 'existing_id' => (int) $x['id'] ] );
			}
		}
	}

	public static function clean( string $html ): string {
		$html = preg_replace( [ '#<div[^>]*>#i', '#</div>#i' ], [ '<p>', '</p>' ], $html );
		$cell = [ 'colspan' => true, 'rowspan' => true ];
		$tags = [
			'h2' => [], 'h3' => [], 'h4' => [], 'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
			'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [], 'hr' => [], 'code' => [], 'pre' => [],
			'a' => [ 'href' => true, 'title' => true ], 'img' => [ 'src' => true, 'alt' => true ],
			'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => $cell, 'td' => $cell,
		];
		$html = wp_kses( (string) $html, $tags, array_merge( wp_allowed_protocols(), [ 'wikiimg' ] ) );
		$html = preg_replace( '#<p>\s*(?:&nbsp;|\s)*</p>#i', '', $html );
		return mb_substr( trim( $html ), 0, 500000 );
	}
}
