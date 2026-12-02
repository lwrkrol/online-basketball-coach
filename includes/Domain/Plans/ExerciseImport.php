<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * The exercises of onlinebasketballcoach.nl (data/exercises/onlinebasketballcoach.json.gz, made from a full export of
 * the old site) into the central exercise bank. Only the site administrator, only in the central bank, in batches.
 * Texts, phase, players, intensity, linked skills (by name), videos and diagrams come from the file; pictures are
 * copied from this site's uploads folder when the plugin runs on the old site, else downloaded from it.
 * Already imported exercises are remembered (option obc_ex_import: source id => exercise id) and skipped.
 */
final class ExerciseImport {

	private const FILE   = 'data/exercises/onlinebasketballcoach.json.gz';
	private const OPTION = 'obc_ex_import';
	private const BATCH  = 15;

	public function __construct( private Context $ctx ) {}

	public static function available(): bool {
		return is_readable( OBC_DIR . self::FILE );
	}

	private function need(): void {
		if ( ! Policy::is_platform_admin( (int) $this->ctx->user ) || (int) $this->ctx->club !== ClubService::central_id( false ) ) {
			throw ApiException::forbidden();
		}
		if ( ! self::available() ) {
			throw ApiException::not_found();
		}
	}

	private static function data(): array {
		static $d = null;
		if ( null === $d ) {
			$raw = gzdecode( (string) file_get_contents( OBC_DIR . self::FILE ) ); // phpcs:ignore
			$d   = json_decode( (string) $raw, true ) ?: [ 'items' => [] ];
			$d['items'] = ContentI18n::exercises( (array) ( $d['items'] ?? [] ) );
		}
		return $d;
	}

	/** Source id => exercise id, for exercises that still exist. */
	private function done(): array {
		$map = get_option( self::OPTION, [] );
		$map = is_array( $map ) ? array_map( 'intval', $map ) : [];
		if ( ! $map ) {
			return [];
		}
		global $wpdb;
		$t    = \OBC\Infrastructure\Db::table( 'exercises' );
		$live = array_flip( array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . $t . ' WHERE id IN (' . implode( ',', array_map( 'intval', $map ) ) . ')' ) ) ); // phpcs:ignore
		return array_filter( $map, static fn( $id ) => isset( $live[ $id ] ) );
	}

	/** GET exercises/import-obc: every exercise in the file, with what it brings and whether it is already in. */
	public function preview(): array {
		$this->need();
		$done   = $this->done();
		$phases = ExerciseService::phase_labels();
		$items  = [];
		foreach ( self::data()['items'] as $it ) {
			$text    = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( preg_replace( '#</?(p|li|h[1-6]|ul|ol|br)\b[^>]*>#i', ' ', (string) $it['description'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$items[] = [
				'src'         => (int) $it['src'],
				'title'       => (string) $it['title'],
				'goal'        => (string) $it['goal'],
				'excerpt'     => mb_strlen( $text ) > 160 ? rtrim( mb_substr( $text, 0, 157 ) ) . '…' : $text,
				'phase'       => $phases[ $it['phase'] ] ?? $it['phase'],
				'skills'      => $it['skills'],
				'tags'        => $it['tags'],
				'diagrams'    => count( $it['diagrams'] ),
				'images'      => count( $it['images'] ),
				'videos'      => count( $it['videos'] ),
				'min_players' => $it['min_players'],
				'intensity'   => $it['intensity'],
				'url'         => $it['url'],
				'exists'      => isset( $done[ (int) $it['src'] ] ),
			];
		}
		return [ 'items' => $items, 'local' => $this->local_uploads(), 'batch' => self::BATCH ];
	}

	/** True when this site is the old site: pictures are copied from its uploads folder. */
	private function local_uploads(): bool {
		$d = self::data();
		return untrailingslashit( (string) wp_upload_dir( null, false )['baseurl'] ) === untrailingslashit( (string) ( $d['uploads'] ?? '' ) );
	}

	/**
	 * POST exercises/import-obc {srcs: [...]}: imports at most BATCH exercises; the app sends the selection in parts.
	 * Returns per exercise ok / skipped / error (with the reason) and warnings about pictures.
	 */
	public function import( array $in ): array {
		$this->need();
		@set_time_limit( 300 ); // phpcs:ignore
		$want  = array_slice( array_values( array_unique( array_map( 'intval', (array) ( $in['srcs'] ?? [] ) ) ) ), 0, self::BATCH );
		$by    = array_column( self::data()['items'], null, 'src' );
		$done  = $this->done();
		$ex    = new ExerciseService( $this->ctx );
		$skill = $this->skill_ids( array_merge( ...array_map( static fn( $s ) => $by[ $s ]['skills'] ?? [], $want ) ) );
		$res   = [];
		foreach ( $want as $src ) {
			$it = $by[ $src ] ?? null;
			if ( ! $it ) {
				$res[] = [ 'src' => $src, 'status' => 'error', 'message' => __( 'Niet gevonden in het importbestand.', 'online-basketball-coach' ) ];
				continue;
			}
			if ( isset( $done[ $src ] ) ) {
				$res[] = [ 'src' => $src, 'status' => 'skipped' ];
				continue;
			}
			$warn   = [];
			$images = [];
			foreach ( $it['images'] as $img ) {
				try {
					$images[] = $this->image( $img );
				} catch ( ApiException $e ) {
					$warn[] = sprintf( '%s: %s', basename( (string) $img['file'] ), $e->getMessage() );
				}
			}
			try {
				$id = $ex->import_one(
					[
						'title'       => $it['title'],
						'tags'        => $it['tags'] ?? [],
						'goal'        => $it['goal'] ? '<p>' . esc_html( $it['goal'] ) . '</p>' : '',
						'description' => $it['description'],
						'variation'   => $it['variation'],
						'phase'       => $it['phase'],
						'skill_ids'   => array_values( array_filter( array_map( static fn( $t ) => $skill[ mb_strtolower( $t ) ] ?? 0, $it['skills'] ) ) ),
						'min_players' => $it['min_players'],
						'intensity'   => $it['intensity'],
						'videos'      => $it['videos'],
						'diagrams'    => $it['diagrams'],
					],
					$images
				);
				$done[ $src ] = $id;
				update_option( self::OPTION, $done, false );
				$res[] = [ 'src' => $src, 'status' => 'ok', 'id' => $id, 'warnings' => $warn ];
			} catch ( ApiException $e ) {
				foreach ( $images as $m ) {
					AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
				}
				$res[] = [ 'src' => $src, 'status' => 'error', 'message' => $e->getMessage() ];
			}
		}
		\OBC\Domain\Core\CentralBank::link_exercise_ages( $this->ctx );
		return [ 'results' => $res ];
	}

	/**
	 * Imported exercises get the skills of the import file again (the skills of onlinebasketballcoach.nl) and the age
	 * categories of those skills. For the migration that took the Masterplan out of the central bank.
	 */
	public function relink(): int {
		$by    = array_column( self::data()['items'], null, 'src' );
		$done  = $this->done();
		$skill = $this->skill_ids( array_merge( [], ...array_values( array_map( static fn( $s ) => $by[ $s ]['skills'] ?? [], array_keys( $done ) ) ) ) );
		$repo  = $this->ctx->repo( 'exercises' );
		$n     = 0;
		foreach ( $done as $src => $id ) {
			if ( ! isset( $by[ $src ] ) ) {
				continue;
			}
			$ids = array_values( array_unique( array_filter( array_map( static fn( $t ) => $skill[ mb_strtolower( $t ) ] ?? 0, $by[ $src ]['skills'] ) ) ) );
			try {
				$repo->update( (int) $id, [ 'skill_ids' => $ids ? implode( ',', $ids ) : null, 'category_ids' => null ] );
				++$n;
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		\OBC\Domain\Core\CentralBank::link_exercise_ages( $this->ctx );
		return $n;
	}

	/** Skill title (lower case) => id in the bank; Masterplan and skill-bank skills it does not have yet are added. */
	private function skill_ids( array $titles ): array {
		$have = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $r ) {
			$have[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
		}
		$missing = array_values( array_unique( array_filter( $titles, static fn( $t ) => ! isset( $have[ mb_strtolower( $t ) ] ) ) ) );
		if ( $missing ) {
			$want = array_flip( array_map( 'mb_strtolower', $missing ) );
			$tpls = PlanService::templates( $this->ctx );
			$rows = array_values( array_filter( (array) ( reset( $tpls )['skills'] ?? [] ), static fn( $r ) => isset( $want[ mb_strtolower( (string) $r['title'] ) ] ) ) );
			if ( $rows ) {
				$lib = new SkillLibrary( $this->ctx );
				$lib->import( [ 'rows' => array_map( static fn( $row, $n ) => array_diff_key( $row, [ 'start' => 1, 'repeat' => 1 ] ) + [ '_line' => $n + 1 ], $rows, array_keys( $rows ) ), 'dry_run' => false, 'update_existing' => false, 'source' => 'template' ] );
				$lib->link_related_by_title( $rows );
				foreach ( SkillLibrary::visible_rows( $this->ctx ) as $r ) {
					$have[ mb_strtolower( trim( (string) $r['title'] ) ) ] = (int) $r['id'];
				}
			}
		}
		return $have;
	}

	/** A picture of the old site into the bank: from this site's uploads folder, else downloaded. */
	private function image( array $img ): array {
		$file = (string) ( $img['file'] ?? '' );
		if ( $this->local_uploads() && $file && ! str_contains( $file, '..' ) ) {
			$src = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . $file;
			if ( is_readable( $src ) ) {
				$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $src ) : null;
				$ext  = [ 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp' ][ $mime ] ?? null;
				if ( $ext && filesize( $src ) <= AttachmentStore::MAX_BYTES ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
					$tmp = wp_tempnam( 'obc-img' );
					if ( @copy( $src, $tmp ) ) { // phpcs:ignore
						return [ 'k' => 'image', 'path' => AttachmentStore::store_local( $this->ctx->club, $tmp, $ext ), 'mime' => $mime, 'src' => mb_substr( (string) $img['url'], 0, 500 ) ];
					}
				}
			}
		}
		return SkillMedia::remote( $this->ctx->club, (string) $img['url'] );
	}
}
