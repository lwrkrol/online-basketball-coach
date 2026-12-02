<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/** The published leerlijn for the app: themes, goals with their phase per age, the skills behind them, coach language. */
final class LeerlijnService {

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
			'version'    => [ 'id' => $cur['id'], 'label' => $cur['label'] ],
			'ages'       => $d['ages'],
			'themes'     => $d['themes'],
			'goals'      => $d['goals'],
			'skills'     => array_map( static fn( $s ) => [ 'code' => $s['code'], 'name' => $s['name'], 'cat' => $s['cat'], 'goal' => $s['goal'], 'pr' => $s['pr'], 'ages' => $s['ages'] ], $d['skills'] ),
			'principles' => $d['principles'],
			'cross'      => $d['cross'],
			'teams'      => $teams,
			'can_classify' => \OBC\Domain\Plans\ExerciseService::may_create( $ctx ),
		];
	}
}
