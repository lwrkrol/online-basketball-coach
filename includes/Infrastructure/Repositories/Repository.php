<?php
namespace OBC\Infrastructure\Repositories;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Tenant-scoped table gateway. Every query is bound to exactly one club_id; callers cannot opt out.
 * Filter and sort columns are whitelisted per table.
 */
final class Repository {

	private const CONFIG = [
		'seasons'              => [
			'writable' => [ 'name', 'start_at', 'end_at', 'split_at', 'status', 'rulebook', 'plan_settings', 'hall_from', 'hall_to' ],
			'filters'  => [ 'status' ],
			'sort'     => [ 'start_at', 'name', 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'categories'           => [
			'writable' => [ 'name', 'code', 'age_min', 'age_max', 'gender', 'custom', 'sort' ],
			'filters'  => [ 'code' ],
			'sort'     => [ 'sort', 'name', 'id' ],
		],
		'team_sessions'        => [
			'writable' => [ 'team_id', 'weekday', 'start_time', 'end_time', 'location_id', 'surface', 'parts', 'schedule' ],
			'filters'  => [ 'team_id', 'weekday', 'location_id' ],
			'sort'     => [ 'weekday', 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'locations'            => [
			'writable' => [ 'name', 'address', 'types', 'notes', 'fields', 'status', 'kind', 'surfaces' ],
			'filters'  => [ 'status' ],
			'sort'     => [ 'name', 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'teams'                => [
			'writable' => [ 'season_id', 'category_id', 'kind', 'gender', 'name', 'level', 'capacity', 'first_match_at', 'member_stop_at', 'member_stop_note', 'status', 'location', 'location_id', 'nbb_team' ],
			'filters'  => [ 'season_id', 'category_id', 'kind', 'status', 'location_id', 'nbb_team' ],
			'sort'     => [ 'name', 'id' ],
			'search'   => [ 'name' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'persons'              => [
			'writable' => [ 'kind', 'is_player', 'club_membership', 'federation_membership_type', 'is_trainer', 'first_name', 'last_name', 'date_of_birth', 'gender', 'external_ref', 'email', 'phone', 'qualifications', 'availability', 'wp_user_id', 'status', 'inactive_at', 'anonymized_at' ],
			'filters'  => [ 'kind', 'is_player', 'is_trainer', 'status', 'external_ref', 'wp_user_id' ],
			'sort'     => [ 'last_name', 'first_name', 'date_of_birth', 'id' ],
			'search'   => [ 'first_name', 'last_name', 'external_ref' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'trainer_assignments'  => [
			'writable' => [ 'season_id', 'team_id', 'person_id', 'wp_user_id', 'role' ],
			'filters'  => [ 'season_id', 'team_id', 'person_id', 'role' ],
			'ts'       => [ 'created_at' ],
		],
		'club_memberships'     => [
			'writable' => [ 'wp_user_id', 'role_key', 'status', 'expires_at' ],
			'filters'  => [ 'wp_user_id', 'role_key', 'status' ],
			'ts'       => [ 'created_at' ],
		],
		'plans'                => [
			'writable' => [ 'season_id', 'title', 'status', 'based_on_id', 'template_key', 'decision_id', 'adopted_at', 'adopted_by', 'source_file', 'created_by' ],
			'filters'  => [ 'season_id', 'status' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'season_goals'         => [
			'writable' => [ 'season_id', 'category_id', 'goal_code', 'block', 'sort', 'role' ],
			'filters'  => [ 'season_id', 'category_id', 'block', 'goal_code' ],
			'sort'     => [ 'sort', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'season_evals'         => [
			'writable' => [ 'season_id', 'team_id', 'block', 'goal_code', 'seen_ex', 'seen_form', 'seen_match', 'more_time', 'note', 'updated_by' ],
			'filters'  => [ 'season_id', 'team_id', 'block', 'goal_code' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'matches'              => [
			'writable' => [ 'season_id', 'team_id', 'nbb_team', 'nbb_match', 'comp', 'comp_name', 'kind', 'starts_at', 'is_home', 'home_name', 'away_name', 'opponent', 'opponent_logo', 'location', 'city', 'field', 'score_home', 'score_away', 'played' ],
			'filters'  => [ 'season_id', 'team_id', 'nbb_team', 'comp', 'played' ],
			'sort'     => [ 'starts_at', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'match_reviews'        => [
			'writable' => [ 'season_id', 'team_id', 'nbb_match', 'block', 'good', 'learned', 'practise', 'goals_json', 'updated_by', 'plan_opponent', 'plan_lineup', 'plan_offense', 'plan_special', 'plan_defense', 'report', 'video_url', 'videos_json', 'files_json' ],
			'filters'  => [ 'season_id', 'team_id', 'nbb_match' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'standings'            => [
			'writable' => [ 'season_id', 'comp', 'comp_name', 'kind', 'half', 'rows_json', 'changed_at', 'done' ],
			'filters'  => [ 'season_id', 'comp' ],
			'sort'     => [ 'comp', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'season_handovers'     => [
			'writable' => [ 'season_id', 'team_id', 'mentaal', 'toegewijd', 'note', 'updated_by' ],
			'filters'  => [ 'season_id', 'team_id' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'season_skills'        => [
			'writable' => [ 'season_id', 'category_id', 'block_no', 'skill_id', 'sort' ],
			'filters'  => [ 'season_id', 'category_id', 'block_no', 'skill_id' ],
			'sort'     => [ 'sort', 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'season_notes'         => [
			'writable' => [ 'team_id', 'week', 'note', 'updated_by' ],
			'filters'  => [ 'team_id', 'week' ],
			'sort'     => [ 'week', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'season_marks'         => [
			'writable' => [ 'team_id', 'season_skill_id', 'done_at', 'done_by' ],
			'filters'  => [ 'team_id', 'season_skill_id' ],
			'sort'     => [ 'id' ],
			'ts'       => [],
		],
		'plan_chapters'        => [
			'writable' => [ 'plan_id', 'kind', 'title', 'body', 'sort' ],
			'filters'  => [ 'plan_id', 'kind' ],
			'sort'     => [ 'sort', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'plan_skill_types'     => [
			'writable' => [ 'name', 'color', 'sort' ],
			'sort'     => [ 'sort', 'name', 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'plan_skills'          => [
			'writable' => [ 'plan_id', 'skill_id', 'category_id', 'type_id', 'repeats_of', 'title', 'tags', 'description', 'points', 'media', 'related', 'accent', 'image_path', 'image_mime', 'video_url', 'sort' ],
			'filters'  => [ 'plan_id', 'skill_id', 'category_id', 'type_id', 'repeats_of' ],
			'sort'     => [ 'sort', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'skill_library'        => [
			'writable' => [ 'type_id', 'title', 'tags', 'description', 'points', 'media', 'related', 'parent_id', 'image_path', 'image_mime', 'video_url', 'created_by', 'shared', 'origin_plan_id', 'origin_hash', 'source', 'central_id', 'central_hash' ],
			'filters'  => [ 'type_id', 'parent_id', 'origin_plan_id', 'central_id' ],
			'sort'     => [ 'title', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'exercises'            => [
			'writable' => [ 'title', 'tags', 'phase', 'goal', 'situation', 'setup', 'easier', 'harder', 'description', 'variation', 'question', 'coaching', 'effect', 'skill_ids', 'category_ids', 'media', 'diagrams', 'shared', 'min_players', 'intensity', 'card', 'created_by', 'updated_by', 'origin_plan_id', 'origin_hash', 'lrn_skills', 'lrn_ages', 'lrn_mode' ],
			'filters'  => [ 'phase', 'origin_plan_id' ],
			'sort'     => [ 'title', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'plays'                => [
			'writable' => [ 'team_id', 'category', 'title', 'call_name', 'against', 'status', 'steps', 'skill_ids', 'exercise_ids', 'sort', 'created_by', 'updated_by' ],
			'filters'  => [ 'team_id', 'category', 'status' ],
			'sort'     => [ 'sort', 'title', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'playbooks'            => [
			'writable' => [ 'team_id', 'token' ],
			'filters'  => [ 'team_id', 'token' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'trainings'            => [
			'writable' => [ 'season_id', 'team_id', 'date', 'start_time', 'end_time', 'title', 'status', 'is_template', 'blocks', 'marked_ids', 'lrn_goals', 'location_id', 'notes', 'created_by', 'updated_by' ],
			'filters'  => [ 'season_id', 'team_id', 'status', 'is_template', 'created_by' ],
			'sort'     => [ 'date', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'diagram_templates'    => [
			'writable' => [ 'title', 'diagram', 'created_by' ],
			'filters'  => [],
			'sort'     => [ 'title', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'videos'               => [
			'writable' => [ 'topic', 'title', 'url', 'notes', 'chapters', 'skill_id', 'skill_title', 'skill_ids', 'skill_titles', 'category_codes', 'visibility', 'pinned', 'transcript', 'summary', 'created_by' ],
			'filters'  => [ 'topic', 'created_by' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'video_comments'       => [
			'writable' => [ 'video_id', 'user_id', 'body' ],
			'filters'  => [ 'video_id' ],
			'sort'     => [ 'id' ],
			'ts'       => [ 'created_at' ],
		],
		'wiki_pages'           => [
			'writable' => [ 'parent_id', 'title', 'tags', 'body', 'images', 'sort', 'created_by', 'updated_by' ],
			'filters'  => [ 'parent_id' ],
			'sort'     => [ 'sort', 'title', 'id' ],
			'ts'       => [ 'created_at', 'updated_at' ],
		],
		'plan_acks'            => [
			'writable' => [ 'plan_id', 'user_id', 'acked_at' ],
			'filters'  => [ 'plan_id', 'user_id' ],
			'ts'       => [ 'created_at' ],
		],
	];

	private function __construct(
		private string $name,
		private int $club_id,
		private array $cfg
	) {}

	public static function for( string $name, int $club_id ): self {
		if ( ! isset( self::CONFIG[ $name ] ) ) {
			throw new \InvalidArgumentException( "Unknown table {$name}" );
		}
		if ( $club_id <= 0 ) {
			throw ApiException::forbidden();
		}
		return new self( $name, $club_id, self::CONFIG[ $name ] );
	}

	/** Build a safe "col IN (...)" fragment for raw conditions. */
	public static function in_sql( string $column, array $ids ): array {
		$ids = array_values( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return [ '1 = 0', [] ];
		}
		return [ "{$column} IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ];
	}

	public function table(): string {
		return Db::table( $this->name );
	}

	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d AND club_id = %d", $id, $this->club_id ), ARRAY_A );
		return $row ?: null;
	}

	/** Like find(), but 404s and records cross-tenant probing (T-01). */
	public function get( int $id ): array {
		$row = $this->find( $id );
		if ( ! $row ) {
			$this->detect_breakout( $id );
			throw ApiException::not_found();
		}
		return $row;
	}

	public function first( array $filters, array $opts = [] ): ?array {
		return $this->all( $filters, $opts + [ 'limit' => 1 ] )[0] ?? null;
	}

	public function all( array $filters = [], array $opts = [] ): array {
		global $wpdb;
		[ $where, $args ] = $this->build( $filters, $opts );
		$limit            = isset( $opts['limit'] ) ? ' LIMIT ' . (int) $opts['limit'] : '';
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE {$where} ORDER BY {$this->order( $opts )}{$limit}", $args ), ARRAY_A ) ?: [];
	}

	/** Server-side pagination (F-005). */
	public function where( array $filters = [], array $opts = [] ): array {
		global $wpdb;
		[ $where, $args ] = $this->build( $filters, $opts );
		$per   = min( 1000, max( 1, (int) ( $opts['per_page'] ?? 25 ) ) );
		$page  = max( 1, (int) ( $opts['page'] ?? 1 ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE {$where}", $args ) );
		$items = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE {$where} ORDER BY {$this->order( $opts )} LIMIT %d OFFSET %d", array_merge( $args, [ $per, ( $page - 1 ) * $per ] ) ),
			ARRAY_A
		) ?: [];
		return [ 'items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per ];
	}

	public function count( array $filters = [], array $opts = [] ): int {
		global $wpdb;
		[ $where, $args ] = $this->build( $filters, $opts );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE {$where}", $args ) );
	}

	public function insert( array $data ): int {
		global $wpdb;
		$row            = $this->only( $data );
		$row['club_id'] = $this->club_id;
		foreach ( $this->cfg['ts'] ?? [] as $col ) {
			$row[ $col ] = Db::now();
		}
		if ( false === $wpdb->insert( $this->table(), $row ) ) {
			throw new \RuntimeException( 'Insert failed: ' . $wpdb->last_error );
		}
		return (int) $wpdb->insert_id;
	}

	public function update( int $id, array $data ): void {
		global $wpdb;
		$row = $this->only( $data );
		if ( ! $row ) {
			return;
		}
		if ( in_array( 'updated_at', $this->cfg['ts'] ?? [], true ) ) {
			$row['updated_at'] = Db::now();
		}
		if ( false === $wpdb->update( $this->table(), $row, [ 'id' => $id, 'club_id' => $this->club_id ] ) ) {
			throw new \RuntimeException( 'Update failed: ' . $wpdb->last_error );
		}
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), [ 'id' => $id, 'club_id' => $this->club_id ] );
	}

	public function delete_where( array $filters ): int {
		global $wpdb;
		if ( ! array_filter( $filters, static fn( $v ) => null !== $v && '' !== $v ) ) {
			throw new \InvalidArgumentException( 'delete_where requires at least one filter' );
		}
		[ $where, $args ] = $this->build( $filters, [] );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE {$where}", $args ) );
	}

	private function only( array $data ): array {
		return array_intersect_key( $data, array_flip( $this->cfg['writable'] ) );
	}

	private function order( array $opts ): string {
		$sort = $this->cfg['sort'] ?? [ 'id' ];
		$col  = in_array( $opts['orderby'] ?? '', $sort, true ) ? $opts['orderby'] : $sort[0];
		$dir  = 'DESC' === strtoupper( (string) ( $opts['order'] ?? 'ASC' ) ) ? 'DESC' : 'ASC';
		return "`{$col}` {$dir}, `id` {$dir}";
	}

	private function build( array $filters, array $opts ): array {
		global $wpdb;
		$sql  = [ 'club_id = %d' ];
		$args = [ $this->club_id ];
		foreach ( $filters as $col => $val ) {
			if ( null === $val || '' === $val ) {
				continue;
			}
			if ( ! in_array( $col, $this->cfg['filters'], true ) ) {
				throw new \InvalidArgumentException( "Filter {$col} not allowed on {$this->name}" );
			}
			if ( is_array( $val ) ) {
				if ( ! $val ) {
					$sql[] = '1 = 0';
					continue;
				}
				$sql[] = "`{$col}` IN (" . implode( ',', array_fill( 0, count( $val ), '%s' ) ) . ')';
				array_push( $args, ...array_values( $val ) );
			} else {
				$sql[]  = "`{$col}` = %s";
				$args[] = $val;
			}
		}
		$search = trim( (string) ( $opts['search'] ?? '' ) );
		if ( '' !== $search && ! empty( $this->cfg['search'] ) ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$parts = [];
			foreach ( $this->cfg['search'] as $col ) {
				$parts[] = "`{$col}` LIKE %s";
				$args[]  = $like;
			}
			$sql[] = '(' . implode( ' OR ', $parts ) . ')';
		}
		if ( ! empty( $opts['raw'] ) ) {
			$sql[] = $opts['raw'][0];
			array_push( $args, ...$opts['raw'][1] );
		}
		return [ implode( ' AND ', $sql ), $args ];
	}

	private function detect_breakout( int $id ): void {
		global $wpdb;
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT club_id FROM {$this->table()} WHERE id = %d", $id ) );
		if ( null !== $owner && (int) $owner !== $this->club_id ) {
			AuditLogger::log( $this->club_id, 'security.cross_tenant_attempt', $this->name, $id );
		}
	}
}
