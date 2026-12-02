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

	/** First install: the leerlijn that ships with the plugin (v3.0) is imported and published. */
	public static function install_bundled(): void {
		global $wpdb;
		$t = self::table();
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ) > 0 ) { // phpcs:ignore
			return;
		}
		$file = OBC_DIR . 'data/leerlijn/OBC_leerlijn_v3.xlsx';
		if ( ! is_readable( $file ) || ! class_exists( '\ZipArchive' ) ) {
			return;
		}
		try {
			$id = self::stage( $file, 'OBC_leerlijn_v3.xlsx', 0 );
			$v  = self::version( $id );
			if ( $v && empty( $v['report']['errors'] ) ) {
				self::publish( $id );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
