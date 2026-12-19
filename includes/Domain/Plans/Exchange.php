<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Exercises and plays to a file and back: the exchange format that Online Basketball Coach and TC Portaal share, so a
 * coach takes his drills and playbook from one to the other (and to another site of the same app).
 *
 * One JSON file (format "basketball-coach-exchange", version 1): exercises with their texts, diagrams, videos and
 * pictures (embedded, base64), skills by name and age categories by code, the leerlijn classification when it was set
 * by hand (lrn: skill codes and phase per age); plays with their steps (diagram, text, svg),
 * skills by name and the exercises they use (by reference in the file); optionally wiki pages (title, parent by
 * reference, tags, HTML body with pictures as src="file:KEY"). Ids never travel: on import skills match on
 * name, age categories on code, and what is not there is left out (and reported).
 *
 * Keep this class the same in both plugins (only namespaces, text domain and the rules in exportable() differ).
 */
final class Exchange {

	public const FORMAT      = 'basketball-coach-exchange';
	public const VERSION     = 1;
	private const MAX_EX     = 500;
	private const MAX_PLAYS  = 200;
	private const MAX_WIKI   = 200;
	private const IMAGE_MIME = [ 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp' ];

	private const TEXT = [ 'goal', 'description', 'variation', 'question', 'coaching', 'effect' ];

	public function __construct( private Context $ctx ) {}

	/* ---------- helpers that differ per plugin ---------- */

	private static function app(): array {
		return [ 'name' => 'online-basketball-coach', 'version' => OBC_VERSION ];
	}

	/**
	 * May this exercise go into a file? Your own workspace's exercises; for the site administrator everything he sees.
	 * Exercises of the central bank and of other coaches only as part of an exported play that uses them.
	 */
	private function exportable( array $r, bool $for_play ): bool {
		return (int) $r['club_id'] === (int) $this->ctx->club || ExerciseService::site_admin( $this->ctx ) || $for_play;
	}

	/** Skill title as it is known on this site (a Dutch title of the shared library also finds its translation). */
	private static function skill_key( string $t ): string {
		$k = mb_strtolower( trim( $t ) );
		return class_exists( ContentI18n::class ) ? mb_strtolower( ContentI18n::title_ci( $t ) ) : $k;
	}

	/* ---------- reading rows ---------- */

	/** Rows by id from a table, any workspace (visibility is checked by the caller). */
	private static function rows( string $table, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return [];
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . Db::table( $table ) . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) ?: []; // phpcs:ignore
		return array_column( $rows, null, 'id' );
	}

	private function can_read_team( int $tid ): bool {
		$t = $this->ctx->repo( 'teams' )->find( $tid );
		return $t && ( $this->ctx->can( 'document.write' ) || ( $this->ctx->user && in_array( $tid, Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ), true ) ) );
	}

	private function can_edit_team( int $tid ): bool {
		return $this->ctx->user && $this->ctx->repo( 'teams' )->find( $tid ) && in_array( $tid, Policy::trainer_teams( (int) $this->ctx->user, (int) $this->ctx->club ), true );
	}

	/* ---------- export ---------- */

	/**
	 * POST exchange/export {exercise_ids?: [...], team_id?, play_ids?: [...]}: the file. Plays come from one team (all of
	 * them, or the chosen ones) and bring the exercises they use.
	 */
	public function export( array $in ): array {
		$visible = array_flip( ExerciseService::visible_ids( $this->ctx ) );
		$plays   = [];
		$tid     = Input::int( $in, 'team_id' );
		if ( $tid ) {
			if ( ! $this->can_read_team( $tid ) ) {
				throw ApiException::not_found();
			}
			$want = SkillLibrary::ids( $in['play_ids'] ?? [] );
			foreach ( $this->ctx->repo( 'plays' )->all( [ 'team_id' => $tid ], [ 'orderby' => 'sort' ] ) as $p ) {
				if ( ! $want || in_array( (int) $p['id'], $want, true ) ) {
					$plays[] = $p;
				}
			}
		}
		$ex_ids  = array_slice( SkillLibrary::ids( $in['exercise_ids'] ?? [] ), 0, self::MAX_EX );
		$by_play = [];
		foreach ( $plays as $p ) {
			foreach ( SkillLibrary::ids( $p['exercise_ids'] ) as $id ) {
				$by_play[ $id ] = true;
			}
		}
		$rows      = self::rows( 'exercises', array_merge( $ex_ids, array_keys( $by_play ) ) );
		$exercises = [];
		$files     = [];
		$ref       = [];
		$skipped   = 0;
		foreach ( array_merge( $ex_ids, array_keys( $by_play ) ) as $id ) {
			$r = $rows[ $id ] ?? null;
			if ( ! $r || isset( $ref[ $id ] ) || ! isset( $visible[ $id ] ) || ! $this->exportable( $r, isset( $by_play[ $id ] ) ) ) {
				$skipped += ( $r && ! isset( $ref[ $id ] ) ) ? 1 : 0;
				continue;
			}
			$ref[ $id ]  = 'e' . ( count( $ref ) + 1 );
			$exercises[] = $this->exercise_out( $r, $ref[ $id ], $files );
		}
		$out_plays = [];
		$skills    = self::rows( 'skill_library', array_merge( [], ...array_map( static fn( $p ) => SkillLibrary::ids( $p['skill_ids'] ), $plays ) ) );
		foreach ( $plays as $p ) {
			$steps = json_decode( (string) $p['steps'], true );
			$out_plays[] = [
				'title'     => (string) $p['title'],
				'call_name' => (string) $p['call_name'],
				'category'  => (string) $p['category'],
				'against'   => (string) $p['against'],
				'steps'     => array_values( array_map( static fn( $s ) => [ 'title' => (string) ( $s['title'] ?? '' ), 'text' => (string) ( $s['text'] ?? '' ), 'diagram' => is_array( $s['diagram'] ?? null ) ? $s['diagram'] : null, 'svg' => (string) ( $s['svg'] ?? '' ) ], array_filter( is_array( $steps ) ? $steps : [], 'is_array' ) ) ),
				'skills'    => array_values( array_filter( array_map( static fn( $id ) => $skills[ $id ]['title'] ?? null, SkillLibrary::ids( $p['skill_ids'] ) ) ) ),
				'exercises' => array_values( array_filter( array_map( static fn( $id ) => $ref[ $id ] ?? null, SkillLibrary::ids( $p['exercise_ids'] ) ) ) ),
			];
		}
		if ( ! $exercises && ! $out_plays ) {
			throw ApiException::invalid( 'nothing', __( 'Er is niets om te exporteren: kies eigen oefeningen of een team met plays.', 'online-basketball-coach' ) );
		}
		AuditLogger::log( $this->ctx->club, 'exchange.exported', 'club', (int) $this->ctx->club, [ 'exercises' => count( $exercises ), 'plays' => count( $out_plays ) ] );
		$name = $tid && ( $t = $this->ctx->repo( 'teams' )->find( $tid ) ) ? 'playbook-' . sanitize_title( $t['name'] ) : 'oefeningen';
		return [
			'filename' => $name . '-' . gmdate( 'Y-m-d' ) . '.json',
			'skipped'  => $skipped,
			'document' => [
				'format'      => self::FORMAT,
				'version'     => self::VERSION,
				'app'         => self::app(),
				'language'    => get_locale(),
				'exported_at' => gmdate( 'c' ),
				'exercises'   => $exercises,
				'plays'       => $out_plays,
				'files'       => (object) $files,
			],
		];
	}

	private function exercise_out( array $r, string $ref, array &$files ): array {
		$skills = self::rows( 'skill_library', SkillLibrary::ids( $r['skill_ids'] ) );
		$cats   = self::rows( 'categories', SkillLibrary::ids( $r['category_ids'] ) );
		$media  = [];
		foreach ( SkillMedia::decode( $r['media'] ) as $m ) {
			if ( 'video' === $m['k'] ) {
				$media[] = [ 'k' => 'video', 'url' => (string) $m['url'] ];
				continue;
			}
			$path = AttachmentStore::path( (int) $r['club_id'], $m );
			if ( ! $path || ! is_readable( $path ) || filesize( $path ) > AttachmentStore::MAX_BYTES ) {
				continue;
			}
			$key           = 'f' . ( count( $files ) + 1 );
			$files[ $key ] = [ 'mime' => (string) ( $m['mime'] ?? 'image/jpeg' ), 'data' => base64_encode( (string) file_get_contents( $path ) ) ]; // phpcs:ignore
			$media[]       = [ 'k' => 'image', 'file' => $key ] + ( isset( $m['d'] ) ? [ 'd' => $m['d'] ] : [] );
		}
		$diagrams = json_decode( (string) $r['diagrams'], true );
		$out      = [
			'ref'         => $ref,
			'title'       => (string) $r['title'],
			'tags'        => array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $r['tags'] ?? '' ) ) ) ) ),
			'phase'       => (string) $r['phase'],
			'min_players' => null !== $r['min_players'] ? (int) $r['min_players'] : null,
			'intensity'   => null !== $r['intensity'] ? (int) $r['intensity'] : null,
			'card'        => ExerciseService::card_out( $r['card'] ?? null ),
			'skills'      => array_values( array_filter( array_map( static fn( $id ) => $skills[ $id ]['title'] ?? null, SkillLibrary::ids( $r['skill_ids'] ) ) ) ),
			'categories'  => array_values( array_filter( array_map( static fn( $id ) => $cats[ $id ]['code'] ?? null, SkillLibrary::ids( $r['category_ids'] ) ) ) ),
			'diagrams'    => is_array( $diagrams ) ? array_values( array_filter( $diagrams, 'is_array' ) ) : [],
			'media'       => $media,
		];
		foreach ( self::TEXT as $k ) {
			$out[ $k ] = (string) ( $r[ $k ] ?? '' );
		}
		// The leerlijn classification travels only when it was set by hand: an automatic one is made again on import.
		if ( 'manual' === ( $r['lrn_mode'] ?? '' ) ) {
			$out['lrn'] = [ 'skills' => \OBC\Domain\Leerlijn\Classifier::skill_codes( $r['lrn_skills'] ?? '' ), 'ages' => (object) \OBC\Domain\Leerlijn\Classifier::ages_in( $r['lrn_ages'] ?? '' ) ];
		}
		return $out;
	}

	/* ---------- import ---------- */

	/** The file, checked: the format, and lists of the right shape. */
	private static function document( $doc ): array {
		if ( is_string( $doc ) ) {
			$doc = json_decode( $doc, true );
		}
		if ( ! is_array( $doc ) || self::FORMAT !== ( $doc['format'] ?? '' ) ) {
			throw ApiException::invalid( 'format', __( 'Dit is geen exportbestand van oefeningen of plays.', 'online-basketball-coach' ) );
		}
		if ( (int) ( $doc['version'] ?? 0 ) > self::VERSION ) {
			throw ApiException::invalid( 'version', __( 'Dit bestand is gemaakt met een nieuwere versie. Werk de plugin bij en probeer het opnieuw.', 'online-basketball-coach' ) );
		}
		$ex    = array_values( array_filter( is_array( $doc['exercises'] ?? null ) ? $doc['exercises'] : [], 'is_array' ) );
		$plays = array_values( array_filter( is_array( $doc['plays'] ?? null ) ? $doc['plays'] : [], 'is_array' ) );
		if ( count( $ex ) > self::MAX_EX || count( $plays ) > self::MAX_PLAYS ) {
			/* translators: 1: maximum exercises, 2: maximum plays */
			throw ApiException::invalid( 'too_many', sprintf( __( 'Een bestand mag hoogstens %1$d oefeningen en %2$d plays bevatten.', 'online-basketball-coach' ), self::MAX_EX, self::MAX_PLAYS ) );
		}
		$wiki = array_values( array_filter( is_array( $doc['wiki'] ?? null ) ? $doc['wiki'] : [], 'is_array' ) );
		if ( count( $wiki ) > self::MAX_WIKI ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many', sprintf( __( 'Een bestand mag hoogstens %d wikipagina\'s bevatten.', 'online-basketball-coach' ), self::MAX_WIKI ) );
		}
		return [ 'exercises' => $ex, 'plays' => $plays, 'wiki' => $wiki, 'files' => is_array( $doc['files'] ?? null ) ? $doc['files'] : [], 'app' => (string) ( $doc['app']['name'] ?? '' ) ];
	}

	/**
	 * POST exchange/import {document, team_id?, dry_run?}: exercises into your own exercises, plays into a team you
	 * train (status New). An exercise you already see under the same name is not added again: plays use that one.
	 * With dry_run only the summary (what would be added, what is already there, which skills are unknown).
	 */
	public function import( array $in ): array {
		@set_time_limit( 300 ); // phpcs:ignore
		$doc = self::document( $in['document'] ?? null );
		$dry = ! empty( $in['dry_run'] );
		if ( $doc['exercises'] && ! ExerciseService::may_create( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
		$tid = Input::int( $in, 'team_id' );
		if ( $doc['plays'] && ! $dry ) {
			if ( ! $tid ) {
				throw ApiException::invalid( 'team', __( 'Kies het team waar de plays bij komen.', 'online-basketball-coach' ), [ 'field' => 'team_id' ] );
			}
			if ( ! $this->can_edit_team( $tid ) ) {
				throw ApiException::forbidden();
			}
		}
		// What this workspace has: skills by name, age categories by code, exercises by name.
		$skills = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
			$skills[ mb_strtolower( trim( (string) $s['title'] ) ) ] ??= (int) $s['id'];
			$skills[ self::skill_key( (string) $s['title'] ) ]       ??= (int) $s['id'];
		}
		// Leerlijn code => library skills that cover it: links an exercise whose skill names this library does not
		// have (another language, the Masterplan on a site without it) through the leerlijn codes it carries.
		// Without an exact code, a skill of the same learning goal (at most three).
		$by_code = [];
		$by_goal = [];
		$goal_of = \OBC\Domain\Leerlijn\Classifier::goal_of_codes();
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
			foreach ( \OBC\Domain\Leerlijn\Classifier::codes_of_title( (string) $s['title'] ) as $c ) {
				$by_code[ $c ][] = (int) $s['id'];
				if ( isset( $goal_of[ $c ] ) ) {
					$by_goal[ $goal_of[ $c ] ][ (int) $s['id'] ] = true;
				}
			}
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$cats[ strtoupper( trim( (string) $c['code'] ) ) ] = (int) $c['id'];
		}
		$have = [];
		// own_only (the startpakket into the central bank): only this workspace's exercises count as already there.
		foreach ( self::rows( 'exercises', ExerciseService::visible_ids( $this->ctx ) ) as $r ) {
			if ( ! empty( $in['own_only'] ) && (int) $r['club_id'] !== (int) $this->ctx->club ) {
				continue;
			}
			$have[ self::norm( (string) $r['title'] ) ] ??= (int) $r['id'];
		}
		$unknown = [];
		// A name this library does not have can still find its Masterplan twin or the technique it is part of.
		$fallback = SkillLibrary::fallbacks( $this->ctx );
		$skill   = static function ( array $titles, ?bool &$miss = null ) use ( $skills, $fallback, &$unknown ): array {
			$ids  = [];
			$miss = false;
			foreach ( $titles as $t ) {
				if ( ! is_string( $t ) || '' === trim( $t ) ) {
					continue;
				}
				$id = $skills[ mb_strtolower( trim( $t ) ) ] ?? $skills[ self::skill_key( $t ) ] ?? 0;
				foreach ( $id ? [] : ( $fallback[ mb_strtolower( trim( $t ) ) ] ?? [] ) as $alt ) {
					if ( isset( $skills[ $alt ] ) ) {
						$id = $skills[ $alt ];
						break;
					}
				}
				if ( $id ) {
					$ids[] = $id;
				} else {
					$unknown[ trim( $t ) ] = true;
					$miss                  = true;
				}
			}
			return array_values( array_unique( $ids ) );
		};
		$service = new ExerciseService( $this->ctx );
		$ref     = [];
		$added   = 0;
		$existed  = 0;
		$by_codes = 0;
		$errors   = [];
		foreach ( $doc['exercises'] as $e ) {
			// The preferred terms of the woordenboek (Dish-pass, finishen), also in names of skills; not in links and files.
			$e     = array_merge( $e, Terms::apply_all( array_diff_key( (array) $e, [ 'media' => 1, 'ref' => 1 ] ) ) );
			$title = trim( (string) ( $e['title'] ?? '' ) );
			$key   = self::norm( $title );
			if ( '' === $title ) {
				continue;
			}
			if ( isset( $have[ $key ] ) ) {
				$ref[ (string) ( $e['ref'] ?? '' ) ] = $have[ $key ];
				++$existed;
				$skill( (array) ( $e['skills'] ?? [] ) );
				continue;
			}
			$miss = false;
			$sids = $skill( (array) ( $e['skills'] ?? [] ), $miss );
			if ( $miss || ! $sids ) {
				$more  = [];
				$codes = array_map( 'strval', (array) ( $e['lrn']['skills'] ?? [] ) );
				foreach ( $codes as $c ) {
					foreach ( $by_code[ $c ] ?? [] as $id ) {
						$more[] = $id;
					}
				}
				if ( ! $more && ! $sids ) {
					$score = [];
					foreach ( $codes as $c ) {
						foreach ( array_keys( $by_goal[ $goal_of[ $c ] ?? '' ] ?? [] ) as $id ) {
							$score[ $id ] = ( $score[ $id ] ?? 0 ) + 1;
						}
					}
					arsort( $score );
					$more = array_slice( array_keys( $score ), 0, 3 );
				}
				$more = array_values( array_diff( array_unique( $more ), $sids ) );
				if ( $more ) {
					$sids = array_merge( $sids, $more );
					++$by_codes;
				}
			}
			if ( $dry ) {
				$have[ $key ] = -1;
				++$added;
				continue;
			}
			$images = [];
			try {
				$videos = [];
				foreach ( (array) ( $e['media'] ?? [] ) as $m ) {
					if ( ! is_array( $m ) ) {
						continue;
					}
					if ( 'video' === ( $m['k'] ?? '' ) && ! empty( $m['url'] ) ) {
						$videos[] = (string) $m['url'];
					} elseif ( 'image' === ( $m['k'] ?? '' ) && count( $images ) + count( $videos ) < SkillMedia::MAX ) {
						$img = $this->image( $doc['files'][ (string) ( $m['file'] ?? '' ) ] ?? null );
						if ( $img ) {
							if ( is_array( $m['d'] ?? null ) ) {
								$img['d'] = ExerciseService::diagram( $m['d'] );
							}
							$images[] = $img;
						}
					}
				}
				$fields = [
					'title'        => mb_substr( $title, 0, 160 ),
					'tags'         => array_slice( array_map( 'strval', (array) ( $e['tags'] ?? [] ) ), 0, 30 ),
					'phase'        => (string) ( $e['phase'] ?? 'all' ),
					'skill_ids'    => $sids,
					'category_ids' => array_values( array_filter( array_map( static fn( $c ) => $cats[ strtoupper( trim( (string) $c ) ) ] ?? 0, (array) ( $e['categories'] ?? [] ) ) ) ),
					'min_players'  => $e['min_players'] ?? null,
					'intensity'    => $e['intensity'] ?? null,
					'card'         => is_array( $e['card'] ?? null ) ? $e['card'] : null,
					'videos'       => array_slice( $videos, 0, SkillMedia::MAX - count( $images ) ),
					'diagrams'     => array_slice( array_values( array_filter( (array) ( $e['diagrams'] ?? [] ), 'is_array' ) ), 0, ExerciseService::MAX_DIAGRAMS ),
				];
				foreach ( self::TEXT as $k ) {
					$fields[ $k ] = (string) ( $e[ $k ] ?? '' );
				}
				$fields = self::lenient( $fields );
				if ( is_array( $e['lrn'] ?? null ) ) {
					$fields['lrn'] = [ 'skills' => array_map( 'strval', (array) ( $e['lrn']['skills'] ?? [] ) ), 'ages' => (array) ( $e['lrn']['ages'] ?? [] ) ];
				}
				$id     = $service->import_one( $fields, $images );
				$ref[ (string) ( $e['ref'] ?? '' ) ] = $id;
				$have[ $key ] = $id;
				++$added;
			} catch ( ApiException $x ) {
				foreach ( $images as $m ) {
					AttachmentStore::remove( (int) $this->ctx->club, [ 'kind' => 'file', 'path' => $m['path'] ] );
				}
				$errors[] = $title . ': ' . $x->getMessage();
			}
		}
		$plays_added = 0;
		if ( $doc['plays'] && ! $dry ) {
			$pb = new PlaybookService( $this->ctx );
			foreach ( $doc['plays'] as $p ) {
				$title = trim( (string) ( $p['title'] ?? '' ) );
				if ( '' === $title ) {
					continue;
				}
				try {
					$pb->save(
						null,
						[
							'team_id'      => $tid,
							'title'        => mb_substr( $title, 0, 160 ),
							'call_name'    => (string) ( $p['call_name'] ?? '' ),
							'category'     => (string) ( $p['category'] ?? 'attack' ),
							'against'      => (string) ( $p['against'] ?? 'man' ),
							'status'       => 'new',
							'steps'        => array_slice( array_values( array_filter( (array) ( $p['steps'] ?? [] ), 'is_array' ) ), 0, PlaybookService::MAX_STEPS ),
							'skill_ids'    => $skill( (array) ( $p['skills'] ?? [] ) ),
							'exercise_ids' => array_values( array_filter( array_map( static fn( $r ) => $ref[ (string) $r ] ?? 0, (array) ( $p['exercises'] ?? [] ) ), static fn( $id ) => $id > 0 ) ),
						]
					);
					++$plays_added;
				} catch ( ApiException $x ) {
					$errors[] = $title . ': ' . $x->getMessage();
				}
			}
		} elseif ( $dry ) {
			foreach ( $doc['plays'] as $p ) {
				$skill( (array) ( $p['skills'] ?? [] ) );
			}
		}
		// Wiki pages (optional in the file): into the wiki of this workspace, pictures into its private folder.
		$wiki_added = 0;
		$wiki_exist = 0;
		if ( $doc['wiki'] ) {
			$wiki = new \OBC\Domain\Wiki\WikiService( $this->ctx );
			if ( $wiki->can_write() ) {
				[ $wiki_added, $wiki_exist ] = $wiki->import_pages(
					$doc['wiki'],
					$doc['files'],
					$dry,
					function ( $file ) {
						$img = $this->image( $file );
						if ( $img && ! in_array( $img['mime'], [ 'image/png', 'image/jpeg' ], true ) ) {
							AttachmentStore::remove( (int) $this->ctx->club, [ 'kind' => 'file', 'path' => $img['path'] ] );
							return null;
						}
						return $img;
					}
				);
			} else {
				$errors[] = __( 'Je kunt geen wikipagina\'s toevoegen in deze omgeving.', 'online-basketball-coach' );
			}
		}
		if ( ! $dry ) {
			AuditLogger::log( $this->ctx->club, 'exchange.imported', 'club', (int) $this->ctx->club, [ 'exercises' => $added, 'plays' => $plays_added, 'wiki' => $wiki_added, 'from' => $doc['app'] ] );
		}
		return [
			'dry_run'          => $dry,
			'exercises'        => count( $doc['exercises'] ),
			'plays'            => count( $doc['plays'] ),
			'exercises_added'  => $added,
			'exercises_exist'  => $existed,
			'plays_added'      => $dry ? count( $doc['plays'] ) : $plays_added,
			'wiki'             => count( $doc['wiki'] ),
			'wiki_added'       => $wiki_added,
			'wiki_exist'       => $wiki_exist,
			'unknown_skills'   => array_slice( array_keys( $unknown ), 0, 50 ),
			'linked_by_code'   => $by_codes,
			'errors'           => array_slice( $errors, 0, 50 ),
			'from'             => $doc['app'],
		];
	}

	/** Values another app may have put in a form this one refuses: out of range numbers and unknown phases are left out. */
	private static function lenient( array $f ): array {
		foreach ( [ 'min_players' => ExerciseService::MAX_PLAYERS, 'intensity' => 10 ] as $k => $max ) {
			$v = $f[ $k ];
			if ( ! is_numeric( $v ) || (int) $v < 1 || (int) $v > $max ) {
				$f[ $k ] = null;
			} else {
				$f[ $k ] = (int) $v;
			}
		}
		if ( ! in_array( $f['phase'], ExerciseService::PHASES, true ) ) {
			$f['phase'] = 'all';
		}
		$f['videos'] = array_values( array_filter( $f['videos'], static fn( $u ) => (bool) preg_match( '#^https://[^\s/]+\.[^\s/]+\S*$#i', $u ) ) );
		return $f;
	}

	/** An embedded picture into this workspace's private folder; null when it is not a usable image. */
	private function image( $file ): ?array {
		if ( ! is_array( $file ) || ! is_string( $file['data'] ?? null ) || strlen( $file['data'] ) > AttachmentStore::MAX_BYTES * 1.4 ) {
			return null;
		}
		$bin = base64_decode( $file['data'], true );
		if ( false === $bin || '' === $bin || strlen( $bin ) > AttachmentStore::MAX_BYTES ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'exchange-img' );
		file_put_contents( $tmp, $bin ); // phpcs:ignore
		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : null;
		if ( ! isset( self::IMAGE_MIME[ $mime ] ) ) {
			@unlink( $tmp ); // phpcs:ignore
			return null;
		}
		return [ 'k' => 'image', 'path' => AttachmentStore::store_local( (int) $this->ctx->club, $tmp, self::IMAGE_MIME[ $mime ] ), 'mime' => $mime ];
	}

	private static function norm( string $s ): string {
		return mb_strtolower( trim( preg_replace( '/\s+/u', ' ', $s ) ) );
	}
}
