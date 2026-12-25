<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * The leerlijn of the site (version 3: themes, learning goals, phases A/T/V per age). One set for the whole site,
 * kept as immutable versions: an import becomes a draft, the site administrator publishes it, an older version can be
 * put back. Coaches only see the published version, and only on the Dutch site (the source is the NBB Masterplan).
 */
final class Leerlijn {

	private static ?array $current = null;

	/** @var array|null|false The leerlijn in the plugin; false = not read yet. */
	private static $bundled = false;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'obc_lrn_versions';
	}

	/** Shown to coaches: Dutch site and a published version. */
	public static function enabled(): bool {
		return \OBC\Domain\Plans\ContentI18n::nbb() && null !== self::current();
	}

	/** Published dataset with its version: ['id', 'label', 'data' => [...]] or null. */
	public static function current(): ?array {
		if ( null === self::$current ) {
			global $wpdb;
			$t   = self::table();
			$row = $wpdb->get_row( "SELECT id, label, data, published_at FROM {$t} WHERE status = 'published' ORDER BY published_at DESC, id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore
			$data = $row ? json_decode( (string) $row['data'], true ) : null;
			self::$current = is_array( $data ) ? [ 'id' => (int) $row['id'], 'label' => (string) $row['label'], 'published_at' => $row['published_at'], 'data' => $data ] : [];
		}
		return self::$current ?: null;
	}

	public static function forget(): void {
		self::$current = null;
		self::$bundled = false;
		Classifier::forget();
	}

	/* ---------- lookups on the published version ---------- */

	public static function goals(): array {
		$c = self::current();
		return $c ? array_column( $c['data']['goals'], null, 'code' ) : [];
	}

	public static function skills(): array {
		$c = self::current();
		return $c ? array_column( $c['data']['skills'], null, 'code' ) : [];
	}

	/** The skills a workspace works with: the published leerlijn (OBC has no own skills; kept for code shared with TC Portaal). */
	public static function skills_for( int $club = 0, bool $archived = false ): array {
		return self::skills();
	}

	/** Skill codes from input (array or csv) that the club's leerlijn has, as csv (null when none). */
	public static function codes_in( $in, int $max = 30, int $club = 0 ): ?string {
		$skills = self::skills_for( $club );
		$codes  = array_values( array_filter( Classifier::skill_codes( is_array( $in ) ? implode( ',', array_map( 'strval', array_filter( $in, 'is_scalar' ) ) ) : (string) $in ), static fn( $c ) => isset( $skills[ $c ] ) ) );
		return $codes ? implode( ',', array_slice( $codes, 0, $max ) ) : null;
	}

	/** Stored codes → [{code, name, goal}] for the app (codes the leerlijn no longer has are left out). */
	public static function codes_out( $csv, int $club = 0 ): array {
		$skills = self::skills_for( $club, true );
		$out    = [];
		foreach ( Classifier::skill_codes( (string) $csv ) as $c ) {
			if ( isset( $skills[ $c ] ) ) {
				$out[] = [ 'code' => $c, 'name' => (string) $skills[ $c ]['name'], 'goal' => (string) ( $skills[ $c ]['goal'] ?? '' ) ] ;
			}
		}
		return $out;
	}

	/* ---------- versions (site administrator) ---------- */

	public static function versions(): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			static fn( $r ) => [ 'id' => (int) $r['id'], 'label' => $r['label'], 'filename' => $r['filename'], 'sha256' => $r['sha256'], 'status' => $r['status'], 'created_at' => $r['created_at'], 'published_at' => $r['published_at'], 'report' => json_decode( (string) $r['report'], true ) ?: [] ],
			(array) $wpdb->get_results( "SELECT id, label, filename, sha256, status, report, created_at, published_at FROM {$t} ORDER BY id DESC LIMIT 50", ARRAY_A ) // phpcs:ignore
		);
	}

	public static function version( int $id ): ?array {
		global $wpdb;
		$t = self::table();
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore
		if ( ! $r ) {
			return null;
		}
		$r['data']   = json_decode( (string) $r['data'], true ) ?: [];
		$r['report'] = json_decode( (string) $r['report'], true ) ?: [];
		return $r;
	}

	/**
	 * Reads and checks a workbook and keeps it as a draft. The same file (same sha256) again gives the version that is
	 * already there. Returns the version id.
	 */
	public static function stage( string $path, string $filename, int $user ): int {
		global $wpdb;
		$t    = self::table();
		$hash = hash_file( 'sha256', $path );
		$have = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE sha256 = %s ORDER BY id DESC LIMIT 1", $hash ) ); // phpcs:ignore
		if ( $have ) {
			return $have;
		}
		$res    = Dataset::from_sheets( XlsxReader::read( $path ) );
		$res['data'] = \OBC\Domain\Plans\Terms::apply_all( $res['data'] ); // the preferred terms (e.g. fast break)
		$cur    = self::current();
		$report = [ 'errors' => $res['errors'], 'warnings' => $res['warnings'], 'counts' => $res['counts'], 'diff' => $cur ? self::diff( $cur['data'], $res['data'] ) : null ];
		$now    = current_time( 'mysql', true );
		$wpdb->insert(
			$t,
			[
				'label'      => mb_substr( $res['data']['label'] ?: sanitize_file_name( $filename ), 0, 120 ),
				'filename'   => mb_substr( sanitize_file_name( $filename ), 0, 190 ),
				'sha256'     => $hash,
				'status'     => 'draft',
				'data'       => wp_json_encode( $res['data'] ),
				'report'     => wp_json_encode( $report ),
				'created_by' => $user ?: null,
				'created_at' => $now,
			]
		);
		return (int) $wpdb->insert_id;
	}

	/** What changes for coaches: goals and skills whose phase per age differs, and new or removed ones. */
	public static function diff( array $old, array $new ): array {
		$out = [];
		foreach ( [ 'goals' => 'code', 'skills' => 'code', 'principles' => 'id' ] as $set => $key ) {
			$a       = array_column( (array) ( $old[ $set ] ?? [] ), null, $key );
			$b       = array_column( (array) ( $new[ $set ] ?? [] ), null, $key );
			$changes = [];
			foreach ( $b as $k => $x ) {
				if ( ! isset( $a[ $k ] ) ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'new' ];
					continue;
				}
				foreach ( Dataset::AGES as $age ) {
					$p = $a[ $k ]['ages'][ $age ] ?? null;
					$q = $x['ages'][ $age ] ?? null;
					if ( $p !== $q ) {
						$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'phase', 'age' => $age, 'old' => $p, 'new' => $q ];
					}
				}
				if ( $a[ $k ]['name'] !== $x['name'] ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'name', 'old' => $a[ $k ]['name'] ];
				}
				if ( 'goals' === $set && ( $a[ $k ]['desc'] ?? '' ) !== ( $x['desc'] ?? '' ) ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'desc' ];
				}
				if ( 'goals' === $set && ( ( $a[ $k ]['look'] ?? '' ) !== ( $x['look'] ?? '' ) || ( $a[ $k ]['accent'] ?? [] ) !== ( $x['accent'] ?? [] ) ) ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'look' ];
				}
				// The game principles of a skill (with their role, or Basis), and the texts with a game principle.
				$links = static fn( array $y ): string => ( $y['pr'] ?? '' ) . '|' . ( $y['kern'] ?? '' ) . '|' . ( empty( $y['basis'] ) ? '' : 'b' );
				if ( 'skills' === $set && $links( $a[ $k ] ) !== $links( $x ) ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'links' ];
				}
				$texts = static fn( array $y ): string => (string) wp_json_encode( [ $y['coach'] ?? '', $y['alsdan'] ?? [], $y['vraag'] ?? [], $y['situatie'] ?? [] ] );
				if ( 'principles' === $set && $texts( $a[ $k ] ) !== $texts( $x ) ) {
					$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'texts' ];
				}
			}
			foreach ( array_diff_key( $a, $b ) as $k => $x ) {
				$changes[] = [ 'code' => (string) $k, 'name' => $x['name'], 'what' => 'gone' ];
			}
			$out[ $set ] = [ 'count' => count( $changes ), 'list' => array_slice( $changes, 0, 150 ) ];
		}
		return $out;
	}

	/** Publishes a checked version in one step; the published one before it is kept (and can be put back). */
	public static function publish( int $id ): void {
		global $wpdb;
		$v = self::version( $id );
		if ( ! $v ) {
			throw ApiException::not_found();
		}
		if ( ! empty( $v['report']['errors'] ) ) {
			throw ApiException::invalid( 'has_errors', __( 'Deze versie heeft fouten en kan niet worden gepubliceerd.', 'online-basketball-coach' ) );
		}
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'archived' WHERE status = 'published' AND id <> %d", $id ) ); // phpcs:ignore
		$wpdb->update( $t, [ 'status' => 'published', 'published_at' => current_time( 'mysql', true ) ], [ 'id' => $id ] );
		self::forget();
		Classifier::refresh_all();
		\OBC\Infrastructure\Audit\AuditLogger::log( null, 'leerlijn.published', 'leerlijn', $id, [ 'label' => $v['label'] ] );
	}

	public static function delete_draft( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'id' => $id, 'status' => 'draft' ] );
	}

	/** The standard leerlijn as a download from Leerlijn beheren, put in the plugin with tools/leerlijn_inlezen.py. */
	public const BUNDLED_JSON = 'data/leerlijn/leerlijn.json';
	/** The workbook it started from (v3.0), used while there is no leerlijn.json. */
	public const BUNDLED_XLSX = 'data/leerlijn/OBC_leerlijn_v3.xlsx';

	/**
	 * The leerlijn that ships with the plugin: the download in leerlijn.json, else the workbook.
	 *
	 * @return array{data: array, errors: string[], filename: string, moves: array, gone: array}|null
	 */
	public static function bundled(): ?array {
		if ( false === self::$bundled ) {
			self::$bundled = self::read_bundled();
		}
		return self::$bundled;
	}

	private static function read_bundled(): ?array {
		$json = OBC_DIR . self::BUNDLED_JSON;
		if ( is_readable( $json ) ) {
			$exp = json_decode( (string) file_get_contents( $json ), true ); // phpcs:ignore
			if ( is_array( $exp ) && 'tcm-leerlijn' === ( $exp['format'] ?? '' ) && is_array( $exp['data'] ?? null ) ) {
				$data          = $exp['data'];
				$data['label'] = (string) ( $data['label'] ?? '' ) ?: (string) ( $exp['label'] ?? '' );
				unset( $data['moves'] );
				$res = LeerlijnEditor::check( $data );
				unset( $res['data']['moves'] );
				$moves = [];
				foreach ( [ 'goals', 'skills' ] as $k ) {
					foreach ( (array) ( $exp['moves'][ $k ] ?? [] ) as $from => $to ) {
						$moves[ $k ][ (string) $from ] = (string) $to;
					}
				}
				return [
					'data'     => $res['data'],
					'errors'   => $res['errors'],
					'filename' => basename( self::BUNDLED_JSON ),
					'moves'    => $moves,
					'gone'     => [ 'goals' => array_values( (array) ( $exp['gone']['goals'] ?? [] ) ), 'skills' => array_values( (array) ( $exp['gone']['skills'] ?? [] ) ) ],
				];
			}
		}
		$file = OBC_DIR . self::BUNDLED_XLSX;
		if ( ! is_readable( $file ) || ! class_exists( '\ZipArchive' ) ) {
			return null;
		}
		try {
			$res = Dataset::from_sheets( XlsxReader::read( $file ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		return [ 'data' => \OBC\Domain\Plans\Terms::apply_all( $res['data'] ), 'errors' => $res['errors'], 'filename' => basename( $file ), 'moves' => [], 'gone' => [ 'goals' => [], 'skills' => [] ] ];
	}

	/**
	 * First install (and "Opnieuw beginnen"): the leerlijn that ships with the plugin is published. Merged codes in it
	 * are applied to exercises, trainings and season plans that still use the old code.
	 */
	public static function install_bundled(): void {
		global $wpdb;
		$t = self::table();
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) > 0 ) { // phpcs:ignore
			return;
		}
		try {
			$b = self::bundled();
			if ( ! $b || $b['errors'] ) {
				return;
			}
			if ( basename( self::BUNDLED_XLSX ) === $b['filename'] ) {
				$id = self::stage( OBC_DIR . self::BUNDLED_XLSX, $b['filename'], 0 );
			} else {
				$wpdb->insert(
					$t,
					[
						'label'      => mb_substr( (string) ( $b['data']['label'] ?: __( 'Leerlijn', 'online-basketball-coach' ) ), 0, 120 ),
						'filename'   => $b['filename'],
						'sha256'     => hash( 'sha256', wp_json_encode( $b['data'] ) ),
						'status'     => 'draft',
						'data'       => wp_json_encode( $b['data'] ),
						'report'     => wp_json_encode( [ 'errors' => [], 'warnings' => [], 'counts' => Dataset::counts( $b['data'] ), 'diff' => null, 'moves' => $b['moves'] ] ),
						'created_at' => current_time( 'mysql', true ),
					]
				);
				$id = (int) $wpdb->insert_id;
			}
			$v = self::version( $id );
			if ( $v && empty( $v['report']['errors'] ) ) {
				LeerlijnEditor::apply_moves( (array) ( $b['moves']['goals'] ?? [] ), (array) ( $b['moves']['skills'] ?? [] ), array_column( (array) ( $b['data']['skills'] ?? [] ), 'ages', 'code' ) );
				self::publish( $id );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * An update of the plugin with a newer standard leerlijn (data/leerlijn/leerlijn.json): a site that still has an
	 * older published leerlijn and no concept gets it published, with the images and videos its skills had and the
	 * merged codes carried over to the coaches' exercises, trainings and season plans. Returns whether it changed.
	 */
	public static function adopt_bundled(): bool {
		$cur = self::current();
		$b   = self::bundled();
		if ( ! $cur || ! $b || $b['errors'] || basename( self::BUNDLED_JSON ) !== $b['filename'] || LeerlijnEditor::draft() ) {
			return false;
		}
		$norm = static function ( array $d ): string {
			unset( $d['label'], $d['moves'] );
			foreach ( (array) ( $d['skills'] ?? [] ) as $i => $k ) {
				unset( $d['skills'][ $i ]['media'] );
			}
			return (string) wp_json_encode( $d );
		};
		if ( $norm( LeerlijnEditor::check( $cur['data'] )['data'] ) === $norm( $b['data'] ) ) {
			return false;
		}
		$data = LeerlijnEditor::keep_media( $b['data'], $cur['data'] );
		if ( $b['moves'] ) {
			$data['moves'] = $b['moves'];
		}
		$id  = LeerlijnEditor::insert( $data, $b['filename'] );
		$res = LeerlijnEditor::check( self::version( $id )['data'] ?? [] );
		if ( $res['errors'] ) {
			self::delete_draft( $id );
			return false;
		}
		$moves = $res['data']['moves'] ?? [];
		unset( $res['data']['moves'] );
		global $wpdb;
		$wpdb->update( self::table(), [ 'data' => wp_json_encode( $res['data'] ), 'report' => wp_json_encode( LeerlijnEditor::report( $res ) + [ 'moves' => $moves ] ) ], [ 'id' => $id ] );
		LeerlijnEditor::apply_moves( (array) ( $moves['goals'] ?? [] ), (array) ( $moves['skills'] ?? [] ), array_column( $res['data']['skills'], 'ages', 'code' ) );
		self::publish( $id );
		return true;
	}
}
