<?php
namespace OBC\Api\V1;

use OBC\Domain\Core\ClubService;
use OBC\Domain\Core\SeasonService;
use OBC\Domain\Core\TeamService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\RequestContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * REST API v1 — /wp-json/obc/v1/ (overgenomen uit TC Manager).
 * Authentication (cookie + nonce) is not authorization: every route checks workspace membership in
 * permission_callback and every handler checks capability + object scope via the domain services.
 * club_id is never trusted from the body; it comes from the route and is verified against the session.
 */
final class Router {

	public const NS = 'obc/v1';

	public static function register(): void {
		add_filter( 'rest_post_dispatch', [ self::class, 'shape_errors' ], 10, 3 );

		$q = static fn( WP_REST_Request $r ) => $r->get_query_params();
		$b = static fn( WP_REST_Request $r ) => self::body( $r );

		self::user_route( '/me', 'GET', static fn() => ClubService::me( get_current_user_id() ) );
		self::user_route( '/me', 'PATCH', static fn( $r ) => ClubService::update_me( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/me/club', 'POST', static fn( $r ) => ClubService::set_current( get_current_user_id(), (int) ( self::body( $r )['club_id'] ?? 0 ) ) );
		// Editing the leerlijn (site administrator; checked in LeerlijnEditor and SkillEditor).
		$le = \OBC\Domain\Leerlijn\LeerlijnEditor::class;
		self::user_route( '/leerlijn/beheer', 'GET', static fn() => $le::view() );
		self::user_route( '/leerlijn/beheer/concept', 'POST', static fn() => $le::start() );
		self::user_route( '/leerlijn/beheer/concept', 'PUT', static fn( $r ) => $le::save( self::body( $r ) ) );
		self::user_route( '/leerlijn/beheer/concept', 'DELETE', static fn() => $le::discard() );
		self::user_route( '/leerlijn/beheer/publiceren', 'POST', static fn() => $le::publish() );
		self::user_route( '/leerlijn/beheer/export', 'GET', static fn() => $le::export() );
		self::user_route( '/leerlijn/beheer/versies/(?P<id>\d+)/terugzetten', 'POST', static fn( $r ) => $le::restore( (int) $r['id'] ) );
		self::user_route( '/leerlijn/beheer/uit-plugin', 'POST', static fn( $r ) => $le::from_plugin( self::body( $r ) ) );
		$ls = \OBC\Domain\Leerlijn\SkillEditor::class;
		self::user_route( '/leerlijn/beheer/coachkaart', 'GET', static fn() => \OBC\Domain\Leerlijn\CoachCard::view() );
		self::user_route( '/leerlijn/beheer/coachkaart', 'PUT', static fn( $r ) => \OBC\Domain\Leerlijn\CoachCard::save( self::body( $r ) ) );
		$lv = '/leerlijn/beheer/vaardigheden';
		$lk = '(?P<code>[A-Za-z0-9-]+)';
		self::user_route( $lv, 'GET', static fn() => $ls::overview() );
		self::user_route( "$lv/uit-bank", 'POST', static fn() => $ls::from_bank() );
		self::user_route( "$lv/$lk", 'PUT', static fn( $r ) => $ls::save( null, (string) $r['code'], self::body( $r ) ) );
		self::user_route( "$lv/$lk/media", 'POST', static fn( $r ) => $ls::add_media( null, (string) $r['code'], $r->get_file_params()['file'] ?? null, self::body( $r ) ) );
		self::user_route( "$lv/$lk/media/(?P<n>\d+)", 'GET', static fn( $r ) => $ls::admin_media( (string) $r['code'], (int) $r['n'] ) );
		self::user_route( "$lv/$lk/media/(?P<n>\d+)", 'PATCH', static fn( $r ) => $ls::move_media( null, (string) $r['code'], (int) $r['n'], self::body( $r ) ) );
		self::user_route( "$lv/$lk/media/(?P<n>\d+)", 'DELETE', static fn( $r ) => $ls::remove_media( null, (string) $r['code'], (int) $r['n'] ) );
		self::user_route( '/subscription', 'GET', static fn() => \OBC\Domain\Billing\Subscription::state( get_current_user_id() ) );
		self::user_route( '/subscription/pay', 'POST', static fn() => \OBC\Domain\Billing\Subscription::pay( get_current_user_id() ) );
		self::user_route( '/subscription/check', 'POST', static fn() => \OBC\Domain\Billing\Subscription::check( get_current_user_id() ) );
		self::user_route( '/subscription/cancel', 'POST', static fn() => \OBC\Domain\Billing\Subscription::cancel( get_current_user_id() ) );
		self::user_route( '/subscription/withdraw', 'POST', static fn( $r ) => \OBC\Domain\Billing\Subscription::withdraw( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/subscription/resume', 'POST', static fn() => \OBC\Domain\Billing\Subscription::resume( get_current_user_id() ) );
		register_rest_route( self::NS, '/mollie/webhook', [ 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => [ \OBC\Domain\Billing\Subscription::class, 'webhook' ] ] );
		self::user_route( '/account', 'GET', static fn() => \OBC\Domain\Core\AccountService::get( get_current_user_id() ) );
		self::user_route( '/account', 'PATCH', static fn( $r ) => \OBC\Domain\Core\AccountService::update( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/account/email', 'POST', static fn( $r ) => \OBC\Domain\Core\AccountService::change_email( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/account/email', 'DELETE', static fn() => \OBC\Domain\Core\AccountService::cancel_email( get_current_user_id() ) );
		self::user_route( '/account/password', 'POST', static fn( $r ) => \OBC\Domain\Core\AccountService::change_password( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/account/delete', 'POST', static fn( $r ) => \OBC\Domain\Core\AccountService::delete( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/help', 'GET', static fn() => \OBC\Domain\Help\HelpService::get( get_current_user_id() ) );
		self::user_route( '/help/guides', 'POST', static fn( $r ) => \OBC\Domain\Help\HelpService::save_post( get_current_user_id(), 'guide', null, self::body( $r ) ) );
		self::user_route( '/help/guides/(?P<id>\d+)', 'PATCH', static fn( $r ) => \OBC\Domain\Help\HelpService::save_post( get_current_user_id(), 'guide', (int) $r['id'], self::body( $r ) ) );
		self::user_route( '/help/guides/(?P<id>\d+)', 'DELETE', static fn( $r ) => \OBC\Domain\Help\HelpService::delete_post( get_current_user_id(), 'guide', (int) $r['id'] ) );
		self::user_route( '/help/faq', 'POST', static fn( $r ) => \OBC\Domain\Help\HelpService::save_post( get_current_user_id(), 'faq', null, self::body( $r ) ) );
		self::user_route( '/help/faq/(?P<id>\d+)', 'PATCH', static fn( $r ) => \OBC\Domain\Help\HelpService::save_post( get_current_user_id(), 'faq', (int) $r['id'], self::body( $r ) ) );
		self::user_route( '/help/faq/(?P<id>\d+)', 'DELETE', static fn( $r ) => \OBC\Domain\Help\HelpService::delete_post( get_current_user_id(), 'faq', (int) $r['id'] ) );
		self::user_route( '/help/order', 'POST', static fn( $r ) => \OBC\Domain\Help\HelpService::order( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/help/screens', 'PUT', static fn( $r ) => \OBC\Domain\Help\HelpService::save_screens( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/support', 'POST', static fn( $r ) => \OBC\Domain\Help\HelpService::send( get_current_user_id(), self::body( $r ) ) );
		self::user_route( '/clubs', 'GET', static fn() => [ 'items' => Policy::clubs_for( get_current_user_id() ) ] );
		self::user_route( '/clubs', 'POST', static fn( $r ) => self::created( ClubService::create_workspace( get_current_user_id(), self::body( $r ) ) ) );

		$c = '/clubs/(?P<club>\d+)';
		$i = '(?P<id>\d+)';

		self::route( "$c/dashboard", 'GET', static fn( $r, $x ) => ClubService::dashboard( $x ) );
		self::route( "$c/settings", 'GET', static fn( $r, $x ) => ClubService::settings( $x ) );
		self::route( "$c/settings", 'PATCH', static fn( $r, $x ) => ClubService::update_settings( $x, $b( $r ) ) );

		self::route( "$c/seasons", 'GET', static fn( $r, $x ) => ( new SeasonService( $x ) )->list() );
		self::route( "$c/seasons", 'POST', static fn( $r, $x ) => self::created( ( new SeasonService( $x ) )->create( $b( $r ) ) ) );
		self::route( "$c/seasons/$i", 'PATCH', static fn( $r, $x ) => ( new SeasonService( $x ) )->update( (int) $r['id'], $b( $r ) ) );

		$sp = static fn( $x ) => new \OBC\Domain\Plans\SeasonPlanService( $x );
		self::route( "$c/season-plan", 'GET', static fn( $r, $x ) => $sp( $x )->overview( $q( $r ) ) );
		self::route( "$c/season-plan/settings", 'PUT', static fn( $r, $x ) => $sp( $x )->update_settings( $b( $r ) ) );
		self::route( "$c/season-plan/items", 'POST', static fn( $r, $x ) => $sp( $x )->add_item( $b( $r ) ) );
		self::route( "$c/season-plan/items/$i", 'PATCH', static fn( $r, $x ) => $sp( $x )->move_item( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/items/$i", 'DELETE', static fn( $r, $x ) => $sp( $x )->remove_item( (int) $r['id'] ) );
		self::route( "$c/season-plan/basis", 'GET', static fn( $r, $x ) => $sp( $x )->basis_preview( $q( $r ) ) );
		self::route( "$c/season-plan/basis", 'POST', static fn( $r, $x ) => $sp( $x )->basis_apply( $b( $r ) ) );
		self::route( "$c/season-plan/goals", 'POST', static fn( $r, $x ) => $sp( $x )->add_goal( $b( $r ) ) );
		self::route( "$c/season-plan/goals/basis", 'POST', static fn( $r, $x ) => $sp( $x )->goals_basis( $b( $r ) ) );
		self::route( "$c/season-plan/goals/$i", 'PATCH', static fn( $r, $x ) => $sp( $x )->move_goal( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/goals/$i", 'DELETE', static fn( $r, $x ) => $sp( $x )->remove_goal( (int) $r['id'] ) );
		self::route( "$c/leerlijn", 'GET', static fn( $r, $x ) => \OBC\Domain\Leerlijn\LeerlijnService::data( $x ) );
		self::route( "$c/season-plan/copy", 'POST', static fn( $r, $x ) => $sp( $x )->copy( $b( $r ) ) );
		self::route( "$c/season-plan/trained", 'GET', static fn( $r, $x ) => $sp( $x )->trained( $q( $r ) ) );
		self::route( "$c/season-plan/trained/club", 'GET', static fn( $r, $x ) => $sp( $x )->trained_club( $q( $r ) ) );
		self::route( "$c/season-plan/weken", 'GET', static fn( $r, $x ) => $sp( $x )->week_plan( $q( $r ) ) );
		self::route( "$c/season-plan/weken/trainingen", 'GET', static fn( $r, $x ) => $sp( $x )->week_trainings( $q( $r ) ) );
		self::route( "$c/nbb", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->status() );
		self::route( "$c/nbb", 'PUT', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->set_club( $b( $r ) ) );
		self::route( "$c/nbb/verenigingen", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->search( $q( $r ) ) );
		self::route( "$c/nbb/teams", 'PUT', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->set_teams( $b( $r ) ) );
		self::route( "$c/nbb/bijwerken", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->refresh() );
		self::route( "$c/wedstrijden", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->list( $q( $r ) ) );
		self::route( "$c/wedstrijden/standen", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->standings() );
		self::route( "$c/wedstrijden/$i/nabespreking", 'PUT', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->review( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/wedstrijden/$i/plan", 'PUT', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->plan( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/wedstrijden/$i/bestanden", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->add_file( (int) $r['id'], $b( $r ), $r->get_file_params()['file'] ?? null ) );
		self::route( "$c/wedstrijden/$i/bestanden/(?P<n>\d+)", 'DELETE', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->remove_file( (int) $r['id'], (int) $r['n'] ) );
		self::route( "$c/wedstrijden/$i/bestanden/(?P<n>\d+)", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->file( (int) $r['id'], (int) $r['n'], ! empty( $r['inline'] ) ) );
		self::route( "$c/wedstrijden/team/$i", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Matches\MatchService( $x ) )->team( (int) $r['id'] ) );
		self::route( "$c/season-plan/team", 'GET', static fn( $r, $x ) => $sp( $x )->team( $q( $r ) ) );
		self::route( "$c/season-plan/team/$i/marks", 'POST', static fn( $r, $x ) => $sp( $x )->mark( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/team/$i/notes", 'PUT', static fn( $r, $x ) => $sp( $x )->note( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/team/$i/evaluation", 'PUT', static fn( $r, $x ) => $sp( $x )->set_evaluation( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/team/$i/herhaling", 'POST', static fn( $r, $x ) => $sp( $x )->repeat_next( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/team/$i/voorbeeldtraining", 'GET', static fn( $r, $x ) => $sp( $x )->example_training( (int) $r['id'], $q( $r ) ) );
		self::route( "$c/season-plan/team/$i/overdracht", 'GET', static fn( $r, $x ) => $sp( $x )->handover( (int) $r['id'] ) );
		self::route( "$c/season-plan/team/$i/overdracht", 'PUT', static fn( $r, $x ) => $sp( $x )->set_handover( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/season-plan/pdf", 'GET', static fn( $r, $x ) => $sp( $x )->pdf( $q( $r ) ) );
		self::route( "$c/season-plan/skills/$i", 'GET', static fn( $r, $x ) => $sp( $x )->skill( (int) $r['id'] ) );
		self::route( "$c/season-plan/skills/$i/media/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $sp( $x )->media( (int) $r['id'], (int) $r['n'] ) );

		$vw = static fn( $x ) => new \OBC\Domain\Videos\VideoService( $x );
		self::route( "$c/videos", 'GET', static fn( $r, $x ) => $vw( $x )->list( $q( $r ) ) );
		self::route( "$c/videos", 'POST', static fn( $r, $x ) => self::created( $vw( $x )->create( $b( $r ) ) ) );
		self::route( "$c/videos/zoek", 'GET', static fn( $r, $x ) => $vw( $x )->search( $q( $r ) ) );
		self::route( "$c/videos/$i/samenvatting", 'POST', static fn( $r, $x ) => $vw( $x )->summarize( (int) $r['id'] ) );
		self::route( "$c/videos/$i", 'GET', static fn( $r, $x ) => $vw( $x )->get( (int) $r['id'] ) );
		self::route( "$c/videos/$i", 'PATCH', static fn( $r, $x ) => $vw( $x )->update( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/videos/$i", 'DELETE', static fn( $r, $x ) => $vw( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/videos/$i/comments", 'POST', static fn( $r, $x ) => $vw( $x )->comment( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/videos/$i/comments/(?P<n>\d+)", 'DELETE', static fn( $r, $x ) => $vw( $x )->uncomment( (int) $r['id'], (int) $r['n'] ) );
		self::route( "$c/videos/$i/training", 'POST', static fn( $r, $x ) => $vw( $x )->to_training( (int) $r['id'], $b( $r ) ) );
		$wk = static fn( $x ) => new \OBC\Domain\Wiki\WikiService( $x );
		self::route( "$c/wiki", 'GET', static fn( $r, $x ) => $wk( $x )->tree() );
		self::route( "$c/wiki", 'POST', static fn( $r, $x ) => self::created( $wk( $x )->create( $b( $r ) ) ) );
		self::route( "$c/wiki/search", 'GET', static fn( $r, $x ) => $wk( $x )->search( $q( $r ) ) );
		self::route( "$c/wiki/pdf", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Wiki\WikiPdf( $x ) )->download( (int) ( $r['root'] ?? 0 ), ! empty( $r['html'] ), sanitize_text_field( (string) ( $r['tag'] ?? '' ) ) ) );
		self::route( "$c/wiki/$i", 'GET', static fn( $r, $x ) => $wk( $x )->get( (int) $r['id'] ) );
		self::route( "$c/wiki/$i", 'PATCH', static fn( $r, $x ) => $wk( $x )->update( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/wiki/$i", 'DELETE', static fn( $r, $x ) => $wk( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/wiki/$i/move", 'POST', static fn( $r, $x ) => $wk( $x )->move( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/wiki/$i/images", 'POST', static fn( $r, $x ) => $wk( $x )->add_image( (int) $r['id'], $r->get_file_params()['file'] ?? null ) );
		self::route( "$c/wiki/$i/images/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $wk( $x )->image( (int) $r['id'], (int) $r['n'] ) );

		$tm = static fn( $x ) => new TeamService( $x );
		self::route( "$c/categories", 'GET', static fn( $r, $x ) => $tm( $x )->categories() );
		self::route( "$c/categories", 'POST', static fn( $r, $x ) => self::created( $tm( $x )->create_category( $b( $r ) ) ) );
		self::route( "$c/categories/defaults", 'POST', static fn( $r, $x ) => $tm( $x )->defaults() );
		self::route( "$c/categories/$i", 'PATCH', static fn( $r, $x ) => $tm( $x )->update_category( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/categories/$i", 'DELETE', static fn( $r, $x ) => $tm( $x )->delete_category( (int) $r['id'] ) );
		self::route( "$c/locations", 'GET', static fn( $r, $x ) => $tm( $x )->locations() );
		self::route( "$c/locations", 'POST', static fn( $r, $x ) => self::created( $tm( $x )->create_location( $b( $r ) ) ) );
		self::route( "$c/locations/$i", 'PATCH', static fn( $r, $x ) => $tm( $x )->update_location( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/locations/$i", 'DELETE', static fn( $r, $x ) => $tm( $x )->delete_location( (int) $r['id'] ) );
		self::route( "$c/teams", 'GET', static fn( $r, $x ) => $tm( $x )->list( $q( $r ) ) );
		self::route( "$c/teams", 'POST', static fn( $r, $x ) => self::created( $tm( $x )->create( $b( $r ) ) ) );
		self::route( "$c/teams/$i", 'PATCH', static fn( $r, $x ) => $tm( $x )->update( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/teams/$i", 'DELETE', static fn( $r, $x ) => $tm( $x )->delete( (int) $r['id'] ) );

		$pl  = static fn( $x ) => new \OBC\Domain\Plans\PlanService( $x );
		$pli = static fn( $x ) => new \OBC\Domain\Plans\PlanImport( $x );
		self::route( "$c/plan", 'GET', static fn( $r, $x ) => $pl( $x )->overview() );
		self::route( "$c/plan", 'POST', static fn( $r, $x ) => self::created( $pl( $x )->create( $b( $r ) ) ) );
		self::route( "$c/plan/import", 'POST', static fn( $r, $x ) => $pli( $x )->preview( $r->get_file_params()['file'] ?? null ) );
		self::route( "$c/plan/import/apply", 'POST', static fn( $r, $x ) => self::created( $pli( $x )->apply( $b( $r ) ) ) );
		self::route( "$c/plan/skills/(?P<sid>\d+)/media/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $pl( $x )->media( (int) $r['sid'], (int) $r['n'] ) );
		self::route( "$c/plan/$i", 'GET', static fn( $r, $x ) => $pl( $x )->detail( (int) $r['id'] ) );
		self::route( "$c/plan/$i", 'PATCH', static fn( $r, $x ) => $pl( $x )->update( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/plan/$i", 'DELETE', static fn( $r, $x ) => $pl( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/plan/$i/adopt", 'POST', static fn( $r, $x ) => $pl( $x )->adopt( (int) $r['id'] ) );
		self::route( "$c/plan/$i/ack", 'POST', static fn( $r, $x ) => $pl( $x )->acknowledge( (int) $r['id'] ) );
		self::route( "$c/plan/$i/pdf", 'GET', static fn( $r, $x ) => $pli( $x )->pdf( (int) $r['id'] ) );
		self::route( "$c/plan/$i/chapters", 'POST', static fn( $r, $x ) => $pl( $x )->add_chapter( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/plan/$i/chapters/(?P<cid>\d+)", 'PATCH', static fn( $r, $x ) => $pl( $x )->update_chapter( (int) $r['id'], (int) $r['cid'], $b( $r ) ) );
		self::route( "$c/plan/$i/chapters/(?P<cid>\d+)", 'DELETE', static fn( $r, $x ) => $pl( $x )->remove_chapter( (int) $r['id'], (int) $r['cid'] ) );
		self::route( "$c/plan/$i/skills", 'POST', static fn( $r, $x ) => $pl( $x )->add_skill( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)", 'PATCH', static fn( $r, $x ) => $pl( $x )->update_skill( (int) $r['id'], (int) $r['sid'], $b( $r ) ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)", 'DELETE', static fn( $r, $x ) => $pl( $x )->remove_skill( (int) $r['id'], (int) $r['sid'] ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)/repeat", 'POST', static fn( $r, $x ) => $pl( $x )->repeat_skill( (int) $r['id'], (int) $r['sid'], $b( $r ) ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)/media", 'POST', static fn( $r, $x ) => $pl( $x )->add_media( (int) $r['id'], (int) $r['sid'], $r->get_file_params()['file'] ?? null, $b( $r ) ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)/media/(?P<n>\d+)", 'PATCH', static fn( $r, $x ) => $pl( $x )->move_media( (int) $r['id'], (int) $r['sid'], (int) $r['n'], $b( $r ) ) );
		self::route( "$c/plan/$i/skills/(?P<sid>\d+)/media/(?P<n>\d+)", 'DELETE', static fn( $r, $x ) => $pl( $x )->remove_media( (int) $r['id'], (int) $r['sid'], (int) $r['n'] ) );
		self::route( "$c/plan-skill-types", 'POST', static fn( $r, $x ) => $pl( $x )->save_type( null, $b( $r ) ) );
		self::route( "$c/plan-skill-types/$i", 'PATCH', static fn( $r, $x ) => $pl( $x )->save_type( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/plan-skill-types/$i", 'DELETE', static fn( $r, $x ) => $pl( $x )->delete_type( (int) $r['id'] ) );
		$sl = static fn( $x ) => new \OBC\Domain\Plans\SkillLibrary( $x );
		self::route( "$c/plan/$i/cells", 'POST', static fn( $r, $x ) => $pl( $x )->cell( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/skills", 'GET', static fn( $r, $x ) => $sl( $x )->list() );
		self::route( "$c/skills", 'POST', static fn( $r, $x ) => self::created( $sl( $x )->save( null, $b( $r ) ) ) );
		self::route( "$c/skills/$i", 'PATCH', static fn( $r, $x ) => $sl( $x )->save( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/skills/$i", 'DELETE', static fn( $r, $x ) => $sl( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/skills/$i/media", 'POST', static fn( $r, $x ) => $sl( $x )->add_media( (int) $r['id'], $r->get_file_params()['file'] ?? null, $b( $r ) ) );
		self::route( "$c/skills/$i/media/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $sl( $x )->media( (int) $r['id'], (int) $r['n'] ) );
		self::route( "$c/skills/$i/media/(?P<n>\d+)", 'PATCH', static fn( $r, $x ) => $sl( $x )->move_media( (int) $r['id'], (int) $r['n'], $b( $r ) ) );
		self::route( "$c/skills/$i/media/(?P<n>\d+)", 'DELETE', static fn( $r, $x ) => $sl( $x )->remove_media( (int) $r['id'], (int) $r['n'] ) );
		self::route( "$c/skills/template", 'POST', static fn( $r, $x ) => $sl( $x )->add_template_skills( $b( $r ) ) );
		self::route( "$c/skills/template", 'GET', static fn( $r, $x ) => $sl( $x )->template_preview( $r->get_query_params() ) );
		self::route( "$c/skills/delete", 'POST', static fn( $r, $x ) => $sl( $x )->delete_many( $b( $r ) ) );
		self::route( "$c/import/skills", 'POST', static fn( $r, $x ) => $sl( $x )->import( $b( $r ) ) );
		$ex = static fn( $x ) => new \OBC\Domain\Plans\ExerciseService( $x );
		self::route( "$c/exercises", 'GET', static fn( $r, $x ) => $ex( $x )->list( [], null !== $r->get_param( 'ids' ) ? array_slice( array_filter( array_map( 'intval', explode( ',', (string) $r->get_param( 'ids' ) ) ) ), 0, 200 ) : null ) );
		self::route( "$c/exercises", 'POST', static fn( $r, $x ) => self::created( $ex( $x )->save( null, $b( $r ) ) ) );
		$dt = static fn( $x ) => new \OBC\Domain\Plans\DiagramTemplates( $x );
		self::route( "$c/diagram-templates", 'GET', static fn( $r, $x ) => $dt( $x )->list() );
		self::route( "$c/diagram-templates", 'POST', static fn( $r, $x ) => self::created( $dt( $x )->create( $b( $r ) ) ) );
		self::route( "$c/diagram-templates/$i", 'PATCH', static fn( $r, $x ) => $dt( $x )->rename( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/diagram-templates/$i", 'DELETE', static fn( $r, $x ) => $dt( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/exercises/kaarten", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Plans\ExerciseCards( $x ) )->cards( explode( ',', (string) $r->get_param( 'ids' ) ), $r->get_param( 'age' ) ? (string) $r->get_param( 'age' ) : null ) );
		self::route( "$c/exercises/tags", 'GET', static fn( $r, $x ) => $ex( $x )->tags() );
		self::route( "$c/exercises/tags", 'POST', static fn( $r, $x ) => $ex( $x )->tags_update( $b( $r ) ) );
		self::route( "$c/exercises/startpakket", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Plans\StartpakketImport( $x ) )->status() );
		self::route( "$c/exercises/startpakket", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\StartpakketImport( $x ) )->import( $b( $r ) ) );
		self::route( "$c/exercises/startpakket", 'DELETE', static fn( $r, $x ) => ( new \OBC\Domain\Plans\StartpakketImport( $x ) )->reset() ); // testing only
		self::route( "$c/exercises/import-obc", 'GET', static fn( $r, $x ) => ( new \OBC\Domain\Plans\ExerciseImport( $x ) )->preview() );
		self::route( "$c/exercises/import-obc", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\ExerciseImport( $x ) )->import( $b( $r ) ) );
		self::route( "$c/exercises/translate", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\ExerciseTranslator( $x ) )->translate( $r->get_json_params() ?: $r->get_params() ) );
		self::route( "$c/exercises/recognize", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\DiagramVision( $x ) )->recognize( $b( $r ) ) );
		self::route( "$c/exercises/read-pdf", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\ExercisePdfReader( $x ) )->read( $r->get_file_params()['file'] ?? null, $r->get_params() ) );
		self::route( "$c/exercises/$i/media", 'POST', static fn( $r, $x ) => $ex( $x )->add_media( (int) $r['id'], $r->get_file_params()['file'] ?? null ) );
		self::route( "$c/exercises/$i/media/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $ex( $x )->media( (int) $r['id'], (int) $r['n'] ) );
		self::route( "$c/exercises/$i", 'PATCH', static fn( $r, $x ) => $ex( $x )->save( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/exercises/$i", 'DELETE', static fn( $r, $x ) => $ex( $x )->delete( (int) $r['id'] ) );
		$pb = static fn( $x ) => new \OBC\Domain\Plans\PlaybookService( $x );
		self::route( "$c/playbook", 'GET', static fn( $r, $x ) => $pb( $x )->view( $q( $r ) ) );
		self::route( "$c/playbook/plays", 'POST', static fn( $r, $x ) => self::created( $pb( $x )->save( null, $b( $r ) ) ) );
		self::route( "$c/playbook/plays/$i", 'PATCH', static fn( $r, $x ) => $pb( $x )->save( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/playbook/plays/$i", 'DELETE', static fn( $r, $x ) => $pb( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/playbook/links", 'GET', static fn( $r, $x ) => $pb( $x )->links( $q( $r ) ) );
		self::route( "$c/playbook/plays/$i/exercise", 'POST', static fn( $r, $x ) => $pb( $x )->link_exercise( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/playbook/plays/$i/training", 'POST', static fn( $r, $x ) => $pb( $x )->to_training( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/exchange/export", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\Exchange( $x ) )->export( $b( $r ) ) );
		self::route( "$c/exchange/import", 'POST', static fn( $r, $x ) => ( new \OBC\Domain\Plans\Exchange( $x ) )->import( $b( $r ) ) );
		self::route( "$c/playbook/copy", 'POST', static fn( $r, $x ) => $pb( $x )->copy( $b( $r ) ) );
		self::route( "$c/playbook/plays/$i/svgs", 'POST', static fn( $r, $x ) => $pb( $x )->svgs( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/playbook/share", 'POST', static fn( $r, $x ) => $pb( $x )->share( $b( $r ) ) );
		\OBC\Domain\Plans\PlaybookService::register_public();
		$tr = static fn( $x ) => new \OBC\Domain\Plans\TrainingService( $x );
		self::route( "$c/trainings", 'GET', static fn( $r, $x ) => $tr( $x )->list( $q( $r ) ) );
		self::route( "$c/trainings", 'POST', static fn( $r, $x ) => self::created( $tr( $x )->create( $b( $r ) ) ) );
		self::route( "$c/trainings/$i", 'GET', static fn( $r, $x ) => $tr( $x )->get( (int) $r['id'] ) );
		self::route( "$c/trainings/$i", 'PATCH', static fn( $r, $x ) => $tr( $x )->update( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/trainings/$i", 'DELETE', static fn( $r, $x ) => $tr( $x )->delete( (int) $r['id'] ) );
		self::route( "$c/trainings/$i/copy", 'POST', static fn( $r, $x ) => self::created( $tr( $x )->copy( (int) $r['id'], $b( $r ) ) ) );
		self::route( "$c/trainings/$i/exercises", 'POST', static fn( $r, $x ) => $tr( $x )->add_exercise( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/trainings/$i/given", 'POST', static fn( $r, $x ) => $tr( $x )->given( (int) $r['id'], $b( $r ) ) );
		self::route( "$c/leerlijn/skills/$lk/media/(?P<n>\d+)", 'GET', static fn( $r, $x ) => $ls::media( (string) $r['code'], (int) $r['n'] ) );
		self::route( "$c/leerlijn/suggest", 'POST', static fn( $r, $x ) => \OBC\Domain\Leerlijn\LeerlijnService::suggest( $x, $b( $r ) ) );
	}

	/* ---------- permission callbacks ---------- */

	public static function user_permission(): bool|WP_Error {
		return is_user_logged_in() ? true : new WP_Error( 'unauthenticated', __( 'Log in om verder te gaan.', 'online-basketball-coach' ), [ 'status' => 401 ] );
	}

	public static function club_permission( WP_REST_Request $r ): bool|WP_Error {
		$auth = self::user_permission();
		if ( true !== $auth ) {
			return $auth;
		}
		$club = (int) $r['club'];
		if ( ! Policy::membership( get_current_user_id(), $club ) ) {
			AuditLogger::log( $club ?: null, 'security.club_access_denied', 'club', $club ?: null, [ 'route' => $r->get_route() ] );
			return new WP_Error( 'forbidden', __( 'Geen toegang tot deze werkruimte.', 'online-basketball-coach' ), [ 'status' => 403 ] );
		}
		if ( 'GET' !== $r->get_method() && \OBC\Domain\Billing\Subscription::locked( get_current_user_id(), $club ) ) {
			return new WP_Error( 'subscription_required', __( 'Je abonnement is verlopen. Je kunt alles bekijken, maar pas weer iets wijzigen als je hebt betaald (Mijn account → Abonnement).', 'online-basketball-coach' ), [ 'status' => 402 ] );
		}
		return true;
	}

	/* ---------- plumbing ---------- */

	private static function route( string $path, string $method, callable $handler ): void {
		register_rest_route(
			self::NS,
			$path,
			[
				'methods'             => $method,
				'permission_callback' => [ self::class, 'club_permission' ],
				'callback'            => static fn( WP_REST_Request $r ) => self::run( $handler, $r, new Context( get_current_user_id(), (int) $r['club'] ) ),
			]
		);
	}

	private static function user_route( string $path, string $method, callable $handler ): void {
		register_rest_route(
			self::NS,
			$path,
			[
				'methods'             => $method,
				'permission_callback' => [ self::class, 'user_permission' ],
				'callback'            => static fn( WP_REST_Request $r ) => self::run( $handler, $r, null ),
			]
		);
	}

	private static function run( callable $handler, WP_REST_Request $r, ?Context $ctx ): WP_REST_Response {
		try {
			return rest_ensure_response( $handler( $r, $ctx ) );
		} catch ( ApiException $e ) {
			return self::error( $e->error_code, $e->getMessage(), $e->status, $e->details );
		} catch ( \Throwable $e ) {
			error_log( '[online-basketball-coach] ' . RequestContext::id() . ' ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore
			return self::error( 'internal_error', __( 'Er ging iets mis. Probeer het opnieuw.', 'online-basketball-coach' ), 500 );
		}
	}

	private static function created( array $data ): WP_REST_Response {
		return new WP_REST_Response( $data, 201 );
	}

	private static function error( string $code, string $message, int $status, array $details = [] ): WP_REST_Response {
		return new WP_REST_Response( [ 'code' => $code, 'message' => $message, 'details' => $details ?: null, 'request_id' => RequestContext::id() ], $status );
	}

	private static function body( WP_REST_Request $r ): array {
		$body = $r->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $r->get_body_params();
		}
		return is_array( $body ) ? $body : [];
	}

	/** Uniform error structure {code, message, details, request_id} for core-generated errors too. */
	public static function shape_errors( $response, $server, WP_REST_Request $request ) {
		if ( ! $response instanceof WP_REST_Response || ! str_starts_with( $request->get_route(), '/' . self::NS ) ) {
			return $response;
		}
		$response->header( 'X-OBC-Request-ID', RequestContext::id() );
		$data = $response->get_data();
		if ( $response->is_error() && is_array( $data ) && isset( $data['code'] ) && ! array_key_exists( 'request_id', $data ) ) {
			$response->set_data(
				[
					'code'       => $data['code'],
					'message'    => $data['message'] ?? '',
					'details'    => $data['data']['params'] ?? null,
					'request_id' => RequestContext::id(),
				]
			);
		}
		return $response;
	}
}
