<?php
namespace OBC\Domain\Leerlijn;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;

defined( 'ABSPATH' ) || exit;

/**
 * The coach card per age (fase 5b of the U12 runbook evaluation): one A4 per block with what the coach does in every
 * training. The fixed texts per age come with the plugin (data/leerlijn/coachkaart.json); the platform administrator
 * can change them in Leerlijn beheren → Coachkaart (option obc_coachcard, per age; an age that equals the plugin is
 * not stored). The example of a skill on the card is made in the app from the goals of the block.
 */
final class CoachCard {

	public const OPTION = 'obc_coachcard';
	public const ROWS   = [ 'techniek', 'spelinzicht', 'bewegen', 'zelfvertrouwen', 'samenspel' ];
	private const TEXT  = [ 'intro' => 600, 'wel' => 300, 'niet' => 300, 'bijsturen' => 600 ];

	private static ?array $bundled = null;

	/** The texts of the plugin per age. */
	public static function bundled(): array {
		if ( null === self::$bundled ) {
			$f    = OBC_DIR . 'data/leerlijn/coachkaart.json';
			$d    = is_readable( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : null; // phpcs:ignore
			$out  = [];
			foreach ( Dataset::AGES as $age ) {
				$out[ $age ] = self::clean( is_array( $d[ $age ] ?? null ) ? $d[ $age ] : [] );
			}
			self::$bundled = $out;
		}
		return self::$bundled;
	}

	/** The texts for an age (changed by the platform administrator, else the plugin's); null for an age outside the leerlijn. */
	public static function texts( ?string $age ): ?array {
		if ( ! $age || ! in_array( $age, Dataset::AGES, true ) ) {
			return null;
		}
		$own = get_option( self::OPTION, [] );
		return is_array( $own ) && is_array( $own[ $age ] ?? null ) ? self::clean( $own[ $age ] ) : self::bundled()[ $age ];
	}

	/** Plain texts in the expected shape: {intro, wel, niet, bijsturen, rows{5}, ik{pillar: [4 sentences]}}. */
	public static function clean( array $in ): array {
		$str = static fn( $v, int $max ): string => is_scalar( $v ) ? mb_substr( trim( wp_strip_all_tags( (string) $v ) ), 0, $max ) : '';
		$out = [];
		foreach ( self::TEXT as $k => $max ) {
			$out[ $k ] = $str( $in[ $k ] ?? '', $max );
		}
		$out['rows'] = [];
		foreach ( self::ROWS as $k ) {
			$out['rows'][ $k ] = $str( $in['rows'][ $k ] ?? '', 400 );
		}
		$out['ik'] = [];
		foreach ( Pillars::KEYS as $k ) {
			$list = is_array( $in['ik'][ $k ] ?? null ) ? array_values( $in['ik'][ $k ] ) : [];
			$out['ik'][ $k ] = array_map( static fn( $i ) => $str( $list[ $i ] ?? '', 200 ), [ 0, 1, 2, 3 ] );
		}
		return $out;
	}

	/** The player's sentence of a pillar for a block (blocks after the fourth use the last one that is filled in). */
	public static function ik( array $texts, string $pillar, int $block ): string {
		$list = $texts['ik'][ $pillar ] ?? [];
		for ( $i = min( 3, max( 0, $block - 1 ) ); $i >= 0; $i-- ) {
			if ( '' !== ( $list[ $i ] ?? '' ) ) {
				return $list[ $i ];
			}
		}
		return '';
	}

	/* ---------- Leerlijn beheren → Coachkaart ---------- */

	/** GET leerlijn/beheer/coachkaart: per age the texts, whether they were changed, and the names of rows and pillars. */
	public static function view(): array {
		LeerlijnEditor::need();
		$own   = get_option( self::OPTION, [] );
		$ages  = [];
		foreach ( Dataset::AGES as $age ) {
			$ages[ $age ] = [ 'texts' => self::texts( $age ), 'own' => is_array( $own ) && isset( $own[ $age ] ) ];
		}
		return [ 'ages' => $ages, 'pillars' => Pillars::all() ];
	}

	/** PUT leerlijn/beheer/coachkaart {age, texts|null}: change the texts of an age; null (or equal to the plugin) restores them. */
	public static function save( array $in ): array {
		LeerlijnEditor::need();
		$age = (string) ( $in['age'] ?? '' );
		if ( ! in_array( $age, Dataset::AGES, true ) ) {
			throw ApiException::invalid( 'invalid_age', __( 'Kies een leeftijd.', 'online-basketball-coach' ), [ 'field' => 'age' ] );
		}
		$own = get_option( self::OPTION, [] );
		$own = is_array( $own ) ? $own : [];
		$new = is_array( $in['texts'] ?? null ) ? self::clean( $in['texts'] ) : null;
		if ( null === $new || self::bundled()[ $age ] === $new ) {
			unset( $own[ $age ] );
		} else {
			$own[ $age ] = $new;
		}
		$own ? update_option( self::OPTION, $own, false ) : delete_option( self::OPTION );
		AuditLogger::log( null, 'leerlijn.coachcard', 'leerlijn', null, [ 'age' => $age ] );
		return self::view();
	}
}
