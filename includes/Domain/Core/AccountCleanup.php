<?php
namespace OBC\Domain\Core;

use OBC\Domain\Plans\SkillLibrary;
use OBC\Domain\Plans\SkillMedia;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * A WordPress user is deleted (wp-admin → Gebruikers): the coach's own workspace goes with them — teams, plans,
 * skills, exercises, trainings, playbooks, wiki, planbord, files and logo. Exercises the coach had shared move to the
 * central exercise bank, so other coaches keep them (also in their trainings: the exercise keeps its id).
 * Workspaces with other members (the central bank) are kept; only the membership and trainer card go.
 */
final class AccountCleanup {

	/** Tables with a club_id column (everything except "clubs"). */
	private const TABLES = [ 'club_memberships', 'seasons', 'categories', 'teams', 'persons', 'trainer_assignments', 'team_sessions', 'plans', 'plan_chapters', 'plan_skill_types', 'plan_skills', 'plan_acks', 'skill_library', 'season_skills', 'season_marks', 'season_notes', 'exercises', 'trainings', 'plays', 'playbooks', 'audit_events', 'locations', 'wiki_pages', 'diagram_templates', 'videos', 'video_comments', 'season_goals', 'season_evals', 'season_handovers' ];

	public static function init(): void {
		add_action( 'delete_user', [ self::class, 'on_delete' ], 10, 1 );
		add_action( 'wpmu_delete_user', [ self::class, 'on_delete' ], 10, 1 );
		add_action( 'delete_user_form', [ self::class, 'notice' ], 10, 2 );
	}

	/** Explanation on the "Gebruikers verwijderen" screen. */
	public static function notice( $current_user, array $userids = [] ): void {
		echo '<div class="notice notice-warning inline" style="margin:16px 0"><p><strong>' . esc_html__( 'Online Basketball Coach', 'online-basketball-coach' ) . '</strong>: '
			. esc_html__( 'de coachomgeving van deze gebruiker wordt ook verwijderd: teams, opleidingsplannen, vaardigheden, oefeningen, trainingen, playbooks, wiki, planbord en bestanden. Gedeelde oefeningen gaan naar de centrale oefeningenbank, zodat andere coaches ze houden. Dit kan niet ongedaan worden gemaakt.', 'online-basketball-coach' )
			. '</p></div>';
	}

	public static function on_delete( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		\OBC\Domain\Billing\Subscription::stop( $user_id );
		global $wpdb;
		$m       = Db::table( 'club_memberships' );
		$clubs   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT club_id FROM {$m} WHERE wp_user_id = %d", $user_id ) ) ); // phpcs:ignore
		$central = ClubService::central_id( false );
		foreach ( $clubs as $club ) {
			$others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$m} WHERE club_id = %d AND wp_user_id <> %d", $club, $user_id ) ); // phpcs:ignore
			if ( $club === $central || $others > 0 ) {
				self::leave( $club, $user_id );
			} else {
				self::remove_workspace( $club, $user_id );
			}
		}
		// Questions and answers under other coaches' videos go too.
		$wpdb->delete( Db::table( 'video_comments' ), [ 'user_id' => $user_id ] );
		// Exercises this user made in the central bank stay there, without author.
		if ( $central ) {
			$wpdb->update( Db::table( 'exercises' ), [ 'created_by' => null ], [ 'club_id' => $central, 'created_by' => $user_id ] );
		}
	}

	/** Membership, trainer card, team assignments and plan acknowledgements only: the workspace stays for its other members. */
	private static function leave( int $club, int $user_id ): void {
		global $wpdb;
		$p = Db::table( 'persons' );
		foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p} WHERE club_id = %d AND wp_user_id = %d", $club, $user_id ) ) ) as $pid ) { // phpcs:ignore
			$wpdb->delete( Db::table( 'trainer_assignments' ), [ 'club_id' => $club, 'person_id' => $pid ] );
		}
		$wpdb->delete( Db::table( 'trainer_assignments' ), [ 'club_id' => $club, 'wp_user_id' => $user_id ] );
		$wpdb->delete( Db::table( 'plan_acks' ), [ 'club_id' => $club, 'user_id' => $user_id ] );
		$wpdb->delete( Db::table( 'club_memberships' ), [ 'club_id' => $club, 'wp_user_id' => $user_id ] );
		$wpdb->delete( $p, [ 'club_id' => $club, 'wp_user_id' => $user_id ] );
	}

	private static function remove_workspace( int $club, int $user_id ): void {
		global $wpdb;
		$moved = self::move_shared_exercises( $club );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT name, settings FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $club ), ARRAY_A ); // phpcs:ignore
		$set   = json_decode( (string) ( $row['settings'] ?? '' ), true ) ?: [];
		if ( ! empty( $set['logo_id'] ) ) {
			wp_delete_attachment( (int) $set['logo_id'], true );
		}
		foreach ( self::TABLES as $t ) {
			$wpdb->delete( Db::table( $t ), [ 'club_id' => $club ] );
		}
		$wpdb->delete( Db::table( 'clubs' ), [ 'id' => $club ] );
		self::rmdir( AttachmentStore::base() . '/' . $club );
		$central = ClubService::central_id( false );
		if ( $central ) {
			AuditLogger::log( $central, 'workspace.deleted', 'club', $club, [ 'name' => $row['name'] ?? '', 'user' => $user_id, 'exercises_moved' => $moved ] );
		}
	}

	/**
	 * Shared exercises move to the central bank: same row (id), images copied to the bank's folder, skills and age
	 * categories matched by name in the bank (the Masterplan skills are there too); what has no match is dropped.
	 */
	private static function move_shared_exercises( int $club ): int {
		global $wpdb;
		$t    = Db::table( 'exercises' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d AND shared = 1", $club ), ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			return 0;
		}
		$central = ClubService::central_id( true );
		$skills  = self::map( 'skill_library', 'title', $club, $central );
		$used    = [];
		foreach ( $rows as $r ) {
			$used = array_merge( $used, SkillLibrary::ids( $r['skill_ids'] ) );
		}
		foreach ( array_unique( $used ) as $sid ) {
			if ( ! isset( $skills[ $sid ] ) ) {
				$new = self::copy_skill( $sid, $club, $central );
				if ( $new ) {
					$skills[ $sid ] = $new;
				}
			}
		}
		$cats    = self::map( 'categories', 'code', $club, $central );
		foreach ( $rows as $r ) {
			$media = [];
			foreach ( SkillMedia::decode( $r['media'] ) as $m ) {
				if ( 'image' === $m['k'] ) {
					$src = AttachmentStore::path( $club, [ 'path' => $m['path'] ] );
					$dst = AttachmentStore::path( $central, [ 'path' => $m['path'] ] );
					if ( ! $src || ! $dst || ! is_readable( $src ) || ! @copy( $src, $dst ) ) { // phpcs:ignore
						continue;
					}
				}
				$media[] = $m;
			}
			$sids = array_values( array_unique( array_filter( array_map( static fn( $id ) => $skills[ $id ] ?? 0, SkillLibrary::ids( $r['skill_ids'] ) ) ) ) );
			$cids = array_values( array_unique( array_filter( array_map( static fn( $id ) => $cats[ $id ] ?? 0, SkillLibrary::ids( $r['category_ids'] ) ) ) ) );
			$wpdb->update(
				$t,
				[
					'club_id'      => $central,
					'media'        => SkillMedia::encode( $media ),
					'skill_ids'    => $sids ? implode( ',', $sids ) : null,
					'category_ids' => $cids ? implode( ',', $cids ) : null,
					'created_by'   => null,
					'updated_by'   => null,
					'updated_at'   => Db::now(),
				],
				[ 'id' => (int) $r['id'] ]
			);
			AuditLogger::log( $central, 'exercise.moved_to_central', 'exercise', (int) $r['id'], [ 'title' => $r['title'], 'from_club' => $club ] );
		}
		return count( $rows );
	}

	/** A skill of the coach that the bank does not have yet: copied (with its pictures), so the exercise keeps it. */
	private static function copy_skill( int $sid, int $club, int $central ): int {
		global $wpdb;
		$t = Db::table( 'skill_library' );
		$s = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND club_id = %d", $sid, $club ), ARRAY_A ); // phpcs:ignore
		if ( ! $s ) {
			return 0;
		}
		$type = null;
		if ( $s['type_id'] ) {
			$tt   = Db::table( 'plan_skill_types' );
			$name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$tt} WHERE id = %d", (int) $s['type_id'] ) ); // phpcs:ignore
			$type = $name ? ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$tt} WHERE club_id = %d AND name = %s", $central, $name ) ) ?: null ) : null; // phpcs:ignore
		}
		$media = [];
		foreach ( SkillMedia::decode( $s['media'] ) as $m ) {
			if ( 'image' === $m['k'] ) {
				$src = AttachmentStore::path( $club, [ 'path' => $m['path'] ] );
				$dst = AttachmentStore::path( $central, [ 'path' => $m['path'] ] );
				if ( ! $src || ! $dst || ! is_readable( $src ) || ! @copy( $src, $dst ) ) { // phpcs:ignore
					continue;
				}
			}
			$media[] = $m;
		}
		$now = Db::now();
		$wpdb->insert( $t, [ 'club_id' => $central, 'type_id' => $type, 'title' => $s['title'], 'tags' => $s['tags'], 'description' => $s['description'], 'points' => $s['points'], 'media' => SkillMedia::encode( $media ), 'shared' => 1, 'created_at' => $now, 'updated_at' => $now ] );
		return (int) $wpdb->insert_id;
	}

	/** Old id => central id, matched on a column (case-insensitive). */
	private static function map( string $table, string $col, int $from, int $to ): array {
		global $wpdb;
		$t   = Db::table( $table );
		$dst = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, {$col} AS k FROM {$t} WHERE club_id = %d", $to ), ARRAY_A ) as $r ) { // phpcs:ignore
			$dst[ mb_strtolower( trim( (string) $r['k'] ) ) ] = (int) $r['id'];
		}
		$out = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, {$col} AS k FROM {$t} WHERE club_id = %d", $from ), ARRAY_A ) as $r ) { // phpcs:ignore
			$k = mb_strtolower( trim( (string) $r['k'] ) );
			if ( isset( $dst[ $k ] ) ) {
				$out[ (int) $r['id'] ] = $dst[ $k ];
			}
		}
		return $out;
	}

	private static function rmdir( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$p = $dir . '/' . $f;
			is_dir( $p ) && ! is_link( $p ) ? self::rmdir( $p ) : @unlink( $p ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}
}
