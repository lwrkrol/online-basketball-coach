<?php
/**
 * Matches (module Wedstrijden): the club is linked to its club in the NBB database (clubs.settings.nbb), each team of
 * the season to an NBB team (teams.nbb_team). A sync fetches per competition the matches of the club and the
 * standing into obc_matches / obc_standings; the app reads those tables only.
 *
 * Linking: a new basketball club is linked in the background on its federation number (the Sportlink code in the NBB
 * club list) or an exact name (cron obc_nbb_link); the TC can choose another club. Teams are linked on their name
 * (X12-1 ↔ "Gemengd U12 1", Heren 2 ↔ "Mannen Senioren 2") when they have no link yet; the TC can change that.
 *
 * @package OBC
 */

declare( strict_types=1 );

namespace OBC\Domain\Matches;

use OBC\Domain\Core\SeasonService;
use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

final class MatchService {

	public const LINK  = 'obc_nbb_link';
	public const SYNC  = 'obc_nbb_sync';
	/** One club, right after linking or when a run did not finish. */
	public const SYNC_CLUB = 'obc_nbb_sync_club';
	/** Seconds a fetch started from the app may take (the rest follows in the background). */
	public const BUDGET_APP = 20;
	/** Seconds one sync may take; what is left over comes in the next run. */
	public const BUDGET = 45;
	/** A finished competition (all matches played) is fetched again after this many seconds. */
	public const DONE_AGAIN = DAY_IN_SECONDS;
	/** Manual refresh at most once per this many seconds. */
	public const REFRESH_GAP = 300;

	public function __construct( private Context $ctx ) {}

	public static function init(): void {
		add_filter( 'cron_schedules', static function ( $s ) {
			$s['obc_3h'] = [ 'interval' => 3 * HOUR_IN_SECONDS, 'display' => 'Online Basketball Coach: elke 3 uur' ];
			return $s;
		} );
		add_action( self::LINK, [ self::class, 'auto_link' ] );
		add_action( self::SYNC, [ self::class, 'sync_all' ] );
		add_action( self::SYNC_CLUB, static fn( $club ) => self::sync( (int) $club ) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::SYNC ) ) {
				wp_schedule_event( time() + 600, 'obc_3h', self::SYNC );
			}
		} );
	}

	/** After creating a basketball club: link it to the NBB in the background. */
	public static function schedule_link( int $club ): void {
		if ( ! wp_next_scheduled( self::LINK, [ $club ] ) ) {
			wp_schedule_single_event( time() + 30, self::LINK, [ $club ] );
		}
	}

	/* ---------- the link of the club ---------- */

	public static function nbb( int $club ): array {
		$n = self::raw_settings( $club )['nbb'] ?? [];
		return is_array( $n ) ? $n : [];
	}

	private static function raw_settings( int $club ): array {
		global $wpdb;
		return json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $club ) ), true ) ?: []; // phpcs:ignore
	}

	private static function save_nbb( int $club, array $nbb ): void {
		global $wpdb;
		$settings        = self::raw_settings( $club );
		$settings['nbb'] = $nbb;
		$wpdb->update( Db::table( 'clubs' ), [ 'settings' => wp_json_encode( $settings ), 'updated_at' => Db::now() ], [ 'id' => $club ] );
	}

	private static function club_row( int $club ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, sport, status, federation_ref FROM ' . Db::table( 'clubs' ) . ' WHERE id = %d', $club ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/** Cron: link a club without a link on its federation number or name, then fetch. */
	public static function auto_link( int $club ): void {
		$row = self::club_row( $club );
		if ( ! $row || 'basketball' !== $row['sport'] || ! empty( self::nbb( $club )['id'] ) ) {
			return;
		}
		$hit = NbbFeed::find( (string) $row['federation_ref'], (string) $row['name'] );
		if ( $hit ) {
			self::link_club( $club, $hit, 'auto' );
			self::sync( $club );
		}
	}

	private static function link_club( int $club, ?array $hit, string $how ): void {
		$old = self::nbb( $club );
		if ( ! $hit ) {
			self::save_nbb( $club, [] );
		} else {
			self::save_nbb( $club, [ 'id' => $hit['id'], 'name' => $hit['name'], 'city' => $hit['city'], 'logo' => $hit['logo'], 'sportlink' => $hit['sportlink'], 'how' => $how, 'linked_at' => Db::now() ] );
		}
		if ( (int) ( $old['id'] ?? 0 ) !== (int) ( $hit['id'] ?? 0 ) ) {
			global $wpdb;
			$wpdb->delete( Db::table( 'matches' ), [ 'club_id' => $club ] );
			$wpdb->delete( Db::table( 'standings' ), [ 'club_id' => $club ] );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::table( 'teams' ) . ' SET nbb_team = NULL WHERE club_id = %d', $club ) ); // phpcs:ignore
		}
	}

	/* ---------- names of teams ---------- */

	/** "M|V|X" + "10".."22"|"SE" + "-" + number, from an NBB team name ("Gemengd U12 1", "Mannen Senioren 2"). */
	public static function nbb_key( string $name ): ?string {
		$n = mb_strtolower( trim( $name ) );
		$g = preg_match( '/^(heren|mannen|jongens)\b/', $n ) ? 'M' : ( preg_match( '/^(dames|vrouwen|meisjes)\b/', $n ) ? 'V' : ( preg_match( '/^(gemengd|mix)/', $n ) ? 'X' : '' ) );
		$a = preg_match( '/\bu\s?(\d{1,2})\b/', $n, $m ) ? sprintf( '%02d', (int) $m[1] ) : ( preg_match( '/\bsenioren\b/', $n ) ? 'SE' : '' );
		$k = preg_match( '/(\d+)\s*$/', $n, $m2 ) ? (int) $m2[1] : 1;
		return $g && $a ? $g . $a . '-' . $k : null;
	}

	/** The same key for one of our teams: from its name (X12-1, M16-2, U14-1, Heren 1, MSE-1), its category and gender. */
	public static function team_key( string $name, string $cat_code = '', string $gender = '' ): array {
		$n = strtoupper( trim( $name ) );
		$g = '';
		$a = '';
		if ( preg_match( '/^([MVX])\s?(\d{2}|SE)\b/', $n, $m ) ) {
			$g = $m[1];
			$a = $m[2];
		} elseif ( preg_match( '/^(HEREN|MANNEN|JONGENS)\b/', $n ) ) {
			$g = 'M';
		} elseif ( preg_match( '/^(DAMES|VROUWEN|MEISJES)\b/', $n ) ) {
			$g = 'V';
		}
		if ( '' === $a && preg_match( '/\bU\s?(\d{1,2})\b/', $n, $m ) ) {
			$a = sprintf( '%02d', (int) $m[1] );
		}
		$code = strtoupper( $cat_code );
		if ( '' === $a ) {
			if ( preg_match( '/^[MVX]?U?(\d{1,2})$/', $code, $m ) ) {
				$a = sprintf( '%02d', (int) $m[1] );
			} elseif ( preg_match( '/^([MV])?SE|^SEN/', $code, $m ) || preg_match( '/^(HEREN|DAMES|MANNEN|VROUWEN)\b/', $n ) ) {
				$a = 'SE';
			}
		}
		if ( '' === $g && preg_match( '/^([MV])SE$/', $code, $m ) ) {
			$g = $m[1];
		}
		if ( '' === $g ) {
			$g = [ 'male' => 'M', 'female' => 'V', 'mixed' => 'X' ][ $gender ] ?? '';
		}
		$k = preg_match( '/(\d+)\s*$/', $n, $m3 ) && ! preg_match( '/^[MVXU]?\s?\d{1,2}$/', $n ) ? (int) $m3[1] : 1;
		return [ 'gender' => $g, 'age' => $a, 'no' => $k ];
	}

	/** NBB team id for one of our teams, from a list [nbb id => name]; null when there is not exactly one. */
	public static function guess( array $team_key, array $nbb_names ): ?int {
		if ( '' === $team_key['age'] ) {
			return null;
		}
		$hits = [];
		foreach ( $nbb_names as $id => $name ) {
			$k = self::nbb_key( (string) $name );
			if ( ! $k ) {
				continue;
			}
			[ $ga, $no ] = explode( '-', $k );
			if ( substr( $ga, 1 ) === $team_key['age'] && (int) $no === $team_key['no'] && ( '' === $team_key['gender'] || $ga[0] === $team_key['gender'] ) ) {
				$hits[] = (int) $id;
			}
		}
		return 1 === count( $hits ) ? $hits[0] : null;
	}

	/** Our teams of the current season: [id, name, nbb_team, key]. */
	private static function season_teams( int $club, ?array $season ): array {
		if ( ! $season ) {
			return [];
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT t.id, t.name, t.gender, t.nbb_team, c.code FROM ' . Db::table( 'teams' ) . ' t LEFT JOIN ' . Db::table( 'categories' ) . ' c ON c.id = t.category_id WHERE t.club_id = %d AND t.season_id = %d ORDER BY t.name', $club, (int) $season['id'] ), ARRAY_A ) ?: []; // phpcs:ignore
		return array_map( static fn( $r ) => [ 'id' => (int) $r['id'], 'name' => (string) $r['name'], 'nbb_team' => $r['nbb_team'] ? (int) $r['nbb_team'] : null, 'key' => self::team_key( (string) $r['name'], (string) $r['code'], (string) $r['gender'] ) ], $rows );
	}

	/** Link teams without a link to the one NBB team their name points to (never to an NBB team already linked). */
	private static function auto_teams( int $club, array $teams, array $nbb_names ): void {
		global $wpdb;
		$taken = array_filter( array_column( $teams, 'nbb_team' ) );
		foreach ( $teams as $t ) {
			if ( $t['nbb_team'] ) {
				continue;
			}
			$id = self::guess( $t['key'], $nbb_names );
			if ( $id && ! in_array( $id, $taken, true ) ) {
				$wpdb->update( Db::table( 'teams' ), [ 'nbb_team' => $id ], [ 'id' => $t['id'], 'club_id' => $club ] );
				$taken[] = $id;
			}
		}
	}

	/* ---------- fetching ---------- */

	/** Cron: every linked, active basketball club. */
	public static function sync_all(): void {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT id FROM " . Db::table( 'clubs' ) . " WHERE status = 'active' AND sport = 'basketball' AND settings LIKE '%\"nbb\":{\"id\"%'" ); // phpcs:ignore
		foreach ( array_map( 'intval', $ids ) as $club ) {
			self::sync( $club );
		}
	}

	/** Fetch teams, matches and standings of one club. Returns [ok, comps, matches, partial, error]. */
	public static function sync( int $club, ?int $budget = null ): array {
		$nbb = self::nbb( $club );
		if ( empty( $nbb['id'] ) ) {
			return [ 'ok' => false, 'error' => 'not_linked' ];
		}
		$start  = time();
		$budget = $budget ?? self::BUDGET;
		$feed   = NbbFeed::teams( (int) $nbb['id'] );
		if ( null === $feed ) {
			$nbb['error']      = __( 'De NBB-database was niet bereikbaar. Het wordt later opnieuw geprobeerd.', 'online-basketball-coach' );
			$nbb['tried_at']   = Db::now();
			self::save_nbb( $club, $nbb );
			return [ 'ok' => false, 'error' => 'unreachable' ];
		}
		$season = SeasonService::current( Context::system( $club ) );
		$names  = array_map( static fn( $t ) => $t['name'], $feed['teams'] );
		self::auto_teams( $club, self::season_teams( $club, $season ), $names );
		$map = [];
		foreach ( self::season_teams( $club, $season ) as $t ) {
			if ( $t['nbb_team'] ) {
				$map[ $t['nbb_team'] ] = $t['id'];
			}
		}
		$comps = [];
		foreach ( $feed['teams'] as $t ) {
			foreach ( $t['comps'] as $c ) {
				$comps[ $c['comp'] ] = $c;
			}
		}
		// Competitions of linked teams first, so they are fresh even when the budget runs out.
		uksort( $comps, static function ( $a, $b ) use ( $feed, $map ) {
			$la = self::comp_linked( $a, $feed['teams'], $map );
			$lb = self::comp_linked( $b, $feed['teams'], $map );
			return $lb <=> $la ?: $a <=> $b;
		} );
		global $wpdb;
		$st      = Db::table( 'standings' );
		$done    = $wpdb->get_results( $wpdb->prepare( "SELECT comp, done, updated_at FROM {$st} WHERE club_id = %d", $club ), OBJECT_K ) ?: []; // phpcs:ignore
		$n_comps = 0;
		$n_match = 0;
		$partial = false;
		foreach ( $comps as $comp => $c ) {
			if ( time() - $start > $budget ) {
				$partial = true;
				break;
			}
			$old = $done[ $comp ] ?? null;
			if ( $old && (int) $old->done && strtotime( $old->updated_at . ' UTC' ) > time() - self::DONE_AGAIN ) {
				continue;
			}
			$m = NbbFeed::matches( (int) $comp );
			if ( null === $m ) {
				continue;
			}
			// The standing only matters for a competition one of our linked teams plays in.
			$s        = self::comp_linked( (int) $comp, $feed['teams'], $map ) ? NbbFeed::standing( (int) $comp ) : null;
			$n_match += self::store_matches( $club, $season, (int) $nbb['id'], (int) $comp, $c, $m, $map );
			self::store_standing( $club, $season, (int) $comp, $c, $m, $s );
			++$n_comps;
		}
		// Competitions the club no longer plays in.
		$keep = array_map( 'intval', array_keys( $comps ) );
		if ( $keep ) {
			$in = implode( ',', $keep );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Db::table( 'matches' ) . " WHERE club_id = %d AND comp NOT IN ($in)", $club ) ); // phpcs:ignore
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$st} WHERE club_id = %d AND comp NOT IN ($in)", $club ) ); // phpcs:ignore
		}
		$nbb             = self::nbb( $club );
		$nbb['season']   = $feed['season'];
		$nbb['teams']    = array_values( array_map( static fn( $t ) => [ 'id' => $t['id'], 'name' => $t['name'] ], $feed['teams'] ) );
		$nbb['synced_at'] = Db::now();
		$nbb['tried_at'] = Db::now();
		$nbb['partial']  = $partial;
		if ( $partial && ! wp_next_scheduled( self::SYNC_CLUB, [ $club ] ) ) {
			wp_schedule_single_event( time() + 60, self::SYNC_CLUB, [ $club ] );
		}
		unset( $nbb['error'] );
		self::save_nbb( $club, $nbb );
		return [ 'ok' => true, 'comps' => $n_comps, 'matches' => $n_match, 'partial' => $partial ];
	}

	private static function comp_linked( int $comp, array $teams, array $map ): int {
		foreach ( $teams as $t ) {
			if ( isset( $map[ $t['id'] ] ) && in_array( $comp, array_column( $t['comps'], 'comp' ), true ) ) {
				return 1;
			}
		}
		return 0;
	}

	private static function store_matches( int $club, ?array $season, int $nbb_club, int $comp, array $c, array $data, array $map ): int {
		global $wpdb;
		$t    = Db::table( 'matches' );
		$seen = [];
		$name = (string) ( $data['naam'] ?? '' );
		foreach ( (array) ( $data['wedstrijden'] ?? [] ) as $w ) {
			if ( ! is_array( $w ) || empty( $w['id'] ) ) {
				continue;
			}
			$sides = [];
			if ( (int) ( $w['thuis_club_id'] ?? 0 ) === $nbb_club ) {
				$sides[] = 1;
			}
			if ( (int) ( $w['uit_club_id'] ?? 0 ) === $nbb_club ) {
				$sides[] = 0;
			}
			$sh     = isset( $w['score_thuis'] ) ? (int) $w['score_thuis'] : 0;
			$sa     = isset( $w['score_uit'] ) ? (int) $w['score_uit'] : 0;
			$played = $sh + $sa > 0;
			foreach ( $sides as $home ) {
				$team = (int) ( $home ? $w['thuis_ploeg_id'] : $w['uit_ploeg_id'] );
				$row  = [
					'club_id'       => $club,
					'season_id'     => $season ? (int) $season['id'] : null,
					'team_id'       => $map[ $team ] ?? null,
					'nbb_team'      => $team,
					'nbb_match'     => (int) $w['id'],
					'comp'          => $comp,
					'comp_name'     => mb_substr( $name ?: (string) ( $w['cmp_naam'] ?? '' ), 0, 190 ),
					'kind'          => mb_substr( (string) ( $c['kind'] ?? '' ), 0, 20 ),
					'starts_at'     => self::when( (string) ( $w['datum'] ?? '' ) ),
					'is_home'       => $home,
					'home_name'     => mb_substr( (string) ( $w['thuis_ploeg'] ?? '' ), 0, 120 ),
					'away_name'     => mb_substr( (string) ( $w['uit_ploeg'] ?? '' ), 0, 120 ),
					'opponent'      => mb_substr( (string) ( $home ? ( $w['uit_ploeg'] ?? '' ) : ( $w['thuis_ploeg'] ?? '' ) ), 0, 120 ),
					'opponent_logo' => mb_substr( esc_url_raw( (string) ( $home ? ( $w['logo_uit'] ?? '' ) : ( $w['logo_thuis'] ?? '' ) ) ), 0, 255 ),
					'location'      => mb_substr( (string) ( $w['loc_naam'] ?? '' ), 0, 160 ) ?: null,
					'city'          => mb_substr( (string) ( $w['loc_plaats'] ?? '' ), 0, 120 ) ?: null,
					'field'         => mb_substr( (string) ( $w['veld'] ?? '' ), 0, 60 ) ?: null,
					'score_home'    => $played ? $sh : null,
					'score_away'    => $played ? $sa : null,
					'played'        => $played ? 1 : 0,
					'updated_at'    => Db::now(),
				];
				$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE club_id = %d AND nbb_match = %d AND nbb_team = %d", $club, $row['nbb_match'], $team ) ); // phpcs:ignore
				if ( $id ) {
					$wpdb->update( $t, $row, [ 'id' => (int) $id ] );
					$seen[] = (int) $id;
				} else {
					$wpdb->insert( $t, $row + [ 'created_at' => Db::now() ] );
					$seen[] = (int) $wpdb->insert_id;
				}
			}
		}
		$not = $seen ? ' AND id NOT IN (' . implode( ',', $seen ) . ')' : '';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE club_id = %d AND comp = %d{$not}", $club, $comp ) ); // phpcs:ignore
		return count( $seen );
	}

	private static function store_standing( int $club, ?array $season, int $comp, array $c, array $m, ?array $s ): void {
		global $wpdb;
		$t    = Db::table( 'standings' );
		$rows = [];
		foreach ( (array) ( $s['stand'] ?? [] ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$rows[] = [
				'pos'    => (int) ( $r['positie'] ?? $r['rang'] ?? 0 ),
				'team'   => (string) ( $r['afko'] ?? $r['team'] ?? '' ),
				'nbb'    => (int) ( $r['ID'] ?? 0 ),
				'club'   => (int) ( $r['clb_id'] ?? 0 ),
				'logo'   => esc_url_raw( (string) ( $r['logo'] ?? '' ) ),
				'played' => (int) ( $r['gespeeld'] ?? 0 ),
				'won'    => (int) ( $r['gewonnen'] ?? 0 ),
				'lost'   => (int) ( $r['verloren'] ?? 0 ),
				'points' => (int) ( $r['punten'] ?? 0 ),
				'for'    => (int) ( $r['eigenscore'] ?? 0 ),
				'against' => (int) ( $r['tegenscore'] ?? 0 ),
			];
		}
		usort( $rows, static fn( $a, $b ) => $a['pos'] <=> $b['pos'] );
		$all  = (array) ( $m['wedstrijden'] ?? [] );
		$open = array_filter( $all, static fn( $w ) => (int) ( $w['score_thuis'] ?? 0 ) + (int) ( $w['score_uit'] ?? 0 ) === 0 );
		$row  = [
			'club_id'    => $club,
			'season_id'  => $season ? (int) $season['id'] : null,
			'comp'       => $comp,
			'comp_name'  => mb_substr( (string) ( $s['competitie'] ?? $m['naam'] ?? '' ), 0, 190 ),
			'kind'       => mb_substr( (string) ( $c['kind'] ?? $s['soort'] ?? '' ), 0, 20 ),
			'half'       => mb_substr( (string) ( $c['half'] ?? '' ), 0, 8 ),
			'rows_json'  => wp_json_encode( $rows ),
			'changed_at' => self::when( (string) ( $s['gewijzigd'] ?? $m['gewijzigd'] ?? '' ) ),
			'done'       => $all && ! $open ? 1 : 0,
			'updated_at' => Db::now(),
		];
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE club_id = %d AND comp = %d", $club, $comp ) ); // phpcs:ignore
		if ( $id ) {
			$wpdb->update( $t, $row, [ 'id' => (int) $id ] );
		} else {
			$wpdb->insert( $t, $row + [ 'created_at' => Db::now() ] );
		}
	}

	/** "2026-12-13 10:30:00.000" → "2026-12-13 10:30:00" (local time of the match). */
	private static function when( string $v ): ?string {
		return preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?/', $v, $m ) ? $m[1] . ' ' . $m[2] . ':00' : null;
	}

	/* ---------- routes ---------- */

	/** GET nbb: the link of the club and of its teams. */
	public function status(): array {
		$this->ctx->need( 'team.read' );
		$nbb    = self::nbb( $this->ctx->club );
		$season = SeasonService::current( $this->ctx );
		$names  = [];
		foreach ( (array) ( $nbb['teams'] ?? [] ) as $t ) {
			$names[ (int) $t['id'] ] = (string) $t['name'];
		}
		$own   = self::season_teams( $this->ctx->club, $season );
		$free  = array_diff_key( $names, array_flip( array_filter( array_column( $own, 'nbb_team' ) ) ) );
		$teams = array_map(
			static fn( $t ) => [ 'id' => $t['id'], 'name' => $t['name'], 'nbb_team' => $t['nbb_team'], 'nbb_name' => $t['nbb_team'] ? ( $names[ $t['nbb_team'] ] ?? null ) : null, 'suggest' => $t['nbb_team'] ? null : self::guess( $t['key'], $free ) ],
			$own
		);
		$row = self::club_row( $this->ctx->club );
		return [
			'linked'    => ! empty( $nbb['id'] ),
			'club'      => empty( $nbb['id'] ) ? null : [ 'id' => (int) $nbb['id'], 'name' => $nbb['name'] ?? '', 'city' => $nbb['city'] ?? '', 'logo' => $nbb['logo'] ?? '', 'how' => $nbb['how'] ?? '' ],
			'federation_ref' => (string) ( $row['federation_ref'] ?? '' ),
			'season'    => $nbb['season'] ?? null,
			'synced_at' => $nbb['synced_at'] ?? null,
			'partial'   => ! empty( $nbb['partial'] ),
			'error'     => $nbb['error'] ?? null,
			'nbb_teams' => array_values( array_map( static fn( $id, $n ) => [ 'id' => $id, 'name' => $n ], array_keys( $names ), $names ) ),
			'teams'     => $teams,
			'can_edit'  => $this->ctx->can( 'team.write' ),
		];
	}

	/** GET nbb/verenigingen?q=: clubs in the NBB list; without q the one matching the federation number or name. */
	public function search( array $q ): array {
		$this->ctx->need( 'team.write' );
		$text = Input::str( $q, 'q', 80 );
		if ( '' !== $text ) {
			$items = NbbFeed::search( $text );
		} else {
			$row   = self::club_row( $this->ctx->club );
			$hit   = $row ? NbbFeed::find( (string) $row['federation_ref'], (string) $row['name'] ) : null;
			$items = $hit ? [ $hit ] : [];
		}
		return [ 'items' => $items, 'reachable' => (bool) NbbFeed::clubs() ];
	}

	/** PUT nbb {nbb_club: NBB id or 0}: link the club (and fetch), or remove the link. */
	public function set_club( array $in ): array {
		$this->ctx->need( 'team.write' );
		$id = Input::int( $in, 'nbb_club' );
		if ( ! $id ) {
			self::link_club( $this->ctx->club, null, 'tc' );
			return $this->status();
		}
		$hit = NbbFeed::club( $id );
		if ( ! $hit ) {
			throw ApiException::invalid( 'nbb_club', __( 'Deze vereniging staat niet (meer) in de NBB-database.', 'online-basketball-coach' ) );
		}
		self::link_club( $this->ctx->club, $hit, 'tc' );
		self::sync( $this->ctx->club, self::BUDGET_APP );
		return $this->status();
	}

	/** PUT nbb/teams {links: {team id: NBB team id or 0}}. */
	public function set_teams( array $in ): array {
		$this->ctx->need( 'team.write' );
		global $wpdb;
		$season = SeasonService::current( $this->ctx );
		$own    = array_column( self::season_teams( $this->ctx->club, $season ), null, 'id' );
		$valid  = array_map( static fn( $t ) => (int) $t['id'], (array) ( self::nbb( $this->ctx->club )['teams'] ?? [] ) );
		foreach ( (array) ( $in['links'] ?? [] ) as $team => $nbb ) {
			$team = (int) $team;
			$nbb  = (int) $nbb;
			if ( ! isset( $own[ $team ] ) || ( $nbb && ! in_array( $nbb, $valid, true ) ) ) {
				continue;
			}
			if ( $nbb ) {
				// One NBB team belongs to one team.
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::table( 'teams' ) . ' SET nbb_team = NULL WHERE club_id = %d AND season_id = %d AND nbb_team = %d AND id <> %d', $this->ctx->club, (int) $season['id'], $nbb, $team ) ); // phpcs:ignore
			}
			$wpdb->update( Db::table( 'teams' ), [ 'nbb_team' => $nbb ?: null ], [ 'id' => $team, 'club_id' => $this->ctx->club ] );
		}
		// The next fetch takes every competition again (a newly linked team needs its standing).
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Db::table( 'standings' ) . ' SET done = 0 WHERE club_id = %d', $this->ctx->club ) ); // phpcs:ignore
		// Matches follow the links.
		$mt = Db::table( 'matches' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$mt} SET team_id = NULL WHERE club_id = %d", $this->ctx->club ) ); // phpcs:ignore
		if ( $season ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$mt} m JOIN " . Db::table( 'teams' ) . ' t ON t.club_id = m.club_id AND t.nbb_team = m.nbb_team AND t.season_id = %d SET m.team_id = t.id WHERE m.club_id = %d', (int) $season['id'], $this->ctx->club ) ); // phpcs:ignore
		}
		return $this->status();
	}

	/** POST nbb/bijwerken: fetch now (at most once per five minutes). */
	public function refresh(): array {
		$this->ctx->need( 'team.write' );
		$nbb = self::nbb( $this->ctx->club );
		if ( empty( $nbb['id'] ) ) {
			throw ApiException::invalid( 'not_linked', __( 'Kies eerst de vereniging in de NBB-database.', 'online-basketball-coach' ) );
		}
		if ( ! empty( $nbb['tried_at'] ) && strtotime( $nbb['tried_at'] . ' UTC' ) > time() - self::REFRESH_GAP ) {
			return $this->status() + [ 'waited' => true ];
		}
		self::sync( $this->ctx->club, self::BUDGET_APP );
		return $this->status();
	}

	/** GET wedstrijden?view=komend|uitslagen&team=&dagen=: the matches of the club. */
	public function list( array $q ): array {
		$this->ctx->need( 'team.read' );
		$view = Input::enum( $q, 'view', [ 'komend', 'uitslagen' ], 'komend' );
		$days = max( 1, min( 365, Input::int( $q, 'dagen' ) ?: 14 ) );
		$team = Input::int( $q, 'team' );
		$now  = current_time( 'mysql' );
		$edge = gmdate( 'Y-m-d H:i:s', strtotime( $now ) + ( 'komend' === $view ? 1 : -1 ) * $days * DAY_IN_SECONDS );
		global $wpdb;
		$t   = Db::table( 'matches' );
		$sql = 'komend' === $view
			? $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d AND played = 0 AND starts_at >= %s AND starts_at <= %s", $this->ctx->club, gmdate( 'Y-m-d 00:00:00', strtotime( $now ) ), $edge ) // phpcs:ignore
			: $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d AND played = 1 AND starts_at >= %s", $this->ctx->club, $edge ); // phpcs:ignore
		// A coach's workspace: only the matches of its own (linked) teams, not of the whole NBB club.
		$sql .= $team ? $wpdb->prepare( ' AND team_id = %d', $team ) : ' AND team_id IS NOT NULL';
		$sql  .= 'komend' === $view ? ' ORDER BY starts_at, id' : ' ORDER BY starts_at DESC, id';
		$rows  = $wpdb->get_results( $sql . ' LIMIT 300', ARRAY_A ) ?: []; // phpcs:ignore
		$names = $this->team_names();
		return [ 'items' => array_map( fn( $r ) => self::present( $r, $names ), $rows ), 'status' => $this->brief() ];
	}

	/** GET wedstrijden/standen: the standings of the competitions our linked teams play in. */
	public function standings(): array {
		$this->ctx->need( 'team.read' );
		global $wpdb;
		$season = SeasonService::current( $this->ctx );
		$teams  = array_filter( self::season_teams( $this->ctx->club, $season ), static fn( $t ) => $t['nbb_team'] );
		$out    = [];
		foreach ( $teams as $t ) {
			foreach ( $this->team_standings( $t['nbb_team'] ) as $s ) {
				$out[] = $s + [ 'team_id' => $t['id'], 'team' => $t['name'] ];
			}
		}
		return [ 'items' => $out, 'status' => $this->brief() ];
	}

	/**
	 * GET wedstrijden/overzicht (TC dashboard): per linked team of the current season its place in the standing, won
	 * and lost, the last five results, the last and the next match, and how many played matches have a look back.
	 */
	public function overview(): array {
		$this->ctx->need( 'team.read' );
		global $wpdb;
		$season = SeasonService::current( $this->ctx );
		$teams  = self::season_teams( $this->ctx->club, $season );
		$names  = $this->team_names();
		$today  = gmdate( 'Y-m-d 00:00:00', strtotime( current_time( 'mysql' ) ) );
		$out    = [];
		$loose  = [];
		$sum    = [ 'teams' => 0, 'played' => 0, 'won' => 0, 'lost' => 0, 'top' => 0, 'reviewed' => 0, 'week' => 0 ];
		$week   = gmdate( 'Y-m-d 00:00:00', strtotime( $today ) + 7 * DAY_IN_SECONDS );
		foreach ( $teams as $t ) {
			if ( ! $t['nbb_team'] ) {
				$loose[] = [ 'id' => $t['id'], 'name' => $t['name'] ];
				continue;
			}
			$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'matches' ) . ' WHERE club_id = %d AND team_id = %d ORDER BY starts_at, id', $this->ctx->club, $t['id'] ), ARRAY_A ) ?: []; // phpcs:ignore
			$items   = array_map( fn( $r ) => self::present( $r, $names ), $rows );
			$played  = array_values( array_filter( $items, static fn( $x ) => $x['played'] ) );
			$next    = current( array_filter( $items, static fn( $x ) => ! $x['played'] && (string) $x['starts_at'] >= $today ) ) ?: null;
			$reviews = $this->reviews( (int) $t['id'] );
			$done    = count( array_filter( $played, static fn( $x ) => ! empty( $reviews[ $x['nbb_match'] ]['done'] ) ) );
			$st      = null;
			foreach ( $this->team_standings( (int) $t['nbb_team'] ) as $c ) {
				$mine = current( array_filter( $c['rows'], static fn( $r ) => $r['us'] ) );
				if ( $mine && array_filter( $c['rows'], static fn( $r ) => $r['played'] > 0 ) ) {
					$st = [ 'name' => $c['name'], 'pos' => (int) $mine['pos'], 'of' => count( $c['rows'] ), 'points' => (int) $mine['points'], 'played' => (int) $mine['played'] ];
					break;
				}
			}
			$won  = count( array_filter( $played, static fn( $x ) => 'won' === $x['result'] ) );
			$lost = count( array_filter( $played, static fn( $x ) => 'lost' === $x['result'] ) );
			$last = end( $played ) ?: null;
			$out[] = [
				'id'       => $t['id'],
				'name'     => $t['name'],
				'standing' => $st,
				'played'   => count( $played ),
				'won'      => $won,
				'lost'     => $lost,
				'for'      => array_sum( array_column( $played, 'us' ) ),
				'against'  => array_sum( array_column( $played, 'them' ) ),
				'form'     => array_map( static fn( $x ) => $x['result'], array_slice( $played, -5 ) ),
				'last'     => $last ? $last + [ 'reviewed' => ! empty( $reviews[ $last['nbb_match'] ]['done'] ) ] : null,
				'next'     => $next,
				'reviewed' => $done,
			];
			++$sum['teams'];
			$sum['played']   += count( $played );
			$sum['won']      += $won;
			$sum['lost']     += $lost;
			$sum['reviewed'] += $done;
			$sum['top']      += $st && $st['pos'] <= 3 ? 1 : 0;
			$sum['week']     += count( array_filter( $items, static fn( $x ) => ! $x['played'] && (string) $x['starts_at'] >= $today && (string) $x['starts_at'] < $week ) );
		}
		return [ 'teams' => $out, 'unlinked' => $loose, 'sum' => $sum, 'status' => $this->brief() ];
	}

	/** GET wedstrijden/team/{id}: all matches of one team, the next one, and its standings. */
	public function team( int $team_id ): array {
		$this->ctx->need( 'team.read' );
		$team = $this->ctx->repo( 'teams' )->get( $team_id );
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'matches' ) . ' WHERE club_id = %d AND team_id = %d ORDER BY starts_at, id', $this->ctx->club, $team_id ), ARRAY_A ) ?: []; // phpcs:ignore
		$names = $this->team_names();
		$items = array_map( fn( $r ) => self::present( $r, $names ), $rows );
		$today = gmdate( 'Y-m-d 00:00:00', strtotime( current_time( 'mysql' ) ) );
		$next  = null;
		foreach ( $items as $it ) {
			if ( ! $it['played'] && (string) $it['starts_at'] >= $today ) {
				$next = $it;
				break;
			}
		}
		$reviews = $this->reviews( $team_id );
		foreach ( $items as &$it ) {
			$it['review'] = $reviews[ (int) $it['nbb_match'] ] ?? null;
		}
		unset( $it );
		return [
			'team'      => [ 'id' => (int) $team['id'], 'name' => $team['name'], 'nbb_team' => $team['nbb_team'] ? (int) $team['nbb_team'] : null ],
			'can_review' => $this->may_review( $team_id ),
			'items'     => $items,
			'next'      => $next,
			'standings' => $team['nbb_team'] ? $this->team_standings( (int) $team['nbb_team'] ) : [],
			'status'    => $this->brief(),
		];
	}

	/** Rich text fields of a match: the plan before the match, the report after it. */
	public const PLAN = [ 'opponent', 'lineup', 'offense', 'defense', 'special' ];

	/**
	 * Plans and looks back of a team by NBB match number: {plan {opponent…}, good, learned, practise, report,
	 * videos [{url, title}], files [{n, title, filename, size, url}], goals {code: bool}, block, done, planned, by, at}.
	 */
	private function reviews( int $team_id ): array {
		$out = [];
		global $wpdb;
		$ids = [];
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, nbb_match FROM ' . Db::table( 'matches' ) . ' WHERE club_id = %d AND team_id = %d', $this->ctx->club, $team_id ), ARRAY_A ) ?: [] as $m ) { // phpcs:ignore
			$ids[ (int) $m['nbb_match'] ] = (int) $m['id'];
		}
		foreach ( $this->ctx->repo( 'match_reviews' )->all( [ 'team_id' => $team_id ] ) as $r ) {
			$r['match_id'] = $ids[ (int) $r['nbb_match'] ] ?? 0;
			$u     = ! empty( $r['updated_by'] ) ? get_userdata( (int) $r['updated_by'] ) : null;
			$plan  = [];
			foreach ( self::PLAN as $k ) {
				$plan[ $k ] = (string) ( $r[ 'plan_' . $k ] ?? '' );
			}
			$goals = json_decode( (string) $r['goals_json'], true ) ?: [];
			$files = [];
			foreach ( self::files_of( $r ) as $f ) {
				$files[] = [
					'n'        => (int) $f['n'],
					'title'    => (string) $f['title'],
					'filename' => (string) $f['filename'],
					'size'     => (int) $f['size'],
					'by'       => (string) ( $f['by'] ?? '' ),
					'at'       => (string) ( $f['at'] ?? '' ),
					'url'      => add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( "obc/v1/clubs/{$this->ctx->club}/wedstrijden/{$r['match_id']}/bestanden/{$f['n']}" ) ),
				];
			}
			$videos = self::videos_of( $r );
			$out[ (int) $r['nbb_match'] ] = [
				'block'     => (int) $r['block'],
				'plan'      => $plan,
				'planned'   => '' !== trim( implode( '', $plan ) ),
				'good'      => (string) $r['good'],
				'learned'   => (string) $r['learned'],
				'practise'  => (string) $r['practise'],
				'report'    => (string) ( $r['report'] ?? '' ),
				'videos'    => $videos,
				'files'     => $files,
				'goals'     => (object) $goals,
				'done'      => '' !== trim( $r['good'] . $r['learned'] . $r['practise'] . ( $r['report'] ?? '' ) ) || (bool) array_filter( $goals ) || (bool) $files || (bool) $videos,
				'by'        => $u ? $u->display_name : null,
				'at'        => $r['updated_at'],
			];
		}
		return $out;
	}

	/** @return array<int, array{url: string, title: string}> video links of a review row. */
	private static function videos_of( array $row ): array {
		return array_values( array_filter( (array) ( json_decode( (string) ( $row['videos_json'] ?? '' ), true ) ?: [] ), static fn( $v ) => is_array( $v ) && ! empty( $v['url'] ) ) );
	}

	/** @return array<int, array> stored files of a review row. */
	private static function files_of( array $row ): array {
		return array_values( array_filter( (array) ( json_decode( (string) ( $row['files_json'] ?? '' ), true ) ?: [] ), 'is_array' ) );
	}

	/** Cleans a rich text field (the editor in the app): paragraphs, lists, bold, links and tables. */
	public static function rich( $v, int $max = 20000 ): string {
		$v = trim( (string) ( is_scalar( $v ) ? $v : '' ) );
		if ( '' === $v ) {
			return '';
		}
		if ( ! preg_match( '/<[a-z]/i', $v ) ) {
			return nl2br( esc_html( mb_substr( $v, 0, $max ) ) );
		}
		$cell = [ 'colspan' => [], 'rowspan' => [] ];
		$tags = [ 'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 'ul' => [], 'ol' => [], 'li' => [], 'h3' => [], 'h4' => [], 'blockquote' => [], 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ], 'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => $cell, 'td' => $cell ];
		$v    = wp_kses( $v, $tags );
		if ( mb_strlen( $v ) > $max ) {
			$v = force_balance_tags( wp_kses( mb_substr( $v, 0, $max ), $tags ) );
		}
		$v = trim( preg_replace( '#^(<p>(\s|&nbsp;|<br\s*/?>)*</p>)+|(<p>(\s|&nbsp;|<br\s*/?>)*</p>)+$#', '', $v ) );
		return '' === trim( wp_strip_all_tags( $v ) ) && false === strpos( $v, '<table' ) ? '' : $v;
	}

	/** The TC, and the trainers of the team. */
	private function may_review( int $team_id ): bool {
		if ( $this->ctx->can( 'team.write' ) ) {
			return true;
		}
		$scope = $this->ctx->team_scope();
		return ( null !== $scope && in_array( $team_id, $scope, true ) ) || in_array( $team_id, \OBC\Infrastructure\Authorization\Policy::trainer_teams( $this->ctx->user, $this->ctx->club ), true );
	}

	/** The match and its team for someone who may write the plan or look back; the season must be open. */
	private function writable_match( int $match_id ): array {
		$this->ctx->need( 'team.read' );
		$m = $this->ctx->repo( 'matches' )->get( $match_id );
		if ( empty( $m['team_id'] ) ) {
			throw ApiException::not_found();
		}
		if ( ! $this->may_review( (int) $m['team_id'] ) ) {
			throw ApiException::forbidden();
		}
		$team = $this->ctx->repo( 'teams' )->get( (int) $m['team_id'] );
		SeasonService::assert_writable( $this->ctx, (int) $team['season_id'] );
		return [ $m, $team ];
	}

	/** The review row of a match (plan and look back share it), or null. */
	private function row_of( array $m ): ?array {
		return current( $this->ctx->repo( 'match_reviews' )->all( [ 'team_id' => (int) $m['team_id'], 'nbb_match' => (int) $m['nbb_match'] ] ) ) ?: null;
	}

	/** Writes the changed columns into the row of a match; a row left without any content is removed. */
	private function save_row( array $m, array $team, array $data ): void {
		$repo = $this->ctx->repo( 'match_reviews' );
		$row  = $this->row_of( $m );
		$all  = array_merge( $row ?: [], $data );
		$text = '';
		foreach ( array_merge( [ 'good', 'learned', 'practise', 'report' ], array_map( static fn( $k ) => 'plan_' . $k, self::PLAN ) ) as $k ) {
			$text .= (string) ( $all[ $k ] ?? '' );
		}
		$empty = '' === trim( $text ) && ! array_filter( (array) json_decode( (string) ( $all['goals_json'] ?? '' ), true ) ) && ! self::files_of( $all ) && ! self::videos_of( $all );
		$data += [ 'season_id' => (int) $team['season_id'], 'updated_by' => $this->ctx->user ?: null ];
		if ( $row && $empty ) {
			$repo->delete( (int) $row['id'] );
		} elseif ( $row ) {
			$repo->update( (int) $row['id'], $data );
		} elseif ( ! $empty ) {
			$repo->insert( $data + [ 'team_id' => (int) $m['team_id'], 'nbb_match' => (int) $m['nbb_match'] ] );
		}
	}

	/**
	 * PUT wedstrijden/{id}/plan {opponent, lineup, offense, special, defense}: the match plan of the coach, rich text.
	 * Only the fields sent change.
	 */
	public function plan( int $match_id, array $in ): array {
		[ $m, $team ] = $this->writable_match( $match_id );
		$data = [];
		foreach ( self::PLAN as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$data[ 'plan_' . $k ] = self::rich( $in[ $k ] );
			}
		}
		if ( $data ) {
			$this->save_row( $m, $team, $data );
		}
		return $this->team( (int) $m['team_id'] );
	}

	/**
	 * PUT wedstrijden/{id}/nabespreking {good, learned, practise, report (rich text), videos [{url, title}], block, goals: {code: bool}}: the
	 * coach looks back on a match. A point of attention that showed in the match counts in the block evaluation (seen
	 * in a match); the evaluation is never switched off from here. Without any content left the row goes.
	 */
	public function review( int $match_id, array $in ): array {
		[ $m, $team ] = $this->writable_match( $match_id );
		$tid   = (int) $m['team_id'];
		$goals = [];
		foreach ( (array) ( $in['goals'] ?? [] ) as $code => $on ) {
			$code = strtoupper( substr( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $code ), 0, 8 ) );
			if ( '' !== $code ) {
				$goals[ $code ] = ! in_array( $on, [ false, 0, '0', 'false', '', null ], true );
			}
		}
		$data = [
			'block'      => max( 0, Input::int( $in, 'block' ) ),
			'good'       => self::rich( $in['good'] ?? '', 4000 ),
			'learned'    => self::rich( $in['learned'] ?? '', 4000 ),
			'practise'   => self::rich( $in['practise'] ?? '', 4000 ),
			'goals_json' => wp_json_encode( (object) $goals ),
		];
		if ( array_key_exists( 'report', $in ) ) {
			$data['report'] = self::rich( $in['report'] );
		}
		if ( array_key_exists( 'videos', $in ) ) {
			$videos = [];
			foreach ( array_slice( (array) $in['videos'], 0, 20 ) as $v ) {
				$url = trim( (string) ( is_array( $v ) ? ( $v['url'] ?? '' ) : $v ) );
				if ( '' === $url ) {
					continue;
				}
				if ( ! preg_match( '#^https?://\S+$#i', $url ) ) {
					throw ApiException::invalid( 'invalid_url', __( 'Vul bij elke video een volledige link in, beginnend met https://.', 'online-basketball-coach' ), [ 'field' => 'videos' ] );
				}
				$videos[] = [ 'url' => mb_substr( esc_url_raw( $url, [ 'http', 'https' ] ), 0, 500 ), 'title' => is_array( $v ) ? Input::str( $v, 'title', 120 ) : '' ];
			}
			$data['videos_json'] = $videos ? wp_json_encode( $videos ) : '';
		}
		$this->save_row( $m, $team, $data );
		$counted = [];
		if ( $data['block'] ) {
			$plan = new \OBC\Domain\Plans\SeasonPlanService( $this->ctx );
			foreach ( array_keys( array_filter( $goals ) ) as $code ) {
				try {
					$plan->set_evaluation( $tid, [ 'block' => $data['block'], 'goal' => $code, 'match' => 1 ] );
					$counted[] = $code;
				} catch ( ApiException $e ) {
					continue; // not a goal of that block (or no season plan): only kept with the match
				}
			}
		}
		return $this->team( $tid ) + [ 'counted' => $counted ];
	}

	/** POST wedstrijden/{id}/bestanden (file, title): a file with the match, such as the score sheet. At most 20. */
	public function add_file( int $match_id, array $in, ?array $file ): array {
		[ $m, $team ] = $this->writable_match( $match_id );
		if ( ! $file || empty( $file['name'] ) ) {
			throw ApiException::invalid( 'no_file', __( 'Kies een bestand.', 'online-basketball-coach' ) );
		}
		$row   = $this->row_of( $m );
		$files = $row ? self::files_of( $row ) : [];
		if ( count( $files ) >= 20 ) {
			throw ApiException::invalid( 'too_many', __( 'Bij een wedstrijd passen hoogstens 20 bestanden.', 'online-basketball-coach' ) );
		}
		$st      = AttachmentStore::store( $this->ctx->club, $file );
		$u       = $this->ctx->user ? get_userdata( $this->ctx->user ) : null;
		$files[] = $st + [
			'n'     => $files ? max( array_column( $files, 'n' ) ) + 1 : 1,
			'kind'  => 'file',
			'title' => Input::str( $in, 'title', 160 ) ?: $st['filename'],
			'by'    => $u ? $u->display_name : '',
			'at'    => current_time( 'mysql', true ),
		];
		$this->save_row( $m, $team, [ 'files_json' => wp_json_encode( $files ) ] );
		return $this->team( (int) $m['team_id'] );
	}

	/** DELETE wedstrijden/{id}/bestanden/{n}. */
	public function remove_file( int $match_id, int $n ): array {
		[ $m, $team ] = $this->writable_match( $match_id );
		$row   = $this->row_of( $m );
		$files = $row ? self::files_of( $row ) : [];
		$hit   = current( array_filter( $files, static fn( $f ) => (int) $f['n'] === $n ) );
		if ( ! $hit ) {
			throw ApiException::not_found();
		}
		AttachmentStore::remove( $this->ctx->club, $hit );
		$files = array_values( array_filter( $files, static fn( $f ) => (int) $f['n'] !== $n ) );
		$this->save_row( $m, $team, [ 'files_json' => $files ? wp_json_encode( $files ) : '' ] );
		return $this->team( (int) $m['team_id'] );
	}

	/** GET wedstrijden/{id}/bestanden/{n}: the file, for everyone who may see the team's matches. */
	public function file( int $match_id, int $n, bool $inline = false ): void {
		$this->ctx->need( 'team.read' );
		$m = $this->ctx->repo( 'matches' )->get( $match_id );
		if ( empty( $m['team_id'] ) ) {
			throw ApiException::not_found();
		}
		$row = $this->row_of( $m );
		$hit = $row ? current( array_filter( self::files_of( $row ), static fn( $f ) => (int) $f['n'] === $n ) ) : null;
		if ( ! $hit ) {
			throw ApiException::not_found();
		}
		AttachmentStore::stream( $this->ctx->club, $hit, $inline );
	}

	/** Standings of the competitions an NBB team plays in (regular first, the latest half first). */
	private function team_standings( int $nbb_team ): array {
		global $wpdb;
		$comps = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT comp FROM ' . Db::table( 'matches' ) . ' WHERE club_id = %d AND nbb_team = %d', $this->ctx->club, $nbb_team ) ) ?: []; // phpcs:ignore
		if ( ! $comps ) {
			return [];
		}
		$in   = implode( ',', array_map( 'intval', $comps ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'standings' ) . " WHERE club_id = %d AND comp IN ($in)", $this->ctx->club ), ARRAY_A ) ?: []; // phpcs:ignore
		$out  = [];
		foreach ( $rows as $r ) {
			$list = json_decode( (string) $r['rows_json'], true ) ?: [];
			foreach ( $list as &$l ) {
				$l['us'] = (int) $l['nbb'] === $nbb_team;
			}
			unset( $l );
			$out[] = [ 'comp' => (int) $r['comp'], 'name' => $r['comp_name'], 'kind' => $r['kind'], 'half' => $r['half'], 'done' => (bool) $r['done'], 'changed_at' => $r['changed_at'], 'rows' => $list ];
		}
		usort( $out, static fn( $a, $b ) => [ 'Beker' === $a['kind'], $a['done'], -$a['comp'] ] <=> [ 'Beker' === $b['kind'], $b['done'], -$b['comp'] ] );
		return $out;
	}

	private function team_names(): array {
		global $wpdb;
		$out = [];
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM ' . Db::table( 'teams' ) . ' WHERE club_id = %d', $this->ctx->club ), ARRAY_A ) ?: [] as $r ) { // phpcs:ignore
			$out[ (int) $r['id'] ] = (string) $r['name'];
		}
		return $out;
	}

	private function brief(): array {
		$nbb = self::nbb( $this->ctx->club );
		return [ 'linked' => ! empty( $nbb['id'] ), 'synced_at' => $nbb['synced_at'] ?? null, 'error' => $nbb['error'] ?? null ];
	}

	public static function present( array $r, array $names = [] ): array {
		$home   = (bool) $r['is_home'];
		$played = (bool) $r['played'];
		$us     = $played ? (int) ( $home ? $r['score_home'] : $r['score_away'] ) : null;
		$them   = $played ? (int) ( $home ? $r['score_away'] : $r['score_home'] ) : null;
		return [
			'id'        => (int) $r['id'],
			'team_id'   => $r['team_id'] ? (int) $r['team_id'] : null,
			'team'      => $r['team_id'] ? ( $names[ (int) $r['team_id'] ] ?? null ) : null,
			'our_name'  => $home ? $r['home_name'] : $r['away_name'],
			'nbb_team'  => (int) $r['nbb_team'],
			'nbb_match' => (int) $r['nbb_match'],
			'starts_at' => $r['starts_at'],
			'is_home'   => $home,
			'home'      => $r['home_name'],
			'away'      => $r['away_name'],
			'opponent'  => $r['opponent'],
			'logo'      => $r['opponent_logo'] ?: null,
			'location'  => $r['location'],
			'city'      => $r['city'],
			'field'     => $r['field'],
			'played'    => $played,
			'score_home' => null === $r['score_home'] ? null : (int) $r['score_home'],
			'score_away' => null === $r['score_away'] ? null : (int) $r['score_away'],
			'us'        => $us,
			'them'      => $them,
			'result'    => $played ? ( $us > $them ? 'won' : ( $us < $them ? 'lost' : 'draw' ) ) : null,
			'comp_name' => $r['comp_name'],
			'kind'      => $r['kind'],
		];
	}
}
