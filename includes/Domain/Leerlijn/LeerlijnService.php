<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/** The published leerlijn for the app: themes, goals with their phase per age, the skills behind them, coach language. */
final class LeerlijnService {

	/**
	 * POST leerlijn/suggest {skill_ids, category_ids}: the automatic proposal for an exercise with these skills and ages,
	 * as the editor shows it while you choose (the same rule as on save). {skills: [codes], ages: {age: phase}}.
	 */
	public static function suggest( Context $ctx, array $in ): array {
		if ( ! Leerlijn::current() ) {
			throw ApiException::not_found();
		}
		$ids  = static fn( $v ) => implode( ',', array_filter( array_map( 'intval', is_array( $v ) ? $v : [] ) ) );
		$mine = static fn( string $table, string $csv ) => implode( ',', array_filter( explode( ',', $csv ), static fn( $id ) => '' !== $id && $ctx->repo( $table )->find( (int) $id ) ) );
		[ $codes, $ages ] = Classifier::suggest(
			[
				'skill_ids'    => $mine( 'skill_library', $ids( $in['skill_ids'] ?? [] ) ),
				'category_ids' => $mine( 'categories', $ids( $in['category_ids'] ?? [] ) ),
			]
		);
		return [ 'skills' => array_values( $codes ), 'ages' => (object) $ages ];
	}

	public static function data( Context $ctx ): array {
		$cur = Leerlijn::current();
		if ( ! $cur || ! \OBC\Domain\Plans\ContentI18n::nbb() ) {
			throw ApiException::not_found();
		}
		$d = $cur['data'];
		// The teams this coach trains, with the age of the leerlijn, to start with the right age.
		$teams  = [];
		$season = \OBC\Domain\Core\SeasonService::current( $ctx );
		foreach ( $season ? $ctx->repo( 'teams' )->all( [ 'season_id' => (int) $season['id'] ] ) : [] as $t ) {
			$c   = $t['category_id'] ? $ctx->repo( 'categories' )->find( (int) $t['category_id'] ) : null;
			$age = $c ? \OBC\Domain\Plans\SeasonPlanService::lrn_age( (string) $c['code'] ) : null;
			if ( $age && 'archived' !== ( $t['status'] ?? '' ) ) {
				$teams[] = [ 'id' => (int) $t['id'], 'name' => $t['name'], 'age' => $age ];
			}
		}
		return [
			'version'    => [ 'id' => $cur['id'], 'label' => $cur['label'], 'published_at' => $cur['published_at'] ?? null ],
			'ages'       => $d['ages'],
			'themes'     => $d['themes'],
			'goals'      => $d['goals'],
			'skills'     => array_map( static fn( $s ) => self::skill_out( $ctx, $s ), $d['skills'] ),
			'principles' => $d['principles'],
			'cross'      => $d['cross'],
			'teams'      => $teams,
			'can_classify' => \OBC\Domain\Plans\ExerciseService::may_create( $ctx ),
			// The site administrator edits the explanation, images and videos of a skill here.
			'can_edit'   => \OBC\Infrastructure\Authorization\Policy::is_platform_admin( (int) get_current_user_id() ),
		];
	}

	/** A skill for the app, with its explanation and its images and videos. */
	public static function skill_out( ?Context $ctx, array $s ): array {
		return [ 'code' => $s['code'], 'name' => $s['name'], 'cat' => $s['cat'], 'goal' => $s['goal'], 'pr' => $s['pr'], 'kern' => (string) ( $s['kern'] ?? '' ), 'basis' => ! empty( $s['basis'] ), 'ages' => $s['ages'], 'desc' => (string) ( $s['desc'] ?? '' ), 'teach' => (string) ( $s['teach'] ?? '' ), 'media' => SkillEditor::present( $ctx, $s ) ];
	}
}
