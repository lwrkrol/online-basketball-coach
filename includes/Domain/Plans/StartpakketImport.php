<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * The exercises of the startpakket of TC Portaal (data/exercises/startpakket.json.gz, from
 * startpakket/importbestanden/alle-oefeningen-leerlijn4.json in that repository): written for leerlijn 4, with their
 * learning pathway codes and phases, diagrams and exercise card. Only the site administrator, only into the central
 * bank (Dutch site), in parts. An exercise whose name the bank already has is skipped, so it can run again.
 */
final class StartpakketImport {

	private const FILE  = 'data/exercises/startpakket.json.gz';
	private const BATCH = 30;

	public function __construct( private Context $ctx ) {}

	public static function available(): bool {
		return ContentI18n::nbb() && is_readable( OBC_DIR . self::FILE );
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
			$d = json_decode( (string) gzdecode( (string) file_get_contents( OBC_DIR . self::FILE ) ), true ) ?: []; // phpcs:ignore
			$d['exercises'] = array_values( array_filter( (array) ( $d['exercises'] ?? [] ), 'is_array' ) );
		}
		return $d;
	}

	/** Names of the exercises in the central bank now, normalised as Exchange does. */
	private function have(): array {
		$out = [];
		foreach ( ExerciseService::rows_visible( $this->ctx ) as $r ) {
			if ( (int) $r['club_id'] !== (int) $this->ctx->club ) {
				continue;
			}
			$out[ mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) $r['title'] ) ) ) ] = true;
		}
		return $out;
	}

	/** GET exercises/startpakket: how many exercises the file has and how many the bank already has. */
	public function status(): array {
		$this->need();
		$have = $this->have();
		$in   = 0;
		foreach ( self::data()['exercises'] as $e ) {
			if ( isset( $have[ mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) ( $e['title'] ?? '' ) ) ) ) ] ) ) {
				++$in;
			}
		}
		return [ 'total' => count( self::data()['exercises'] ), 'present' => $in, 'batch' => self::BATCH ];
	}

	/**
	 * DELETE exercises/startpakket: take the startpakket exercises out of the central bank again (by name), so a new
	 * version of the file can be imported. For testing only; this goes out again later. In parts: returns how many
	 * are left.
	 */
	public function reset(): array {
		$this->need();
		$want = [];
		foreach ( self::data()['exercises'] as $e ) {
			$want[ mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) ( $e['title'] ?? '' ) ) ) ) ] = true;
		}
		$rows = array_values( array_filter( $this->ctx->repo( 'exercises' )->all(), static fn( $r ) => isset( $want[ mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) $r['title'] ) ) ) ] ) ) );
		$done = 0;
		foreach ( array_slice( $rows, 0, 100 ) as $r ) {
			foreach ( SkillMedia::decode( $r['media'] ) as $m ) {
				if ( 'image' === $m['k'] ) {
					AttachmentStore::remove( $this->ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
				}
			}
			TrainingService::forget_exercise( $this->ctx, $r );
			$this->ctx->repo( 'exercises' )->delete( (int) $r['id'] );
			++$done;
		}
		if ( $done ) {
			AuditLogger::log( $this->ctx->club, 'exercise.startpakket_reset', 'club', (int) $this->ctx->club, [ 'deleted' => $done ] );
		}
		return [ 'deleted' => $done, 'left' => count( $rows ) - $done ];
	}

	/** POST exercises/startpakket {offset}: the next part of the file into the bank. */
	public function import( array $in ): array {
		$this->need();
		$d      = self::data();
		$offset = max( 0, (int) ( $in['offset'] ?? 0 ) );
		$part   = array_slice( $d['exercises'], $offset, self::BATCH );
		$res    = $part ? ( new Exchange( $this->ctx ) )->import( [ 'document' => [ 'format' => $d['format'], 'version' => $d['version'] ?? 1, 'exercises' => $part ], 'own_only' => true ] ) : [];
		return [
			'offset'  => $offset + count( $part ),
			'total'   => count( $d['exercises'] ),
			'added'   => (int) ( $res['exercises_added'] ?? 0 ),
			'existed' => (int) ( $res['exercises_exist'] ?? 0 ),
			'errors'  => array_values( (array) ( $res['errors'] ?? [] ) ),
		];
	}
}
