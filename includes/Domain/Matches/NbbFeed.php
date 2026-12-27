<?php
/**
 * The NBB database (db.basketball.nl/db/json): clubs, the teams of a club with their competitions, and per competition
 * the standing and the matches. Read-only, over https, with a short timeout; a failed call returns null.
 * Tests answer the calls with the filter pre_http_request.
 *
 * @package OBC
 */

declare( strict_types=1 );

namespace OBC\Domain\Matches;

defined( 'ABSPATH' ) || exit;

final class NbbFeed {

	public const BASE    = 'https://db.basketball.nl/db/json/';
	public const TIMEOUT = 15;
	/** Transient with the club list (one day). */
	public const CLUBS = 'obc_nbb_clubs';

	/** Decoded json of one call, or null. */
	public static function get( string $path, array $args = [] ): ?array {
		$url = self::BASE . $path . ( $args ? '?' . http_build_query( $args ) : '' );
		$res = wp_remote_get( $url, [ 'timeout' => self::TIMEOUT, 'redirection' => 2, 'headers' => [ 'Accept' => 'application/json' ] ] );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : null;
	}

	/** All clubs: [[id, sportlink, name, city, logo]]. */
	public static function clubs(): array {
		$cached = get_transient( self::CLUBS );
		if ( is_array( $cached ) && $cached ) {
			return $cached;
		}
		$out = [];
		foreach ( (array) ( self::get( 'club.pl' )['clubs'] ?? [] ) as $c ) {
			if ( ! is_array( $c ) || empty( $c['id'] ) ) {
				continue;
			}
			$out[] = [
				'id'        => (int) $c['id'],
				'sportlink' => strtoupper( trim( (string) ( $c['sportlink'] ?? '' ) ) ),
				'name'      => trim( (string) ( $c['naam'] ?? '' ) ),
				'city'      => trim( (string) ( $c['plaats'] ?? '' ) ),
				'logo'      => esc_url_raw( (string) ( $c['logo'] ?? '' ) ),
			];
		}
		if ( $out ) {
			set_transient( self::CLUBS, $out, DAY_IN_SECONDS );
		}
		return $out;
	}

	public static function club( int $id ): ?array {
		foreach ( self::clubs() as $c ) {
			if ( $c['id'] === $id ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * The NBB club for a federation number ("bondsnummer", the Sportlink code such as D4P4C5D, or the NBB number itself),
	 * else for a name that matches one club exactly (case and "BV"/"BC" ignored).
	 */
	public static function find( string $ref, string $name = '' ): ?array {
		$ref   = strtoupper( trim( $ref ) );
		$clubs = self::clubs();
		if ( '' !== $ref ) {
			foreach ( $clubs as $c ) {
				if ( ( '' !== $c['sportlink'] && $c['sportlink'] === $ref ) || ( ctype_digit( $ref ) && $c['id'] === (int) $ref ) ) {
					return $c;
				}
			}
		}
		$key = self::name_key( $name );
		if ( '' === $key ) {
			return null;
		}
		$hits = array_values( array_filter( $clubs, static fn( $c ) => self::name_key( $c['name'] ) === $key ) );
		return 1 === count( $hits ) ? $hits[0] : null;
	}

	/** Clubs whose name or city contains the words of $q (at most 20). */
	public static function search( string $q ): array {
		$words = array_filter( preg_split( '/\s+/', mb_strtolower( trim( $q ) ) ) ?: [] );
		if ( ! $words ) {
			return [];
		}
		$out = [];
		foreach ( self::clubs() as $c ) {
			$hay = mb_strtolower( $c['name'] . ' ' . $c['city'] . ' ' . $c['sportlink'] );
			foreach ( $words as $w ) {
				if ( false === strpos( $hay, $w ) ) {
					continue 2;
				}
			}
			$out[] = $c;
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return $out;
	}

	public static function name_key( string $name ): string {
		$n = mb_strtolower( trim( $name ) );
		$n = (string) preg_replace( '/\((demo|test)\)|\b(bv|bc|b\.v\.|b\.c\.|basketbal(l)?(vereniging|club)?|vereniging|de)\b/u', ' ', $n );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $n ) );
	}

	/** Teams of a club with their competitions: [nbb team id => [id, name, comps => [[comp, half, kind]]]], and the season ("2026-2027"). */
	public static function teams( int $club ): ?array {
		$data = self::get( 'team.pl', [ 'clb_ID' => $club ] );
		if ( null === $data ) {
			return null;
		}
		$out = [];
		foreach ( (array) ( $data['teams'] ?? [] ) as $t ) {
			if ( ! is_array( $t ) || empty( $t['id'] ) || empty( $t['comp_id'] ) ) {
				continue;
			}
			$id = (int) $t['id'];
			$out[ $id ]            ??= [ 'id' => $id, 'name' => trim( (string) ( $t['naam'] ?? '' ) ), 'comps' => [] ];
			$out[ $id ]['comps'][]   = [ 'comp' => (int) $t['comp_id'], 'half' => (string) ( $t['helft'] ?? '' ), 'kind' => (string) ( $t['soort'] ?? '' ) ];
		}
		return [ 'season' => (string) ( $data['seizoen'] ?? '' ), 'teams' => $out ];
	}

	public static function standing( int $comp ): ?array {
		return self::get( 'stand.pl', [ 'cmp_ID' => $comp ] );
	}

	public static function matches( int $comp ): ?array {
		return self::get( 'wedstrijd.pl', [ 'cmp_ID' => $comp ] );
	}
}
