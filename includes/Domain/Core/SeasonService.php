<?php
namespace OBC\Domain\Core;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

final class SeasonService {

	/** Season name and dates for a date: a basketball season runs from 1 August to 31 July. */
	public static function default_for( ?string $date = null ): array {
		$t = $date ? strtotime( $date ) : current_time( 'timestamp' );
		$y = (int) gmdate( 'Y', $t ) - ( (int) gmdate( 'n', $t ) < 8 ? 1 : 0 );
		return [ 'name' => $y . '-' . ( $y + 1 ), 'start_at' => $y . '-08-01', 'end_at' => ( $y + 1 ) . '-07-31' ];
	}

	public const STATES = [ 'draft', 'active', 'closed' ];

	public function __construct( private Context $ctx ) {}

	public function list(): array {
		$rows = $this->ctx->repo( 'seasons' )->all( [], [ 'orderby' => 'start_at', 'order' => 'DESC' ] );
		return [ 'items' => array_map( [ self::class, 'present' ], $rows ), 'total' => count( $rows ) ];
	}

	public function create( array $in ): array {
		$this->ctx->need( 'season.manage' );
		$name  = Input::required( Input::str( $in, 'name', 64 ), 'name' );
		$start = Input::date( $in, 'start_at' );
		$end   = Input::date( $in, 'end_at' );
		if ( ! $start || ! $end || $start >= $end ) {
			throw ApiException::invalid( 'invalid_period', __( 'De einddatum moet na de startdatum liggen.', 'online-basketball-coach' ) );
		}
		$split = self::split( Input::date( $in, 'split_at' ), $start, $end );
		// Without an active season the new one becomes active, so the club can start right away; otherwise it is a draft (next season).
		$status = Input::enum( $in, 'status', [ 'draft', 'active' ] ) ?? ( $this->ctx->repo( 'seasons' )->first( [ 'status' => 'active' ] ) ? 'draft' : 'active' );
		$id    = $this->ctx->repo( 'seasons' )->insert( [ 'name' => $name, 'start_at' => $start, 'end_at' => $end, 'split_at' => $split, 'status' => $status ] );
		AuditLogger::log( $this->ctx->club, 'season.created', 'season', $id );
		return [ 'item' => self::present( $this->ctx->repo( 'seasons' )->get( $id ) ) ];
	}

	public function update( int $id, array $in ): array {
		$this->ctx->need( 'season.manage' );
		$repo   = $this->ctx->repo( 'seasons' );
		$season = $repo->get( $id );
		$data   = [];
		if ( isset( $in['name'] ) ) {
			$data['name'] = Input::required( Input::str( $in, 'name', 64 ), 'name' );
		}
		foreach ( [ 'start_at', 'end_at' ] as $f ) {
			if ( isset( $in[ $f ] ) ) {
				$data[ $f ] = Input::date( $in, $f );
			}
		}
		if ( array_key_exists( 'split_at', $in ) ) {
			$data['split_at'] = self::split( Input::date( $in, 'split_at' ), $data['start_at'] ?? $season['start_at'], $data['end_at'] ?? $season['end_at'] );
		}
		if ( array_key_exists( 'hall_from', $in ) || array_key_exists( 'hall_to', $in ) ) {
			$hf = Input::date( $in, 'hall_from' );
			$ht = Input::date( $in, 'hall_to' );
			if ( ( $hf xor $ht ) || ( $hf && $ht && $hf >= $ht ) ) {
				throw ApiException::invalid( 'invalid_hall_period', __( 'Vul voor de zaalperiode een begin- en een latere einddatum in, of laat beide leeg.', 'online-basketball-coach' ), [ 'field' => 'hall_from' ] );
			}
			$data['hall_from'] = $hf ?: null;
			$data['hall_to']   = $ht ?: null;
		}
		$status = Input::enum( $in, 'status', self::STATES );
		if ( $status && $status !== $season['status'] ) {
			$data['status'] = $status;
		}
		if ( 'closed' === $season['status'] && array_diff( array_keys( $data ), [ 'status' ] ) ) {
			throw self::closed_error();
		}
		$start = $data['start_at'] ?? $season['start_at'];
		$end   = $data['end_at'] ?? $season['end_at'];
		if ( ! $start || ! $end || $start >= $end ) {
			throw ApiException::invalid( 'invalid_period', __( 'De einddatum moet na de startdatum liggen.', 'online-basketball-coach' ) );
		}
		$repo->update( $id, $data );
		AuditLogger::log( $this->ctx->club, 'season.updated', 'season', $id, [ 'from' => $season['status'], 'to' => $data['status'] ?? $season['status'] ] );
		return [ 'item' => self::present( $repo->get( $id ) ) ];
	}

	/** Closed seasons are read-only (F-004). */
	public static function assert_writable( Context $ctx, int $season_id ): array {
		$season = $ctx->repo( 'seasons' )->get( $season_id );
		if ( 'closed' === $season['status'] ) {
			throw self::closed_error();
		}
		return $season;
	}

	/** Most recent active season, or the latest season if none is active. */
	public static function current( Context $ctx ): ?array {
		$repo = $ctx->repo( 'seasons' );
		return $repo->first( [ 'status' => 'active' ], [ 'orderby' => 'start_at', 'order' => 'DESC' ] )
			?? $repo->first( [], [ 'orderby' => 'start_at', 'order' => 'DESC' ] );
	}

	public static function present( array $s ): array {
		return [
			'id'            => (int) $s['id'],
			'name'          => $s['name'],
			'start_at'      => $s['start_at'],
			'end_at'        => $s['end_at'],
			'split_at'      => $s['split_at'] ?? null,
			'hall_from'     => $s['hall_from'] ?? null,
			'hall_to'       => $s['hall_to'] ?? null,
			'schedules'     => self::schedules( $s ),
			'status'        => $s['status'],
		];
	}

	/** Training schedules of a season: one, or field + hall when a hall period is set. */
	public static function schedules( array $s ): array {
		if ( ! empty( $s['hall_from'] ) && ! empty( $s['hall_to'] ) ) {
			return [ [ 'key' => 'main', 'name' => __( 'Veld', 'online-basketball-coach' ), 'from' => null, 'to' => null ], [ 'key' => 'hall', 'name' => __( 'Zaal', 'online-basketball-coach' ), 'from' => $s['hall_from'], 'to' => $s['hall_to'] ] ];
		}
		return [ [ 'key' => 'main', 'name' => __( 'Trainingsrooster', 'online-basketball-coach' ), 'from' => null, 'to' => null ] ];
	}

	/** Start of the second half (E.7); must fall inside the season. */
	private static function split( ?string $split, string $start, string $end ): ?string {
		if ( $split && ( $split <= $start || $split >= $end ) ) {
			throw ApiException::invalid( 'invalid_split', __( 'De start van de tweede seizoenshelft moet binnen het seizoen liggen.', 'online-basketball-coach' ) );
		}
		return $split;
	}

	private static function closed_error(): ApiException {
		return ApiException::conflict( 'season_closed', __( 'Dit seizoen is gesloten en alleen-lezen.', 'online-basketball-coach' ) );
	}
}
