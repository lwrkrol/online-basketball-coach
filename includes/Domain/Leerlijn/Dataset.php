<?php
namespace OBC\Domain\Leerlijn;

defined( 'ABSPATH' ) || exit;

/**
 * The leerlijn workbook (OBC_leerlijn_v3.xlsx) → a dataset, with a check report.
 *
 * Dataset: themes (T01–T12), goals (L001–L037, one theme each, phase per age), skills (stable source IDs such as
 * DRI-007, one goal each, phase per age, candidate principle IDs), principles (1–23 with coach language and phase per
 * age), cross principles and age groups. Phases are A (aanleren), T (toepassen), V (verbeteren) or null.
 *
 * Errors block publication (unknown codes, broken references, wide and long tables that differ, a goal phase that does
 * not follow from its skills); warnings (other counts than expected) are shown in the preview.
 */
final class Dataset {

	public const AGES   = [ 'U10', 'U12', 'U14', 'U16', 'U18', 'U20' ];
	public const PHASES = [ 'A', 'T', 'V' ];
	public const ORDER  = [ 'A' => 0, 'T' => 1, 'V' => 2 ];
	/** Counts of version 3.0; another number is a warning, not an error. */
	public const EXPECT = [ 'themes' => 12, 'goals' => 37, 'skills' => 269, 'principles' => 23, 'cross' => 4 ];

	private array $errors   = [];
	private array $warnings = [];

	/** @return array{data: array, errors: string[], warnings: string[], counts: array} */
	public static function from_sheets( array $sheets ): array {
		$me = new self();
		$data = $me->build( $sheets );
		return [ 'data' => $data, 'errors' => $me->errors, 'warnings' => $me->warnings, 'counts' => self::counts( $data ) ];
	}

	public static function counts( array $d ): array {
		$n = static fn( string $k ) => count( (array) ( $d[ $k ] ?? [] ) );
		$active = [];
		foreach ( self::AGES as $i => $a ) {
			$active[ $a ] = [
				'goals'      => count( array_filter( (array) ( $d['goals'] ?? [] ), static fn( $g ) => ! empty( $g['ages'][ $a ] ) ) ),
				'skills'     => count( array_filter( (array) ( $d['skills'] ?? [] ), static fn( $s ) => ! empty( $s['ages'][ $a ] ) ) ),
				'principles' => count( array_filter( (array) ( $d['principles'] ?? [] ), static fn( $p ) => ! empty( $p['ages'][ $a ] ) ) ),
			];
		}
		return [ 'themes' => $n( 'themes' ), 'goals' => $n( 'goals' ), 'skills' => $n( 'skills' ), 'principles' => $n( 'principles' ), 'cross' => $n( 'cross' ), 'per_age' => $active ];
	}

	private function err( string $m ): void {
		if ( count( $this->errors ) < 60 ) {
			$this->errors[] = $m;
		}
	}

	/** Rows of a sheet as assoc arrays keyed by (lower case) header; null when the sheet is missing. */
	private function table( array $sheets, string $name, array $need ): ?array {
		$found = null;
		foreach ( $sheets as $k => $rows ) {
			if ( mb_strtolower( trim( (string) $k ) ) === mb_strtolower( $name ) ) {
				$found = $rows;
			}
		}
		if ( null === $found ) {
			/* translators: %s: sheet name */
			$this->err( sprintf( __( 'Werkblad "%s" ontbreekt.', 'online-basketball-coach' ), $name ) );
			return null;
		}
		$head = array_map( static fn( $h ) => mb_strtolower( trim( (string) $h ) ), (array) ( $found[0] ?? [] ) );
		foreach ( $need as $h ) {
			if ( ! in_array( mb_strtolower( $h ), $head, true ) ) {
				/* translators: 1: column name, 2: sheet name */
				$this->err( sprintf( __( 'Kolom "%1$s" ontbreekt in werkblad "%2$s".', 'online-basketball-coach' ), $h, $name ) );
				return null;
			}
		}
		$out = [];
		foreach ( array_slice( $found, 1 ) as $n => $r ) {
			if ( ! array_filter( (array) $r, static fn( $v ) => null !== $v && '' !== $v ) ) {
				continue;
			}
			$row = [ '_row' => $n + 2 ];
			foreach ( $head as $i => $h ) {
				if ( '' !== $h ) {
					$row[ $h ] = $r[ $i ] ?? null;
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	private function phase( $v, string $where ): ?string {
		if ( null === $v || '' === $v ) {
			return null;
		}
		$p = strtoupper( trim( (string) $v ) );
		if ( ! in_array( $p, self::PHASES, true ) ) {
			/* translators: 1: value, 2: place */
			$this->err( sprintf( __( 'Onbekende fase "%1$s" bij %2$s (alleen A, T, V of leeg).', 'online-basketball-coach' ), (string) $v, $where ) );
			return null;
		}
		return $p;
	}

	private function ages( array $row, string $where ): array {
		$out = [];
		foreach ( self::AGES as $a ) {
			$out[ $a ] = $this->phase( $row[ mb_strtolower( $a ) ] ?? null, $where . ' ' . $a );
		}
		return $out;
	}

	private function build( array $sheets ): array {
		$d = [ 'themes' => [], 'goals' => [], 'skills' => [], 'principles' => [], 'cross' => [], 'ages' => [], 'label' => '' ];

		foreach ( (array) $this->table( $sheets, 'Start', [ 'Onderdeel', 'Uitleg' ] ) as $r ) {
			if ( 'versie' === mb_strtolower( (string) $r['onderdeel'] ) ) {
				$d['label'] = mb_substr( (string) $r['uitleg'], 0, 120 );
			}
		}
		foreach ( (array) $this->table( $sheets, 'Leeftijden', [ 'Leeftijd', 'Jaren (circa)', 'Ontwikkelingsaccent' ] ) as $r ) {
			if ( in_array( (string) $r['leeftijd'], self::AGES, true ) ) {
				$d['ages'][] = [ 'code' => (string) $r['leeftijd'], 'years' => (string) $r['jaren (circa)'], 'accent' => (string) $r['ontwikkelingsaccent'] ];
			}
		}
		foreach ( (array) $this->table( $sheets, 'Themas', [ 'theme_id', 'Thema', 'Volgorde' ] ) as $r ) {
			$code = (string) $r['theme_id'];
			if ( ! preg_match( '/^T\d{2}$/', $code ) || isset( $d['themes'][ $code ] ) ) {
				/* translators: 1: code, 2: row */
				$this->err( sprintf( __( 'Ongeldige of dubbele thema-code "%1$s" (Themas, rij %2$d).', 'online-basketball-coach' ), $code, $r['_row'] ) );
				continue;
			}
			$d['themes'][ $code ] = [ 'code' => $code, 'name' => mb_substr( (string) $r['thema'], 0, 80 ), 'sort' => (int) $r['volgorde'] ];
		}
		foreach ( (array) $this->table( $sheets, 'Leerdoelen', array_merge( [ 'goal_id', 'theme_id', 'Leerdoel' ], self::AGES ) ) as $r ) {
			$code = (string) $r['goal_id'];
			if ( ! preg_match( '/^L\d{3}$/', $code ) || isset( $d['goals'][ $code ] ) ) {
				/* translators: 1: code, 2: row */
				$this->err( sprintf( __( 'Ongeldige of dubbele leerdoel-code "%1$s" (Leerdoelen, rij %2$d).', 'online-basketball-coach' ), $code, $r['_row'] ) );
				continue;
			}
			if ( ! isset( $d['themes'][ (string) $r['theme_id'] ] ) ) {
				/* translators: 1: goal, 2: theme */
				$this->err( sprintf( __( 'Leerdoel %1$s verwijst naar onbekend thema %2$s.', 'online-basketball-coach' ), $code, (string) $r['theme_id'] ) );
			}
			$d['goals'][ $code ] = [ 'code' => $code, 'theme' => (string) $r['theme_id'], 'name' => mb_substr( (string) $r['leerdoel'], 0, 160 ), 'ages' => $this->ages( $r, $code ) ];
		}
		$pcol = null;
		foreach ( (array) $this->table( $sheets, 'Vaardigheden', array_merge( [ 'skill_id', 'Categorie', 'Vaardigheid', 'theme_id', 'goal_id' ], self::AGES ) ) as $r ) {
			$pcol ??= current( array_filter( array_keys( $r ), static fn( $k ) => str_starts_with( (string) $k, 'principe' ) ) ) ?: '';
			$code = (string) $r['skill_id'];
			if ( ! preg_match( '/^[A-Z]{3}-\d{3}$/', $code ) || isset( $d['skills'][ $code ] ) ) {
				/* translators: 1: code, 2: row */
				$this->err( sprintf( __( 'Ongeldige of dubbele vaardigheid-ID "%1$s" (Vaardigheden, rij %2$d).', 'online-basketball-coach' ), $code, $r['_row'] ) );
				continue;
			}
			$goal = (string) $r['goal_id'];
			if ( ! isset( $d['goals'][ $goal ] ) ) {
				/* translators: 1: skill, 2: goal */
				$this->err( sprintf( __( 'Vaardigheid %1$s verwijst naar onbekend leerdoel %2$s.', 'online-basketball-coach' ), $code, $goal ) );
			} elseif ( $d['goals'][ $goal ]['theme'] !== (string) $r['theme_id'] ) {
				/* translators: 1: skill, 2: goal */
				$this->err( sprintf( __( 'Vaardigheid %1$s heeft een ander thema dan leerdoel %2$s.', 'online-basketball-coach' ), $code, $goal ) );
			}
			$d['skills'][ $code ] = [ 'code' => $code, 'cat' => mb_substr( (string) $r['categorie'], 0, 60 ), 'name' => mb_substr( (string) $r['vaardigheid'], 0, 120 ), 'goal' => $goal, 'pr' => mb_substr( (string) ( $pcol ? $r[ $pcol ] : '' ), 0, 60 ), 'ages' => $this->ages( $r, $code ) ];
		}
		foreach ( (array) $this->table( $sheets, 'Spelprincipes', array_merge( [ 'principle_id', 'Spelmoment', 'Spelprincipe', 'Eenvoudige coachtaal' ], self::AGES ) ) as $r ) {
			$id = (int) $r['principle_id'];
			if ( $id < 1 || $id > 99 || isset( $d['principles'][ $id ] ) ) {
				/* translators: %d: row */
				$this->err( sprintf( __( 'Ongeldig of dubbel principe-ID (Spelprincipes, rij %d).', 'online-basketball-coach' ), $r['_row'] ) );
				continue;
			}
			$d['principles'][ $id ] = [ 'id' => $id, 'moment' => (string) $r['spelmoment'], 'name' => (string) $r['spelprincipe'], 'coach' => (string) $r['eenvoudige coachtaal'], 'ex' => (string) ( $r['voorbeelden'] ?? '' ), 'ages' => $this->ages( $r, (string) $id ) ];
		}
		foreach ( (array) $this->table( $sheets, 'Overkoepelend', [ 'Spelprincipe', 'Toepassing' ] ) as $r ) {
			$d['cross'][] = [ 'name' => (string) $r['spelprincipe'], 'text' => (string) $r['toepassing'] ];
		}

		// Long tables must equal the wide ones.
		$long = [ 'Skill_age' => [ 'skill_id', 'skills' ], 'Goal_age' => [ 'goal_id', 'goals' ], 'Principle_age' => [ 'principle_id', 'principles' ] ];
		foreach ( $long as $sheet => [ $key, $set ] ) {
			$rows = $this->table( $sheets, $sheet, [ $key, 'age_code', 'phase' ] );
			if ( null === $rows ) {
				continue;
			}
			$seen = [];
			$bad  = 0;
			foreach ( $rows as $r ) {
				$obj = 'principles' === $set ? (int) $r[ $key ] : (string) $r[ $key ];
				$age = (string) $r['age_code'];
				if ( ! isset( $d[ $set ][ $obj ] ) || ! in_array( $age, self::AGES, true ) || isset( $seen[ $obj . '|' . $age ] ) ) {
					$bad++;
					continue;
				}
				$seen[ $obj . '|' . $age ] = true;
				if ( $this->phase( $r['phase'], $sheet . ' ' . $obj . ' ' . $age ) !== $d[ $set ][ $obj ]['ages'][ $age ] ) {
					$bad++;
				}
			}
			$missing = count( $d[ $set ] ) * count( self::AGES ) - count( $seen );
			if ( $bad || $missing ) {
				/* translators: 1: sheet, 2: number of differences */
				$this->err( sprintf( __( 'Werkblad %1$s wijkt af van de brede tabel (%2$d verschillen). Pas de lange tabel aan en maak de brede opnieuw.', 'online-basketball-coach' ), $sheet, $bad + $missing ) );
			}
		}

		// A goal's phase is the least advanced phase of its active skills.
		foreach ( $d['goals'] as $code => $g ) {
			foreach ( self::AGES as $a ) {
				$ph = array_values( array_filter( array_map( static fn( $s ) => $s['goal'] === $code ? $s['ages'][ $a ] : null, $d['skills'] ) ) );
				usort( $ph, static fn( $x, $y ) => self::ORDER[ $x ] <=> self::ORDER[ $y ] );
				$want = $ph[0] ?? null;
				if ( $want !== $g['ages'][ $a ] ) {
					/* translators: 1: goal, 2: age, 3: phase in file, 4: phase from skills */
					$this->err( sprintf( __( 'Leerdoel %1$s %2$s: fase %3$s in het bestand, maar uit de vaardigheden volgt %4$s.', 'online-basketball-coach' ), $code, $a, $g['ages'][ $a ] ?? '–', $want ?? '–' ) );
				}
			}
		}
		foreach ( $d['themes'] as $code => $t ) {
			if ( ! array_filter( $d['goals'], static fn( $g ) => $g['theme'] === $code ) ) {
				/* translators: %s: theme */
				$this->warnings[] = sprintf( __( 'Thema %s heeft geen leerdoelen.', 'online-basketball-coach' ), $t['name'] );
			}
		}
		foreach ( self::EXPECT as $k => $n ) {
			if ( count( $d[ $k ] ) !== $n ) {
				/* translators: 1: number found, 2: what, 3: number expected */
				$this->warnings[] = sprintf( __( '%1$d %2$s gevonden; versie 3.0 had er %3$d.', 'online-basketball-coach' ), count( $d[ $k ] ), $k, $n );
			}
		}
		uasort( $d['themes'], static fn( $a, $b ) => $a['sort'] <=> $b['sort'] ?: strcmp( $a['code'], $b['code'] ) );
		return [
			'label'      => $d['label'],
			'ages'       => $d['ages'],
			'themes'     => array_values( $d['themes'] ),
			'goals'      => array_values( $d['goals'] ),
			'skills'     => array_values( $d['skills'] ),
			'principles' => array_values( $d['principles'] ),
			'cross'      => $d['cross'],
		];
	}
}
