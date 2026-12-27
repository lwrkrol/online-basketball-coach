<?php
namespace OBC\Infrastructure\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * Versioned, idempotent schema migrations (dbDelta). The schema is the end state of the TC Manager migrations for the
 * tables the coach modules use: workspaces, members, seasons, age categories, teams, trainers, training plan, skill library,
 * exercises, trainings and playbooks. Add a new numbered method for each schema change; never edit one that has shipped.
 */
final class Migrator {

	public const VERSION = 37;

	public static function maybe_migrate(): void {
		if ( (int) get_option( 'obc_db_version', 0 ) >= self::VERSION ) {
			return;
		}
		self::migrate();
	}

	public static function migrate(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$current = (int) get_option( 'obc_db_version', 0 );
		foreach ( self::migrations() as $version => $callback ) {
			if ( $version > $current ) {
				$callback();
				update_option( 'obc_db_version', $version, false );
			}
		}
	}

	private static function migrations(): array {
		return [
			1 => [ self::class, 'v1_initial_schema' ],
			2 => [ self::class, 'v2_template_origin' ],
			3 => [ self::class, 'v3_wiki' ],
			4 => [ self::class, 'v4_exercise_tags' ],
			5 => [ self::class, 'v5_exercise_origin' ],
			6 => [ self::class, 'v6_central_bank' ],
			7 => [ self::class, 'v7_masterplan_choice' ],
			8 => [ self::class, 'v8_no_double_skills' ],
			9 => [ self::class, 'v9_basis_planning' ],
			10 => [ self::class, 'v10_drop_tile_images' ],
			11 => [ self::class, 'v11_training_notes' ],
			12 => [ self::class, 'v12_planbord_masterplan' ],
			13 => [ self::class, 'v13_diagram_templates' ],
			14 => [ self::class, 'v14_exercise_coaching' ],
			15 => [ self::class, 'v15_leerlijn' ],
			16 => [ self::class, 'v16_trained_goals' ],
			17 => [ self::class, 'v17_leerlijn_masterplan' ],
			18 => [ self::class, 'v18_masterplan_taal' ],
			19 => [ self::class, 'v18_masterplan_taal' ],
			20 => [ self::class, 'v18_masterplan_taal' ],
			21 => [ self::class, 'v21_skill_parents' ],
			22 => [ self::class, 'v22_strip_pdf_footers' ],
			23 => [ self::class, 'v23_terms' ],
			24 => [ self::class, 'v24_videos' ],
			25 => [ self::class, 'v25_drive_terms' ],
			26 => [ self::class, 'v26_video_skills' ],
			27 => [ self::class, 'v27_more_terms' ],
			28 => [ self::class, 'v28_small_sided_games' ],
			29 => [ self::class, 'v29_exercise_card' ],
			30 => [ self::class, 'v30_video_transcript' ],
			31 => [ self::class, 'v31_leerlijn_een_lijst' ],
			32 => [ self::class, 'v32_season_roles_evals_handover' ],
			33 => [ self::class, 'v33_tags_one_spelling' ],
			34 => [ self::class, 'v34_exercise_fields' ],
			35 => [ self::class, 'v35_terms_ballhandler' ],
			36 => [ self::class, 'v36_leerlijn_4_3' ],
			37 => [ self::class, 'v37_matches' ],
		];
	}

	/**
	 * v21: skills of onlinebasketballcoach.nl hang under a Masterplan technique or game principle (parent_id). Existing
	 * libraries get the links of the template where both skills are there and nothing was set yet.
	 */
	public static function v21_skill_parents(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_skill_library';
		if ( ! in_array( 'parent_id', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ), true ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN parent_id bigint(20) unsigned DEFAULT NULL AFTER related, ADD KEY club_parent (club_id,parent_id)" ); // phpcs:ignore
		}
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT club_id FROM {$t}" ) as $club ) { // phpcs:ignore
			\OBC\Domain\Plans\SkillLibrary::link_parents( \OBC\Infrastructure\Context::system( (int) $club ) );
		}
	}

	/**
	 * v22: exercises imported from pdf sheets carried the sheet's footer ("onlinebasketballcoach.nl © 2020 INCITE 2 / 2")
	 * in their texts and diagram captions, and captions could end in a page number ("… vullen op 1 / 2"). Only that footer
	 * and such a trailing page number go; the rest stays as it is.
	 */
	public static function v22_strip_pdf_footers(): void {
		global $wpdb;
		$t    = $wpdb->prefix . 'obc_exercises';
		$foot = '/\s*(onlinebasketballcoach\.nl\s*)?(©|&copy;)\s*\d{4}\s*INCITE(\s*\d{1,3}\s*\/\s*\d{1,3})?/iu';
		$rows = (array) $wpdb->get_results( "SELECT id, description, variation, coaching, effect, diagrams FROM {$t} WHERE CONCAT_WS(' ', description, variation, coaching, effect, diagrams) LIKE '%INCITE%' OR diagrams REGEXP '[0-9] ?/ ?[0-9]{1,3}\"'", ARRAY_A ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$u = [];
			foreach ( [ 'description', 'variation', 'coaching', 'effect' ] as $f ) {
				$v = (string) ( $r[ $f ] ?? '' );
				$n = preg_replace( '#<(p|li)>\s*</\1>#', '', (string) preg_replace( $foot, '', $v ) );
				if ( $n !== $v ) {
					$u[ $f ] = $n;
				}
			}
			$dgs = json_decode( (string) ( $r['diagrams'] ?? '' ), true );
			if ( is_array( $dgs ) ) {
				$changed = false;
				foreach ( $dgs as &$dg ) {
					if ( ! is_array( $dg ) || ! isset( $dg['caption'] ) || ! is_string( $dg['caption'] ) ) {
						continue;
					}
					$c = trim( (string) preg_replace( '/\s+\d{1,3}\s*\/\s*\d{1,3}\s*$/', '', (string) preg_replace( $foot, '', $dg['caption'] ) ) );
					if ( $c !== $dg['caption'] ) {
						$dg['caption'] = $c;
						$changed       = true;
					}
				}
				unset( $dg );
				if ( $changed ) {
					$u['diagrams'] = wp_json_encode( $dgs );
				}
			}
			if ( $u ) {
				$wpdb->update( $t, $u, [ 'id' => (int) $r['id'] ] );
			}
		}
	}

	/**
	 * v23: the preferred terms (Terms): "Dish-pass" instead of "dump-off pass", "finishen" instead of "afwerken". In
	 * exercises, the skill library, skills in the opleidingsplannen and the leerlijn versions.
	 */
	public static function v23_terms(): void {
		self::rewrite_terms( [ 'afwerk', 'dump%off', 'af te werken', 'afgewerkt', 'werken af', 'werkt af' ] );
	}

	/** v25: "maakt een drive" instead of "drijft" (and its other forms), in the same places as v23. */
	public static function v25_drive_terms(): void {
		self::rewrite_terms( [ 'drijf', 'drijv' ] );
	}

	/** v26: a video may belong to several skills (skill_ids, comma separated, with their names in skill_titles); the single skill moves into it. */
	public static function v26_video_skills(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_videos';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return;
		}
		$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore
		if ( ! in_array( 'skill_ids', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN skill_ids varchar(500) DEFAULT NULL AFTER skill_title" ); // phpcs:ignore
		}
		if ( ! in_array( 'skill_titles', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN skill_titles text DEFAULT NULL AFTER skill_ids" ); // phpcs:ignore
		}
		foreach ( (array) $wpdb->get_results( "SELECT id, skill_id, skill_title FROM {$t} WHERE skill_title IS NOT NULL AND skill_title <> '' AND ( skill_ids IS NULL OR skill_ids = '' )", ARRAY_A ) as $r ) { // phpcs:ignore
			$wpdb->update( $t, [ 'skill_ids' => (string) (int) $r['skill_id'], 'skill_titles' => wp_json_encode( [ (string) $r['skill_title'] ] ) ], [ 'id' => (int) $r['id'] ] );
		}
	}

	/** v30: a transcript and a summary per video (as TC Portaal v80), for search and for Claude's summary. */
	public static function v30_video_transcript(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_videos';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return;
		}
		$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore
		if ( ! in_array( 'transcript', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN transcript mediumtext DEFAULT NULL AFTER chapters" ); // phpcs:ignore
		}
		if ( ! in_array( 'summary', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN summary text DEFAULT NULL AFTER transcript" ); // phpcs:ignore
		}
	}

	/**
	 * v29: what an exercise card needs besides the texts (as TC Portaal v76): minutes, material, space, baskets, groups,
	 * waiting time and an easier and a harder variant, as one JSON object.
	 */
	/**
	 * v34 (as TC Portaal v87/v88): one place to write an exercise. New fields wedstrijdsituatie (situation), opstelling
	 * (setup), makkelijker (easier) and moeilijker (harder), filled from the description ("Opstelling: …"), the variation
	 * and the old card texts; the card keeps only minutes and material. The question becomes the decision-making accent:
	 * "Als …, dan …" lines move there from the coaching points, an old question to the players goes. A copy that matched
	 * its fingerprint (plan template) keeps matching.
	 */
	public static function v34_exercise_fields(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return;
		}
		$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore
		foreach ( [ 'situation' => 'phase', 'setup' => 'effect', 'easier' => 'description', 'harder' => 'easier' ] as $col => $after ) {
			if ( ! in_array( $col, $have, true ) ) {
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} text DEFAULT NULL AFTER {$after}" ); // phpcs:ignore
			}
		}
		$new_keys = [ 'setup', 'easier', 'harder', 'situation' ];
		$last     = 0;
		while ( true ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id LIMIT 200", $last ), ARRAY_A ); // phpcs:ignore
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				$new  = \OBC\Domain\Plans\ExerciseService::upgrade( array_diff_key( $r, array_flip( $new_keys ) ) + array_filter( array_intersect_key( $r, array_flip( $new_keys ) ), static fn( $v ) => null !== $v && '' !== $v ) );
				$card = \OBC\Domain\Plans\ExerciseService::card_in( is_string( $r['card'] ?? null ) ? json_decode( $r['card'], true ) : null );
				$new['card'] = $card ? wp_json_encode( $card ) : null;
				// The decision-making accent: only the rules (upgrade() already moved those of the coaching points).
				$rules           = \OBC\Domain\Plans\ExerciseService::split_rules( (string) ( $new['question'] ?? '' ) )[0];
				$new['question'] = $rules ? '<ul><li>' . implode( '</li><li>', $rules ) . '</li></ul>' : null;
				$set = [];
				foreach ( [ 'situation', 'setup', 'description', 'easier', 'harder', 'variation', 'card', 'question', 'coaching' ] as $k ) {
					$v = $new[ $k ] ?? null;
					$v = null === $v || '' === trim( wp_strip_all_tags( (string) $v ) ) ? ( 'card' === $k ? $v : null ) : $v;
					if ( (string) $v !== (string) ( $r[ $k ] ?? '' ) ) {
						$set[ $k ] = $v;
					}
				}
				if ( ! $set ) {
					continue;
				}
				if ( ! empty( $r['origin_hash'] ) && \OBC\Domain\Plans\ExerciseService::content_hash( $r ) === (string) $r['origin_hash'] ) {
					$set['origin_hash'] = \OBC\Domain\Plans\ExerciseService::content_hash( array_merge( $r, $set ) );
				}
				$wpdb->update( $t, $set, [ 'id' => (int) $r['id'] ] );
			}
		}
	}

	/** v35 (woordenboek 1.3, as TC Portaal v86): "ballhandler" (not balbezitter/balhouder), "boxed uit", "half veld" and "gap". */
	public static function v35_terms_ballhandler(): void {
		self::rewrite_terms( [ 'balbezit', 'houder', 'boxt uit', 'halve ba', 'gat' ] );
	}

	/**
	 * v36: the standard leerlijn 4.3 of TC Portaal (Spin dribble and Help the helper from U16, Kick-out pass and Push pass
	 * from U14, coordination up to U20, the reviewed texts of the learning goals, the Als-dan rules as one sentence),
	 * published on a site whose leerlijn has no concept.
	 */
	/**
	 * v37: matches from the NBB database (TC Portaal 1.30–1.32): the workspace is linked to its NBB club
	 * (clubs.settings.nbb), each team to an NBB team (teams.nbb_team); matches, standings, and per match the plan and the
	 * look back of the coach (with report, videos and files).
	 */
	public static function v37_matches(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cs = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$p}matches (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned DEFAULT NULL,
				team_id bigint(20) unsigned DEFAULT NULL,
				nbb_team bigint(20) unsigned NOT NULL DEFAULT 0,
				nbb_match bigint(20) unsigned NOT NULL,
				comp bigint(20) unsigned NOT NULL DEFAULT 0,
				comp_name varchar(190) DEFAULT NULL,
				kind varchar(20) DEFAULT NULL,
				starts_at datetime DEFAULT NULL,
				is_home tinyint(1) NOT NULL DEFAULT 0,
				home_name varchar(120) DEFAULT NULL,
				away_name varchar(120) DEFAULT NULL,
				opponent varchar(120) DEFAULT NULL,
				opponent_logo varchar(255) DEFAULT NULL,
				location varchar(160) DEFAULT NULL,
				city varchar(120) DEFAULT NULL,
				field varchar(60) DEFAULT NULL,
				score_home smallint(5) unsigned DEFAULT NULL,
				score_away smallint(5) unsigned DEFAULT NULL,
				played tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_match (club_id,nbb_match,nbb_team),
				KEY club_time (club_id,starts_at),
				KEY club_team (club_id,team_id,starts_at)
			) $cs;"
		);
		dbDelta(
			"CREATE TABLE {$p}standings (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned DEFAULT NULL,
				comp bigint(20) unsigned NOT NULL,
				comp_name varchar(190) DEFAULT NULL,
				kind varchar(20) DEFAULT NULL,
				half varchar(8) DEFAULT NULL,
				rows_json mediumtext DEFAULT NULL,
				changed_at datetime DEFAULT NULL,
				done tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_comp (club_id,comp)
			) $cs;"
		);
		dbDelta(
			"CREATE TABLE {$p}match_reviews (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned DEFAULT NULL,
				team_id bigint(20) unsigned NOT NULL,
				nbb_match bigint(20) unsigned NOT NULL,
				block smallint(5) unsigned NOT NULL DEFAULT 0,
				good text DEFAULT NULL,
				learned text DEFAULT NULL,
				practise text DEFAULT NULL,
				goals_json text DEFAULT NULL,
				plan_opponent longtext DEFAULT NULL,
				plan_lineup longtext DEFAULT NULL,
				plan_offense longtext DEFAULT NULL,
				plan_special longtext DEFAULT NULL,
				plan_defense longtext DEFAULT NULL,
				report longtext DEFAULT NULL,
				video_url varchar(500) DEFAULT NULL,
				videos_json longtext DEFAULT NULL,
				files_json longtext DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_match (club_id,team_id,nbb_match)
			) $cs;"
		);
		$t = "{$p}teams";
		if ( ! in_array( 'nbb_team', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ), true ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN nbb_team bigint(20) unsigned DEFAULT NULL" ); // phpcs:ignore
		}
	}

	public static function v36_leerlijn_4_3(): void {
		\OBC\Domain\Leerlijn\Leerlijn::forget();
		\OBC\Domain\Leerlijn\Leerlijn::adopt_bundled();
		\OBC\Domain\Leerlijn\Leerlijn::forget();
	}

	public static function v29_exercise_card(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t && ! in_array( 'card', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ), true ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN card text DEFAULT NULL AFTER intensity" ); // phpcs:ignore
		}
	}

	/**
	 * v28: small sided games get the fixed tag "Small sided game" (as TC Portaal v70). A copy that matched its fingerprint
	 * (plan template or central bank) keeps matching, so it keeps following.
	 */
	public static function v28_small_sided_games(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			return;
		}
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id LIMIT 500", $last ), ARRAY_A ) ?: []; // phpcs:ignore
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				$new  = \OBC\Domain\Plans\ExerciseService::ssg_tags( $r['tags'], (string) $r['title'] );
				if ( $new === $r['tags'] ) {
					continue;
				}
				$u   = [ 'tags' => $new ];
				$old = \OBC\Domain\Plans\ExerciseService::content_hash( $r );
				foreach ( [ 'origin_hash', 'central_hash' ] as $h ) {
					if ( ! empty( $r[ $h ] ) && $old === (string) $r[ $h ] ) {
						$u[ $h ] = \OBC\Domain\Plans\ExerciseService::content_hash( array_merge( $r, $u ) );
					}
				}
				$wpdb->update( $t, $u, [ 'id' => $last ] );
			}
		} while ( count( $rows ) === 500 );
	}

	/** v27: transitie, fast break, pivotvoet, man-meer- en man-minder-situatie (as TC Portaal v62), in the same places as v23. */
	public static function v27_more_terms(): void {
		self::rewrite_terms( [ 'omschakel', 'snelle aanval', 'draaivoet', 'overtal', 'ondertal' ] );
	}

	/** Applies Terms to the texts that contain one of the fragments (SQL LIKE, % allowed). */
	private static function rewrite_terms( array $fragments ): void {
		global $wpdb;
		$where = static fn( array $cols ) => implode( ' OR ', array_merge( ...array_map( static fn( $c ) => array_map( static fn( $f ) => "{$c} LIKE '%" . esc_sql( $f ) . "%'", $fragments ), $cols ) ) );
		$tables = [
			'exercises'     => [ 'title', 'tags', 'situation', 'goal', 'setup', 'description', 'easier', 'harder', 'variation', 'question', 'coaching', 'effect', 'diagrams', 'media' ],
			'skill_library' => [ 'title', 'tags', 'description', 'points', 'media' ],
			'plan_skills'   => [ 'title', 'tags', 'description', 'points', 'media', 'accent' ],
		];
		foreach ( $tables as $name => $cols ) {
			$t = $wpdb->prefix . 'obc_' . $name;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
				continue;
			}
			$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore
			$cols = array_values( array_intersect( $cols, $have ) );
			$rows = (array) $wpdb->get_results( "SELECT * FROM {$t} WHERE " . $where( $cols ), ARRAY_A ); // phpcs:ignore
			// A copy that still matched its fingerprint (of the plan template or the central bank) keeps matching, so it keeps following.
			$hash = [ 'skill_library' => [ \OBC\Domain\Plans\SkillLibrary::class, 'content_hash' ], 'exercises' => [ \OBC\Domain\Plans\ExerciseService::class, 'content_hash' ] ][ $name ] ?? null;
			foreach ( $rows as $r ) {
				$u = [];
				foreach ( $cols as $c ) {
					$v = (string) ( $r[ $c ] ?? '' );
					$n = \OBC\Domain\Plans\Terms::apply( $v );
					if ( $n !== $v ) {
						$u[ $c ] = $n;
					}
				}
				if ( ! $u ) {
					continue;
				}
				if ( $hash ) {
					$old = $hash( $r );
					$new = $hash( array_merge( $r, $u ) );
					foreach ( [ 'origin_hash', 'central_hash' ] as $h ) {
						if ( ! empty( $r[ $h ] ) && $old === (string) $r[ $h ] ) {
							$u[ $h ] = $new;
						}
					}
				}
				$wpdb->update( $t, $u, [ 'id' => (int) $r['id'] ] );
			}
		}
		$t = $wpdb->prefix . 'obc_lrn_versions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
			foreach ( (array) $wpdb->get_results( "SELECT id, data FROM {$t} WHERE " . $where( [ 'data' ] ), ARRAY_A ) as $r ) { // phpcs:ignore
				$n = \OBC\Domain\Plans\Terms::apply( (string) $r['data'] );
				if ( $n !== $r['data'] && is_array( json_decode( $n, true ) ) ) {
					$wpdb->update( $t, [ 'data' => $n ], [ 'id' => (int) $r['id'] ] );
				}
			}
			if ( class_exists( '\\OBC\\Domain\\Leerlijn\\Leerlijn' ) ) {
				\OBC\Domain\Leerlijn\Leerlijn::forget();
			}
		}
	}

	/** v24: video's (YouTube/Vimeo per topic, for yourself or all coaches), with questions and answers. */
	public static function v24_videos(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$p}videos (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				topic varchar(40) NOT NULL DEFAULT 'overig',
				title varchar(190) NOT NULL,
				url varchar(500) NOT NULL,
				notes text DEFAULT NULL,
				chapters text DEFAULT NULL,
				skill_id bigint(20) unsigned DEFAULT NULL,
				skill_title varchar(160) DEFAULT NULL,
				skill_ids varchar(500) DEFAULT NULL,
				skill_titles text DEFAULT NULL,
				category_codes varchar(255) DEFAULT NULL,
				visibility varchar(10) NOT NULL DEFAULT 'all',
				pinned tinyint(1) NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club (club_id),
				KEY visibility (visibility)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$p}video_comments (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				video_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned DEFAULT NULL,
				body text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY video (video_id)
			) {$c};"
		);
	}

	/** All tables of the plugin, without prefix (for uninstall). */
	/** v17: the Masterplan principles and techniques count in the leerlijn: recompute the automatic proposals. */
	public static function v18_masterplan_taal(): void {
		self::masterplan_language( \OBC\Infrastructure\Db::table( 'exercises' ), OBC_DIR . 'data/migrations/masterplan-taal-2026-11.json' );
	}

	/**
	 * Language round of the 22 Masterplan exercises (November 2026): existing copies get the new sentences,
	 * matched by title, and only where the old sentence is still there unchanged (a club's own edit stays).
	 */
	public static function masterplan_language( string $table, string $file ): int {
		global $wpdb;
		$map = json_decode( (string) @file_get_contents( $file ), true ); // phpcs:ignore
		$map = is_array( $map ) ? (array) ( $map['exercises'] ?? [] ) : [];
		if ( ! $map ) {
			return 0;
		}
		$swap = static function ( string $text, string $old, string $new ): string {
			foreach ( array_unique( [ $old, html_entity_decode( $old, ENT_QUOTES, 'UTF-8' ) ] ) as $o ) {
				if ( 1 === substr_count( $text, $o ) ) {
					return str_replace( $o, $o === $old ? $new : html_entity_decode( $new, ENT_QUOTES, 'UTF-8' ), $text );
				}
			}
			return $text;
		};
		$n = 0;
		foreach ( $map as $title => $edits ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, goal, description, variation, question, effect, diagrams FROM {$table} WHERE title = %s", $title ), ARRAY_A ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$new = $r;
				$dg  = json_decode( (string) $r['diagrams'], true );
				$dg  = is_array( $dg ) ? $dg : [];
				foreach ( (array) $edits as $e ) {
					[ $field, $old, $to ] = $e;
					if ( 'caption' === $field ) {
						foreach ( $dg as $i => $d ) {
							if ( is_array( $d ) && isset( $d['caption'] ) ) {
								$dg[ $i ]['caption'] = $swap( (string) $d['caption'], $old, $to );
							}
						}
					} elseif ( isset( $new[ $field ] ) ) {
						$new[ $field ] = $swap( (string) $new[ $field ], $old, $to );
					}
				}
				$new['diagrams'] = $dg ? wp_json_encode( $dg ) : $r['diagrams'];
				$set = array_diff_assoc( array_intersect_key( $new, array_flip( [ 'goal', 'description', 'variation', 'question', 'effect', 'diagrams' ] ) ), $r );
				if ( $set ) {
					$wpdb->update( $table, $set, [ 'id' => (int) $r['id'] ] );
					++$n;
				}
			}
		}
		return $n;
	}

	public static function v17_leerlijn_masterplan(): void {
		\OBC\Domain\Leerlijn\Classifier::refresh_all();
	}

	/**
	 * v31: the standard leerlijn 4.2 "één lijst" (data/leerlijn/leerlijn.json) replaces leerlijn 3: published on a new
	 * site, and on a site with an older leerlijn (without a concept), with the merged codes moved along.
	 */
	public static function v31_leerlijn_een_lijst(): void {
		\OBC\Domain\Leerlijn\Leerlijn::forget();
		\OBC\Domain\Leerlijn\Leerlijn::install_bundled();
		\OBC\Domain\Leerlijn\Leerlijn::forget();
		\OBC\Domain\Leerlijn\Leerlijn::adopt_bundled();
	}

	/**
	 * v33: one spelling per tag (as TC Portaal 1.17.2): the tags of every exercise, the central bank and the coaches' own,
	 * through ExerciseService::tags_in(). Only on a Dutch site; elsewhere the tags are in the site language.
	 */
	public static function v33_tags_one_spelling(): void {
		global $wpdb;
		if ( '' !== \OBC\Domain\Plans\ContentI18n::lang() ) {
			return;
		}
		$t    = $wpdb->prefix . 'obc_exercises';
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE id > %d ORDER BY id LIMIT 500", $last ), ARRAY_A ) ?: []; // phpcs:ignore
			foreach ( $rows as $r ) {
				$last = (int) $r['id'];
				if ( null === $r['tags'] || '' === $r['tags'] ) {
					continue;
				}
				$new = \OBC\Domain\Plans\ExerciseService::tags_in( explode( ',', (string) $r['tags'] ) );
				if ( $new === $r['tags'] ) {
					continue;
				}
				// A fingerprint that matched before still matches: the exercise does not count as changed by its owner.
				$u   = [ 'tags' => $new ];
				$old = \OBC\Domain\Plans\ExerciseService::content_hash( $r );
				foreach ( [ 'origin_hash', 'central_hash' ] as $h ) {
					if ( ! empty( $r[ $h ] ) && $old === (string) $r[ $h ] ) {
						$u[ $h ] = \OBC\Domain\Plans\ExerciseService::content_hash( array_merge( $r, $u ) );
					}
				}
				$wpdb->update( $t, $u, [ 'id' => $last ] );
			}
		} while ( count( $rows ) === 500 );
	}

	/**
	 * v32: season planning per team as in TC Portaal 1.12: a role per planned learning goal and block (accent, doorlopend,
	 * herhaling), the block evaluation per team, block and learning goal, and the handover per team.
	 */
	public static function v32_season_roles_evals_handover(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = $p . 'season_goals';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t && ! in_array( 'role', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ), true ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN role varchar(12) NOT NULL DEFAULT '' AFTER sort" ); // phpcs:ignore
		}
		dbDelta(
			"CREATE TABLE {$p}season_evals (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				block tinyint(3) unsigned NOT NULL DEFAULT 1,
				goal_code varchar(8) NOT NULL,
				seen_ex tinyint(1) unsigned NOT NULL DEFAULT 0,
				seen_form tinyint(1) unsigned NOT NULL DEFAULT 0,
				seen_match tinyint(1) unsigned NOT NULL DEFAULT 0,
				more_time tinyint(1) unsigned NOT NULL DEFAULT 0,
				note varchar(400) DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY team_block (club_id,team_id,season_id,block)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$p}season_handovers (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				mentaal text DEFAULT NULL,
				toegewijd text DEFAULT NULL,
				note text DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY team (club_id,team_id,season_id)
			) {$c};"
		);
	}

	public static function tables(): array {
		return [ 'clubs', 'club_memberships', 'seasons', 'categories', 'teams', 'persons', 'trainer_assignments', 'team_sessions', 'plans', 'plan_chapters', 'plan_skill_types', 'plan_skills', 'plan_acks', 'skill_library', 'season_skills', 'season_marks', 'season_notes', 'exercises', 'trainings', 'plays', 'playbooks', 'audit_events', 'locations', 'wiki_pages', 'diagram_templates', 'lrn_versions', 'season_goals', 'videos', 'video_comments', 'season_evals', 'season_handovers', 'matches', 'standings', 'match_reviews' ];
	}

	/**
	 * v2: skills a plan template (Masterplan) put in the library remember that draft and a fingerprint of their content,
	 * so deleting the draft removes the ones the coach did not change.
	 */
	/**
	 * v4: exercises get tags. Exercises imported from onlinebasketballcoach.nl get the tags of the old site, and the
	 * line "Op onlinebasketballcoach.nl hoorde deze oefening bij: …" leaves their description.
	 */
	public static function v4_exercise_tags(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $t . ' LIKE %s', 'tags' ) ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN tags varchar(1000) DEFAULT NULL AFTER title" ); // phpcs:ignore
		}
		foreach ( (array) $wpdb->get_results( "SELECT id, description FROM {$t} WHERE description LIKE '%hoorde deze oefening bij%'", ARRAY_A ) as $r ) { // phpcs:ignore
			$d = preg_replace( '#<p><em>Op onlinebasketballcoach\.nl hoorde deze oefening bij:.*?</em></p>#s', '', (string) $r['description'] );
			$wpdb->update( $t, [ 'description' => $d ], [ 'id' => (int) $r['id'] ] );
		}
		$map  = get_option( 'obc_ex_import', [] );
		$file = OBC_DIR . 'data/exercises/onlinebasketballcoach.json.gz';
		if ( is_array( $map ) && $map && is_readable( $file ) ) {
			$data = json_decode( (string) gzdecode( (string) file_get_contents( $file ) ), true ); // phpcs:ignore
			foreach ( (array) ( $data['items'] ?? [] ) as $it ) {
				$id = (int) ( $map[ (int) $it['src'] ] ?? 0 );
				if ( $id && ! empty( $it['tags'] ) ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET tags = %s WHERE id = %d AND (tags IS NULL OR tags = '')", \OBC\Domain\Plans\ExerciseService::tags_in( $it['tags'] ), $id ) ); // phpcs:ignore
				}
			}
		}
	}

	/** v5: exercises a plan template (Masterplan) brought in remember that draft and a fingerprint, like skills (v2). */
	public static function v5_exercise_origin(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		foreach ( [ 'origin_plan_id' => 'bigint(20) unsigned DEFAULT NULL', 'origin_hash' => 'char(40) DEFAULT NULL' ] as $col => $def ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", $col ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" ); // phpcs:ignore
			}
		}
	}

	/**
	 * v6: the central bank as master library. Skills remember where they came from (source) and, for copies of the
	 * bank, which skill (central_id) and their fingerprint at copying (central_hash). The tag "onlinebasketballcoach.nl"
	 * goes. The bank gets the template's skills and exercises, its exercises their age categories, and existing
	 * copies of bank skills (same name, same text) are linked to it.
	 */
	public static function v6_central_bank(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_skill_library';
		foreach ( [ 'source' => 'varchar(20) DEFAULT NULL', 'central_id' => 'bigint(20) unsigned DEFAULT NULL', 'central_hash' => 'char(40) DEFAULT NULL' ] as $col => $def ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", $col ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" ); // phpcs:ignore
			}
		}
		$rows = \OBC\Domain\Core\CentralBank::template_rows();
		foreach ( (array) $wpdb->get_results( "SELECT id, title, tags, source FROM {$t}", ARRAY_A ) as $r ) { // phpcs:ignore
			$tags = array_values( array_filter( array_map( 'trim', explode( ',', (string) $r['tags'] ) ), static fn( $x ) => '' !== $x && 'onlinebasketballcoach.nl' !== mb_strtolower( $x ) ) );
			$k    = mb_strtolower( trim( (string) $r['title'] ) );
			$wpdb->update( $t, [ 'tags' => $tags ? implode( ',', $tags ) : null, 'source' => $r['source'] ?: ( isset( $rows[ $k ] ) ? \OBC\Domain\Core\CentralBank::template_source( $rows[ $k ] ) : 'own' ) ], [ 'id' => (int) $r['id'] ] );
		}
		\OBC\Domain\Core\CentralBank::sync();
		$central = \OBC\Domain\Core\ClubService::central_id( false );
		if ( $central ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title, description FROM {$t} WHERE club_id = %d", $central ), ARRAY_A ) as $b ) { // phpcs:ignore
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id <> %d AND central_id IS NULL AND title = %s", $central, $b['title'] ), ARRAY_A ) as $r ) { // phpcs:ignore
					$same = (string) $r['description'] === (string) $b['description'];
					$wpdb->update( $t, [ 'central_id' => (int) $b['id'], 'central_hash' => $same ? \OBC\Domain\Plans\SkillLibrary::content_hash( $r ) : null ], [ 'id' => (int) $r['id'] ] );
				}
			}
		}
	}

	/**
	 * v7: the Masterplan is a choice. The central bank gives every coach the skills and exercises of
	 * onlinebasketballcoach.nl (13 skills that were merged into Masterplan techniques are back as their own skill, and
	 * the exercises are linked to those skills again). The Masterplan exercises leave the bank: they come with loading
	 * the Masterplan. Coaches without the Masterplan lose the unchanged Masterplan copies they got; coaches with it get
	 * the Masterplan exercises in their own workspace.
	 */
	public static function v7_masterplan_choice(): void {
		global $wpdb;
		$central = \OBC\Domain\Core\ClubService::central_id( false );
		if ( ! $central ) {
			return;
		}
		\OBC\Domain\Core\CentralBank::sync();
		$cctx = \OBC\Infrastructure\Context::system( $central );
		( new \OBC\Domain\Plans\ExerciseImport( $cctx ) )->relink();
		$tpls = \OBC\Domain\Plans\PlanService::templates( $cctx );
		$tpl  = $tpls['nbb-masterplan-2026'] ?? reset( $tpls );
		$ex   = array_values( (array) ( $tpl['exercises'] ?? [] ) );
		$e    = $wpdb->prefix . 'obc_exercises';
		foreach ( $ex as $row ) {
			$wpdb->delete( $e, [ 'club_id' => $central, 'title' => (string) $row['title'] ] );
		}
		$t = $wpdb->prefix . 'obc_skill_library';
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}obc_clubs WHERE id <> %d", $central ) ) as $club ) { // phpcs:ignore
			$club = (int) $club;
			$ctx  = \OBC\Infrastructure\Context::system( $club );
			$plan = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}obc_plans WHERE club_id = %d AND template_key IS NOT NULL AND status IN ('draft','adopted') ORDER BY id DESC LIMIT 1", $club ), ARRAY_A ); // phpcs:ignore
			if ( $plan ) {
				( new \OBC\Domain\Plans\ExerciseService( $ctx ) )->import_template( $ex, (int) $plan['id'] );
			} else {
				$lib = new \OBC\Domain\Plans\SkillLibrary( $ctx );
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d AND source = 'masterplan' AND central_id IS NOT NULL", $club ), ARRAY_A ) as $r ) { // phpcs:ignore
					$used = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}obc_season_skills WHERE skill_id = %d LIMIT 1", (int) $r['id'] ) ) // phpcs:ignore
						|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}obc_plan_skills WHERE skill_id = %d LIMIT 1", (int) $r['id'] ) ); // phpcs:ignore
					if ( $used || \OBC\Domain\Plans\SkillLibrary::content_hash( $r ) !== (string) $r['central_hash'] ) {
						continue;
					}
					try {
						$lib->delete( (int) $r['id'] );
					} catch ( \Throwable $x ) {
						continue;
					}
				}
			}
			\OBC\Domain\Core\CentralBank::copy_to( $ctx );
		}
	}

	/**
	 * v8: no double skills. 13 Masterplan techniques are the same as a skill of onlinebasketballcoach.nl (Crossover =
	 * Cross over dribbel, Close-out = Close Out, ...). In every workspace (the central bank too) the technique is merged
	 * into that skill: plan, planbord, exercises and plays point to it.
	 */
	public static function v8_no_double_skills(): void {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}obc_clubs" ) as $club ) { // phpcs:ignore
			\OBC\Domain\Core\CentralBank::dedupe( (int) $club );
		}
	}

	/** v9: coaches whose planbord is still empty get the basic planning of the skills of onlinebasketballcoach.nl. */
	public static function v9_basis_planning(): void {
		global $wpdb;
		$central = \OBC\Domain\Core\ClubService::central_id( false );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}obc_clubs WHERE id <> %d", (int) $central ) ) as $club ) { // phpcs:ignore
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}obc_season_skills WHERE club_id = %d LIMIT 1", (int) $club ) ) ) { // phpcs:ignore
				continue;
			}
			try {
				\OBC\Domain\Plans\SeasonPlanService::seed_basis( \OBC\Infrastructure\Context::system( (int) $club ) );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * v10: the tile picture of onlinebasketballcoach.nl (basket with ball, "jeugdplan-basketball-maken_…", the featured
	 * image of the overview there) is not part of an exercise: removed from imported exercises and their copies.
	 */
	public static function v10_drop_tile_images(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		foreach ( (array) $wpdb->get_results( "SELECT id, club_id, media FROM {$t} WHERE media LIKE '%jeugdplan-basketball-maken%'", ARRAY_A ) as $r ) { // phpcs:ignore
			$keep = [];
			foreach ( \OBC\Domain\Plans\SkillMedia::decode( $r['media'] ) as $m ) {
				if ( 'image' === ( $m['k'] ?? '' ) && str_contains( (string) ( $m['src'] ?? '' ), 'jeugdplan-basketball-maken' ) ) {
					\OBC\Infrastructure\AttachmentStore::remove( (int) $r['club_id'], [ 'kind' => 'file', 'path' => $m['path'] ] );
					continue;
				}
				$keep[] = $m;
			}
			$wpdb->update( $t, [ 'media' => $keep ? \OBC\Domain\Plans\SkillMedia::encode( $keep ) : null ], [ 'id' => (int) $r['id'] ] );
		}
	}

	/**
	 * v11: a training gets a location (from the training schedule, changeable) and notes: announcements, absent
	 * players, points of attention (from the previous training) and the coach's reflection afterwards.
	 */
	public static function v11_training_notes(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_trainings';
		foreach ( [ 'location_id' => 'bigint(20) unsigned DEFAULT NULL', 'notes' => 'longtext DEFAULT NULL' ] as $col => $def ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", $col ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" ); // phpcs:ignore
			}
		}
		// Planned trainings get the location of the matching time in the training schedule.
		$s = $wpdb->prefix . 'obc_team_sessions';
		foreach ( (array) $wpdb->get_results( "SELECT id, team_id, date, start_time FROM {$t} WHERE location_id IS NULL AND team_id IS NOT NULL AND date IS NOT NULL", ARRAY_A ) as $r ) { // phpcs:ignore
			$wd  = (int) gmdate( 'N', strtotime( $r['date'] . ' 12:00:00' ) );
			$loc = $wpdb->get_var( $wpdb->prepare( "SELECT location_id FROM {$s} WHERE team_id = %d AND weekday = %d AND location_id IS NOT NULL ORDER BY ( start_time = %s ) DESC LIMIT 1", (int) $r['team_id'], $wd, (string) $r['start_time'] ) ); // phpcs:ignore
			if ( $loc ) {
				$wpdb->update( $t, [ 'location_id' => (int) $loc ], [ 'id' => (int) $r['id'] ] );
			}
		}
	}

	/** v12: coaches who loaded the Masterplan get its skills on the planbord (techniques moved to the Masterplan's place). */
	public static function v12_planbord_masterplan(): void {
		global $wpdb;
		$central = (int) \OBC\Domain\Core\ClubService::central_id( false );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}obc_clubs WHERE id <> %d", $central ) ) as $club ) { // phpcs:ignore
			$ctx = \OBC\Infrastructure\Context::system( (int) $club );
			if ( ! \OBC\Domain\Core\CentralBank::has_masterplan( $ctx ) ) {
				continue;
			}
			try {
				\OBC\Domain\Plans\SeasonPlanService::apply_masterplan( $ctx );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/** v13: diagram templates, to reuse a drawn court in exercises and plays. */
	public static function v13_diagram_templates(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$p}diagram_templates (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				title varchar(120) NOT NULL,
				diagram longtext NOT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club (club_id)
			) {$c};"
		);
	}

	/** v14: exercises get coaching points (what the coach watches and corrects), next to the coach question. */
	public static function v14_exercise_coaching(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_exercises';
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", 'coaching' ) ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN coaching text DEFAULT NULL AFTER question" ); // phpcs:ignore
		}
	}

	/**
	 * v15: leerlijn version 3 (themes, learning goals, phases A/T/V): versions of the dataset, the classification of
	 * exercises (leerlijn skills and phase per age) and learning goals on the planbord. The leerlijn that ships with
	 * the plugin is published and every exercise gets the automatic proposal.
	 */
	public static function v15_leerlijn(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$p}lrn_versions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				label varchar(120) NOT NULL DEFAULT '',
				filename varchar(190) NOT NULL DEFAULT '',
				sha256 char(64) NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'draft',
				data longtext NOT NULL,
				report longtext DEFAULT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				published_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY sha (sha256)
			) {$c};"
		);
		dbDelta(
			"CREATE TABLE {$p}season_goals (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				category_id bigint(20) unsigned NOT NULL,
				goal_code varchar(8) NOT NULL,
				block tinyint(3) unsigned NOT NULL DEFAULT 1,
				sort int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY season_cat (club_id,season_id,category_id)
			) {$c};"
		);
		$t = $p . 'exercises';
		foreach ( [ 'lrn_skills' => 'varchar(2000) DEFAULT NULL', 'lrn_ages' => 'varchar(100) DEFAULT NULL', 'lrn_mode' => 'varchar(8) DEFAULT NULL' ] as $col => $def ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", $col ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" ); // phpcs:ignore
			}
		}
		\OBC\Domain\Leerlijn\Leerlijn::install_bundled();
	}

	/** v16: the learning goals of the leerlijn a coach confirmed for a given training ("L004,m:L022"; m: = added by hand). */
	public static function v16_trained_goals(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_trainings';
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", 'lrn_goals' ) ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t} ADD COLUMN lrn_goals varchar(600) DEFAULT NULL" ); // phpcs:ignore
		}
	}

	/** v3: the wiki (from TC Portaal): pages in a tree with tags, rich text and images. */
	public static function v3_wiki(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$p}wiki_pages (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				parent_id bigint(20) unsigned DEFAULT NULL,
				title varchar(190) NOT NULL,
				tags varchar(1000) DEFAULT NULL,
				body longtext NOT NULL,
				images text DEFAULT NULL,
				sort int(11) NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_parent (club_id,parent_id,sort)
			) {$c};"
		);
	}

	public static function v2_template_origin(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'obc_skill_library';
		foreach ( [ 'origin_plan_id' => 'bigint(20) unsigned DEFAULT NULL', 'origin_hash' => 'char(40) DEFAULT NULL' ] as $col => $def ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t} LIKE %s", $col ) ) ) { // phpcs:ignore
				$wpdb->query( "ALTER TABLE {$t} ADD COLUMN {$col} {$def}" ); // phpcs:ignore
			}
		}
	}

	public static function v1_initial_schema(): void {
		global $wpdb;
		$p = $wpdb->prefix . 'obc_';
		$c = $wpdb->get_charset_collate();
		foreach ( [
			"CREATE TABLE {$p}clubs (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(64) NOT NULL,
				name varchar(190) NOT NULL,
				sport varchar(32) NOT NULL DEFAULT 'basketball',
				timezone varchar(64) NOT NULL DEFAULT 'Europe/Amsterdam',
				locale varchar(10) NOT NULL DEFAULT 'nl_NL',
				status varchar(20) NOT NULL DEFAULT 'active',
				contact_email varchar(190) DEFAULT NULL,
				city varchar(120) DEFAULT NULL,
				federation_ref varchar(40) DEFAULT NULL,
				settings longtext DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$c};",
			"CREATE TABLE {$p}club_memberships (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned NOT NULL,
				role_key varchar(32) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				expires_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_user (club_id,wp_user_id),
				KEY wp_user_id (wp_user_id)
			) {$c};",
			"CREATE TABLE {$p}seasons (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				name varchar(64) NOT NULL,
				start_at date NOT NULL,
				end_at date NOT NULL,
				split_at date DEFAULT NULL,
				status varchar(20) NOT NULL DEFAULT 'draft',
				rulebook varchar(40) DEFAULT NULL,
				created_at datetime NOT NULL,
				plan_settings longtext DEFAULT NULL,
				hall_from date DEFAULT NULL,
				hall_to date DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY club_status (club_id,status)
			) {$c};",
			"CREATE TABLE {$p}categories (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				name varchar(64) NOT NULL,
				code varchar(16) NOT NULL,
				age_min tinyint(3) unsigned NOT NULL DEFAULT 0,
				age_max tinyint(3) unsigned NOT NULL DEFAULT 99,
				gender varchar(10) DEFAULT NULL,
				custom tinyint(1) unsigned NOT NULL DEFAULT 0,
				sort smallint(5) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY club_id (club_id)
			) {$c};",
			"CREATE TABLE {$p}teams (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				category_id bigint(20) unsigned DEFAULT NULL,
				kind varchar(20) NOT NULL DEFAULT 'competition',
				gender varchar(10) DEFAULT NULL,
				name varchar(120) NOT NULL,
				level varchar(60) DEFAULT NULL,
				capacity smallint(5) unsigned NOT NULL DEFAULT 0,
				first_match_at date DEFAULT NULL,
				member_stop_at date DEFAULT NULL,
				member_stop_note varchar(190) DEFAULT NULL,
				location_id bigint(20) unsigned DEFAULT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				location varchar(190) DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_season (club_id,season_id),
				KEY club_status (club_id,status),
				KEY club_location (club_id,location_id)
			) {$c};",
			"CREATE TABLE {$p}persons (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				kind varchar(20) NOT NULL DEFAULT 'player',
				is_player tinyint(1) NOT NULL DEFAULT 0,
				is_trainer tinyint(1) NOT NULL DEFAULT 0,
				first_name varchar(80) NOT NULL,
				last_name varchar(120) NOT NULL,
				date_of_birth date DEFAULT NULL,
				gender varchar(10) DEFAULT NULL,
				external_ref varchar(64) DEFAULT NULL,
				email varchar(190) DEFAULT NULL,
				phone varchar(40) DEFAULT NULL,
				qualifications varchar(255) DEFAULT NULL,
				availability varchar(255) DEFAULT NULL,
				wp_user_id bigint(20) unsigned DEFAULT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				inactive_at datetime DEFAULT NULL,
				anonymized_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				club_membership varchar(120) DEFAULT NULL,
				federation_membership_type varchar(120) DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_ref (club_id,external_ref),
				KEY club_kind_status (club_id,kind,status),
				KEY club_name (club_id,last_name),
				KEY club_roles (club_id,is_player,is_trainer,status)
			) {$c};",
			"CREATE TABLE {$p}trainer_assignments (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				person_id bigint(20) unsigned NOT NULL,
				wp_user_id bigint(20) unsigned DEFAULT NULL,
				role varchar(20) NOT NULL DEFAULT 'head',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_season (club_id,season_id),
				KEY team_id (team_id),
				KEY wp_user_id (wp_user_id)
			) {$c};",
			"CREATE TABLE {$p}team_sessions (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				weekday tinyint(1) unsigned NOT NULL,
				start_time time NOT NULL,
				end_time time NOT NULL,
				location_id bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				surface varchar(20) DEFAULT NULL,
				parts tinyint(3) unsigned DEFAULT NULL,
				schedule varchar(10) NOT NULL DEFAULT 'main',
				PRIMARY KEY  (id),
				KEY club_team (club_id,team_id),
				KEY club_weekday (club_id,weekday)
			) {$c};",
			"CREATE TABLE {$p}plans (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned DEFAULT NULL,
				title varchar(160) NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'draft',
				based_on_id bigint(20) unsigned DEFAULT NULL,
				template_key varchar(60) DEFAULT NULL,
				decision_id bigint(20) unsigned DEFAULT NULL,
				adopted_at datetime DEFAULT NULL,
				adopted_by bigint(20) unsigned DEFAULT NULL,
				source_file varchar(64) DEFAULT NULL,
				created_by bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_status (club_id,status)
			) {$c};",
			"CREATE TABLE {$p}plan_chapters (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				plan_id bigint(20) unsigned NOT NULL,
				kind varchar(10) NOT NULL DEFAULT 'text',
				title varchar(160) NOT NULL,
				body mediumtext DEFAULT NULL,
				sort smallint(5) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_plan (club_id,plan_id)
			) {$c};",
			"CREATE TABLE {$p}plan_skill_types (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				name varchar(60) NOT NULL,
				color varchar(7) NOT NULL DEFAULT '#5b6b78',
				sort smallint(5) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_id (club_id)
			) {$c};",
			"CREATE TABLE {$p}plan_skills (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				plan_id bigint(20) unsigned NOT NULL,
				skill_id bigint(20) unsigned DEFAULT NULL,
				category_id bigint(20) unsigned NOT NULL,
				type_id bigint(20) unsigned DEFAULT NULL,
				repeats_of bigint(20) unsigned DEFAULT NULL,
				title varchar(160) NOT NULL DEFAULT '',
				tags varchar(255) DEFAULT NULL,
				description text DEFAULT NULL,
				points text DEFAULT NULL,
				media text DEFAULT NULL,
				related varchar(500) DEFAULT NULL,
				accent varchar(255) DEFAULT NULL,
				image_path varchar(64) DEFAULT NULL,
				image_mime varchar(40) DEFAULT NULL,
				video_url varchar(500) DEFAULT NULL,
				sort smallint(5) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_plan (club_id,plan_id),
				KEY repeats (club_id,repeats_of),
				KEY club_skill (club_id,skill_id)
			) {$c};",
			"CREATE TABLE {$p}plan_acks (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				plan_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				acked_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY plan_user (club_id,plan_id,user_id)
			) {$c};",
			"CREATE TABLE {$p}skill_library (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				type_id bigint(20) unsigned DEFAULT NULL,
				title varchar(160) NOT NULL,
				tags varchar(255) DEFAULT NULL,
				description text DEFAULT NULL,
				points text DEFAULT NULL,
				media text DEFAULT NULL,
				related varchar(500) DEFAULT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				shared tinyint(1) unsigned NOT NULL DEFAULT 1,
				image_path varchar(64) DEFAULT NULL,
				image_mime varchar(40) DEFAULT NULL,
				video_url varchar(500) DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_id (club_id)
			) {$c};",
			"CREATE TABLE {$p}season_skills (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned NOT NULL,
				category_id bigint(20) unsigned NOT NULL,
				block_no tinyint(3) unsigned NOT NULL DEFAULT 1,
				skill_id bigint(20) unsigned NOT NULL,
				sort int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_season_cat (club_id,season_id,category_id),
				KEY club_skill (club_id,skill_id)
			) {$c};",
			"CREATE TABLE {$p}season_marks (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				season_skill_id bigint(20) unsigned NOT NULL,
				done_at datetime NOT NULL,
				done_by bigint(20) unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY team_item (team_id,season_skill_id),
				KEY club_team (club_id,team_id)
			) {$c};",
			"CREATE TABLE {$p}season_notes (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				week date NOT NULL,
				note text NOT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY team_week (team_id,week),
				KEY club_team (club_id,team_id)
			) {$c};",
			"CREATE TABLE {$p}exercises (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				title varchar(160) NOT NULL,
				phase varchar(20) NOT NULL DEFAULT 'all',
				goal text DEFAULT NULL,
				description text DEFAULT NULL,
				variation text DEFAULT NULL,
				question text DEFAULT NULL,
				effect text DEFAULT NULL,
				skill_ids varchar(1000) DEFAULT NULL,
				category_ids varchar(500) DEFAULT NULL,
				media text DEFAULT NULL,
				diagrams longtext DEFAULT NULL,
				shared tinyint(1) unsigned NOT NULL DEFAULT 1,
				min_players smallint(5) unsigned DEFAULT NULL,
				intensity tinyint(3) unsigned DEFAULT NULL,
				card text DEFAULT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_title (club_id,title)
			) {$c};",
			"CREATE TABLE {$p}trainings (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				season_id bigint(20) unsigned DEFAULT NULL,
				team_id bigint(20) unsigned DEFAULT NULL,
				date date DEFAULT NULL,
				start_time time DEFAULT NULL,
				end_time time DEFAULT NULL,
				title varchar(160) DEFAULT NULL,
				status varchar(10) NOT NULL DEFAULT 'planned',
				is_template tinyint(1) unsigned NOT NULL DEFAULT 0,
				blocks longtext DEFAULT NULL,
				marked_ids varchar(1000) DEFAULT NULL,
				location_id bigint(20) unsigned DEFAULT NULL,
				notes longtext DEFAULT NULL,
				created_by bigint(20) unsigned DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_team_date (club_id,team_id,date),
				KEY club_template (club_id,is_template,created_by)
			) {$c};",
			"CREATE TABLE {$p}plays (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				category varchar(20) NOT NULL DEFAULT 'attack',
				title varchar(160) NOT NULL,
				call_name varchar(120) DEFAULT NULL,
				against varchar(10) NOT NULL DEFAULT 'man',
				status varchar(20) NOT NULL DEFAULT 'new',
				steps longtext DEFAULT NULL,
				skill_ids varchar(1000) DEFAULT NULL,
				exercise_ids varchar(1000) DEFAULT NULL,
				sort int(11) NOT NULL DEFAULT 0,
				created_by bigint(20) unsigned DEFAULT NULL,
				updated_by bigint(20) unsigned DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_team (club_id,team_id)
			) {$c};",
			"CREATE TABLE {$p}playbooks (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				team_id bigint(20) unsigned NOT NULL,
				token varchar(40) DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY club_team (club_id,team_id),
				KEY token (token)
			) {$c};",
			"CREATE TABLE {$p}audit_events (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned DEFAULT NULL,
				actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(64) NOT NULL,
				target_type varchar(40) NOT NULL,
				target_id bigint(20) unsigned DEFAULT NULL,
				metadata longtext DEFAULT NULL,
				request_id char(36) NOT NULL,
				ip_hash char(64) DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY club_created (club_id,created_at),
				KEY club_action (club_id,action)
			) {$c};",
			"CREATE TABLE {$p}locations (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				club_id bigint(20) unsigned NOT NULL,
				name varchar(120) NOT NULL,
				address varchar(190) DEFAULT NULL,
				types varchar(120) DEFAULT NULL,
				notes varchar(255) DEFAULT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				created_at datetime NOT NULL,
				fields tinyint(3) unsigned NOT NULL DEFAULT 1,
				kind varchar(10) NOT NULL DEFAULT 'hall',
				surfaces text DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY club_status (club_id,status)
			) {$c};",
		] as $sql ) {
			dbDelta( $sql );
		}
	}
}
