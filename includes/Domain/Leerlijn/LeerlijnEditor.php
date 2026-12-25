<?php
namespace OBC\Domain\Leerlijn;

use OBC\Domain\Plans\SkillMedia;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Editing the leerlijn in the app (site administrator only; the Excel workbook is only used for the first install). Work happens in one draft version: it starts as a
 * copy of the published version, is saved as a whole and checked on every save, and is published like an imported
 * workbook. Goal phases are not edited: they follow from the skills (least advanced phase per age).
 *
 * Removed goals and skills can be merged into another one ("moves": old code → new code). On publishing, the coaches'
 * exercises, trainings and season plans that use the old code get the new one.
 */
final class LeerlijnEditor {

	private const MAX_ITEMS = 2000;

	public static function need(): void {
		if ( ! Policy::is_platform_admin( get_current_user_id() ) ) {
			throw ApiException::forbidden();
		}
	}

	/** GET leerlijn/beheer */
	public static function view(): array {
		self::need();
		$cur   = Leerlijn::current();
		$draft = self::draft();
		return [
			'published' => $cur ? [ 'id' => $cur['id'], 'label' => $cur['label'], 'published_at' => $cur['published_at'], 'data' => $cur['data'], 'counts' => Dataset::counts( $cur['data'] ) ] : null,
			'draft'     => $draft ? self::draft_out( $draft ) : null,
			'versions'  => array_map( static fn( $v ) => array_diff_key( $v, [ 'report' => 1, 'sha256' => 1 ] ) + [ 'counts' => $v['report']['counts'] ?? null ], Leerlijn::versions() ),
			'usage'     => self::usage( $cur ? $cur['data'] : [] ),
			'fresh'     => self::fresh_start_allowed(),
			'bundled'   => self::bundled_out(),
		];
	}

	/** POST leerlijn/beheer/concept: a draft from the published version (or the draft that is already there). */
	public static function start(): array {
		self::need();
		if ( ! self::draft() ) {
			$cur = Leerlijn::current();
			if ( ! $cur ) {
				throw ApiException::invalid( 'no_leerlijn', __( 'Er is nog geen gepubliceerde leerlijn om van uit te gaan. Neem eerst de leerlijn uit de plugin over.', 'online-basketball-coach' ) );
			}
			$data          = $cur['data'];
			$data['label'] = self::next_label( (string) $cur['label'] );
			self::insert( $data, '' );
		}
		return self::view();
	}

	/** PUT leerlijn/beheer/concept {data}: saves the whole draft; returns the check and the changes. */
	public static function save( array $in ): array {
		self::need();
		$draft = self::draft();
		if ( ! $draft ) {
			throw ApiException::invalid( 'no_draft', __( 'Er is geen concept. Maak eerst een concept.', 'online-basketball-coach' ) );
		}
		$raw = $in['data'] ?? null;
		if ( is_string( $raw ) ) {
			$raw = json_decode( wp_unslash( $raw ), true );
		}
		if ( ! is_array( $raw ) ) {
			throw ApiException::invalid( 'invalid', __( 'De leerlijn ontbreekt.', 'online-basketball-coach' ) );
		}
		$res = self::check( $raw );
		global $wpdb;
		$wpdb->update(
			Leerlijn::table(),
			[
				'label'  => mb_substr( $res['data']['label'] ?: (string) $draft['label'], 0, 120 ),
				'data'   => wp_json_encode( $res['data'] ),
				'report' => wp_json_encode( self::report( $res ) ),
			],
			[ 'id' => (int) $draft['id'] ]
		);
		return self::view();
	}

	/** DELETE leerlijn/beheer/concept */
	public static function discard(): array {
		self::need();
		$draft = self::draft();
		if ( $draft ) {
			Leerlijn::delete_draft( (int) $draft['id'] );
		}
		return self::view();
	}

	/** Starting over is for the demo site only (a filter can allow it elsewhere, e.g. in tests). */
	public static function fresh_start_allowed(): bool {
		return (bool) apply_filters( 'obc_leerlijn_fresh_start', false );
	}

	/**
	 * POST leerlijn/beheer/opnieuw-beginnen {sure: "RESET"}: every version and the draft go, the standard season planning
	 * and the way of working go back to the plugin's, and the leerlijn that ships with the plugin is read in and published
	 * again: as if the plugin was just installed. What clubs have (exercises, plannings, trainings) stays.
	 */
	public static function fresh_start( array $in ): array {
		self::need();
		if ( ! self::fresh_start_allowed() ) {
			throw ApiException::forbidden();
		}
		if ( 'RESET' !== trim( (string) ( is_scalar( $in['sure'] ?? '' ) ? $in['sure'] : '' ) ) ) {
			throw ApiException::invalid( 'not_sure', __( 'Typ RESET om opnieuw te beginnen.', 'online-basketball-coach' ) );
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Leerlijn::table() ); // phpcs:ignore
		Leerlijn::forget();
		Leerlijn::install_bundled();
		Leerlijn::forget();
		AuditLogger::log( null, 'leerlijn.fresh_start', 'leerlijn', 0, [] );
		if ( ! Leerlijn::current() ) {
			throw ApiException::invalid( 'no_bundled', __( 'De leerlijn uit de plugin kon niet worden ingelezen. Er staat nu geen leerlijn.', 'online-basketball-coach' ) );
		}
		return self::view();
	}

	/** POST leerlijn/beheer/publiceren: publishes the draft and carries merged codes over to the clubs. */
	public static function publish(): array {
		self::need();
		$draft = self::draft();
		if ( ! $draft ) {
			throw ApiException::invalid( 'no_draft', __( 'Er is geen concept om te publiceren.', 'online-basketball-coach' ) );
		}
		$res = self::check( $draft['data'] );
		if ( $res['errors'] ) {
			throw ApiException::invalid( 'has_errors', __( 'Het concept heeft nog fouten en kan niet worden gepubliceerd.', 'online-basketball-coach' ), [ 'errors' => $res['errors'] ] );
		}
		$moves = $res['data']['moves'] ?? [];
		unset( $res['data']['moves'] );
		global $wpdb;
		// The merges are kept with the version, for the export (the bundled exercises follow them).
		$wpdb->update( Leerlijn::table(), [ 'data' => wp_json_encode( $res['data'] ), 'report' => wp_json_encode( self::report( $res ) + [ 'moves' => $moves ] ) ], [ 'id' => (int) $draft['id'] ] );
		$moved = self::apply_moves( (array) ( $moves['goals'] ?? [] ), (array) ( $moves['skills'] ?? [] ), array_column( $res['data']['skills'], 'ages', 'code' ) );
		Leerlijn::publish( (int) $draft['id'] );
		AuditLogger::log( null, 'leerlijn.edited', 'leerlijn', (int) $draft['id'], [ 'moved' => $moved ] );
		return self::view() + [ 'moved' => $moved ];
	}

	/** POST leerlijn/beheer/versies/{id}/terugzetten: an earlier version becomes the published one again. */
	public static function restore( int $id ): array {
		self::need();
		$v = Leerlijn::version( $id );
		if ( ! $v || 'archived' !== $v['status'] ) {
			throw ApiException::not_found();
		}
		Leerlijn::publish( $id );
		return self::view();
	}

	/**
	 * GET leerlijn/beheer/export: the published leerlijn as a file, to ship as the plugin's standard leerlijn.
	 * With the merges made in the app (old code → code that is there now) and what is gone since the bundled leerlijn.
	 */
	public static function export(): array {
		self::need();
		$cur = Leerlijn::current();
		if ( ! $cur ) {
			throw ApiException::not_found();
		}
		$data  = $cur['data'];
		// Uploaded images only exist on this site; video links travel with the file.
		foreach ( $data['skills'] as &$sk ) {
			if ( isset( $sk['media'] ) ) {
				$sk['media'] = array_values( array_filter( $sk['media'], static fn( $m ) => 'video' === ( $m['k'] ?? '' ) ) );
				if ( ! $sk['media'] ) {
					unset( $sk['media'] );
				}
			}
		}
		unset( $sk );
		$have  = [
			'goals'  => array_flip( array_column( $data['goals'] ?? [], 'code' ) ),
			'skills' => array_flip( array_column( $data['skills'] ?? [], 'code' ) ),
		];
		$moves = [ 'goals' => [], 'skills' => [] ];
		foreach ( array_reverse( Leerlijn::versions() ) as $v ) { // oldest first
			foreach ( [ 'goals', 'skills' ] as $k ) {
				foreach ( (array) ( $v['report']['moves'][ $k ] ?? [] ) as $from => $to ) {
					$moves[ $k ][ (string) $from ] = (string) $to;
				}
			}
		}
		$out  = [ 'goals' => [], 'skills' => [] ];
		$gone = [ 'goals' => [], 'skills' => [] ];
		foreach ( [ 'goals', 'skills' ] as $k ) {
			foreach ( array_keys( $moves[ $k ] ) as $from ) {
				$to   = $moves[ $k ][ $from ];
				$seen = [ $from => true ];
				while ( isset( $moves[ $k ][ $to ] ) && ! isset( $seen[ $to ] ) ) { // a → b, b → c: a → c
					$seen[ $to ] = true;
					$to          = $moves[ $k ][ $to ];
				}
				if ( ! isset( $have[ $k ][ $from ] ) && isset( $have[ $k ][ $to ] ) ) {
					$out[ $k ][ $from ] = $to;
				}
			}
		}
		$bundled = self::bundled_codes();
		foreach ( [ 'goals', 'skills' ] as $k ) {
			foreach ( $bundled[ $k ] as $code ) {
				if ( ! isset( $have[ $k ][ $code ] ) && ! isset( $out[ $k ][ $code ] ) ) {
					$gone[ $k ][] = $code;
				}
			}
		}
		return [
			'format'       => 'tcm-leerlijn',
			'version'      => 1,
			'plugin'       => OBC_VERSION,
			'exported_at'  => gmdate( 'c' ),
			'label'        => $cur['label'],
			'published_at' => $cur['published_at'],
			'counts'       => Dataset::counts( $data ),
			'data'         => $data,
			'moves'        => [ 'goals' => (object) $out['goals'], 'skills' => (object) $out['skills'] ],
			'gone'         => $gone,
		];
	}

	/** Goal and skill codes of the leerlijn that ships with the plugin, with those it already merged or left out. */
	private static function bundled_codes(): array {
		$b = Leerlijn::bundled();
		if ( ! $b ) {
			return [ 'goals' => [], 'skills' => [] ];
		}
		$out = [];
		foreach ( [ 'goals', 'skills' ] as $k ) {
			$out[ $k ] = array_values( array_unique( array_merge( array_column( $b['data'][ $k ] ?? [], 'code' ), $b['gone'][ $k ], array_map( 'strval', array_keys( $b['moves'][ $k ] ?? [] ) ) ) ) );
		}
		return $out;
	}

	/** What the app shows about the leerlijn in the plugin: its name and size, and whether it is what the site has now. */
	private static function bundled_out(): ?array {
		$b = Leerlijn::bundled();
		if ( ! $b || $b['errors'] ) {
			return null;
		}
		$cur  = Leerlijn::current();
		$norm = static function ( array $d ): string {
			unset( $d['label'], $d['moves'] );
			return wp_json_encode( $d );
		};
		return [ 'label' => (string) $b['data']['label'], 'file' => $b['filename'], 'counts' => Dataset::counts( $b['data'] ), 'same' => $cur && $norm( self::check( $cur['data'] )['data'] ) === $norm( self::check( $b['data'] )['data'] ) ];
	}

	/**
	 * POST leerlijn/beheer/uit-plugin: the leerlijn that ships with the plugin becomes the concept, with its merged
	 * codes, so a site takes over the standard after an update. A concept that is there is replaced only with
	 * {replace: true}; its pictures and videos go along with the skills that stay.
	 */
	public static function from_plugin( array $in = [] ): array {
		self::need();
		$draft = self::draft();
		if ( $draft && empty( $in['replace'] ) ) {
			throw ApiException::invalid( 'has_draft', __( 'Er is al een concept. Publiceer het of gooi het weg en probeer het opnieuw.', 'online-basketball-coach' ) );
		}
		$b = Leerlijn::bundled();
		if ( ! $b || $b['errors'] ) {
			throw ApiException::invalid( 'no_bundled', __( 'De plugin heeft geen bruikbare leerlijn.', 'online-basketball-coach' ) );
		}
		// Pictures and videos added in the concept come first, then those of the published leerlijn.
		$data = self::keep_media( $b['data'], Leerlijn::current()['data'] ?? [] );
		if ( $draft ) {
			$data = self::keep_media( $data, $draft['data'] );
			Leerlijn::delete_draft( (int) $draft['id'] ); // the uploaded files stay: the new concept uses them
		}
		if ( $b['moves'] ) {
			$data['moves'] = $b['moves']; // check() keeps only merges from a code that is gone to one that exists
		}
		$id = self::insert( $data, $b['filename'] );
		AuditLogger::log( null, 'leerlijn.from_plugin', 'leerlijn', $id, [ 'label' => (string) $data['label'] ] );
		return self::view();
	}

	/**
	 * The images and video links the site gave its skills stay with every skill that keeps its code in the leerlijn
	 * from the plugin (in front of what $data already has, nothing twice). Skills that are gone or merged do not
	 * pass theirs on.
	 */
	public static function keep_media( array $data, array $site ): array {
		$had = [];
		foreach ( (array) ( $site['skills'] ?? [] ) as $k ) {
			$m = SkillEditor::clean_media( $k['media'] ?? [] );
			if ( $m && isset( $k['code'] ) ) {
				$had[ (string) $k['code'] ] = $m;
			}
		}
		foreach ( (array) ( $data['skills'] ?? [] ) as $i => $k ) {
			$code = (string) ( $k['code'] ?? '' );
			if ( ! isset( $had[ $code ] ) ) {
				continue;
			}
			$all = [];
			foreach ( array_merge( $had[ $code ], SkillEditor::clean_media( $k['media'] ?? [] ) ) as $m ) {
				$all[ $m['url'] ?? $m['path'] ] ??= $m;
			}
			$data['skills'][ $i ]['media'] = array_slice( array_values( $all ), 0, SkillMedia::MAX );
		}
		return $data;
	}

	/* ---------- checking ---------- */

	/**
	 * Cleans and checks a dataset from the editor. Goal phases are computed from the skills.
	 *
	 * @return array{data: array, errors: string[], warnings: string[], counts: array}
	 */
	public static function check( array $in ): array {
		$err  = [];
		$warn = [];
		$s    = static fn( $v, int $max ) => mb_substr( trim( sanitize_text_field( (string) ( is_scalar( $v ) ? $v : '' ) ) ), 0, $max );
		$ph   = static function ( $ages ): array {
			$out = [];
			foreach ( Dataset::AGES as $a ) {
				$p         = strtoupper( (string) ( is_array( $ages ) ? ( $ages[ $a ] ?? '' ) : '' ) );
				$out[ $a ] = in_array( $p, Dataset::PHASES, true ) ? $p : null;
			}
			return $out;
		};
		$list = static fn( $v ) => array_slice( array_values( array_filter( is_array( $v ) ? $v : [], 'is_array' ) ), 0, self::MAX_ITEMS );

		$d = [ 'label' => $s( $in['label'] ?? '', 120 ), 'ages' => [], 'themes' => [], 'goals' => [], 'skills' => [], 'principles' => [], 'cross' => [] ];

		$ages = array_column( $list( $in['ages'] ?? [] ), null, 'code' );
		foreach ( Dataset::AGES as $a ) {
			if ( isset( $ages[ $a ] ) ) {
				$d['ages'][] = [ 'code' => $a, 'years' => $s( $ages[ $a ]['years'] ?? '', 40 ), 'accent' => $s( $ages[ $a ]['accent'] ?? '', 400 ) ];
			}
		}

		$themes = [];
		foreach ( $list( $in['themes'] ?? [] ) as $n => $t ) {
			$code = (string) ( $t['code'] ?? '' );
			$name = $s( $t['name'] ?? '', 80 );
			if ( ! preg_match( '/^T\d{2}$/', $code ) || isset( $themes[ $code ] ) ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Ongeldige of dubbele thema-code "%s".', 'online-basketball-coach' ), $code );
				continue;
			}
			if ( '' === $name ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Thema %s heeft geen naam.', 'online-basketball-coach' ), $code );
			}
			$themes[ $code ] = [ 'code' => $code, 'name' => $name, 'sort' => $n + 1 ];
		}

		$goals = [];
		foreach ( $list( $in['goals'] ?? [] ) as $g ) {
			$code = (string) ( $g['code'] ?? '' );
			$name = $s( $g['name'] ?? '', 160 );
			if ( ! preg_match( '/^L\d{3}$/', $code ) || isset( $goals[ $code ] ) ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Ongeldige of dubbele leerdoel-code "%s".', 'online-basketball-coach' ), $code );
				continue;
			}
			if ( '' === $name ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Leerdoel %s heeft geen naam.', 'online-basketball-coach' ), $code );
			}
			$theme = (string) ( $g['theme'] ?? '' );
			if ( ! isset( $themes[ $theme ] ) ) {
				/* translators: %s: goal */
				$err[] = sprintf( __( 'Leerdoel "%s" hoort niet bij een bestaand thema.', 'online-basketball-coach' ), $name ?: $code );
			}
			$goals[ $code ] = [ 'code' => $code, 'theme' => $theme, 'name' => $name, 'desc' => mb_substr( trim( sanitize_textarea_field( (string) ( is_scalar( $g['desc'] ?? '' ) ? ( $g['desc'] ?? '' ) : '' ) ) ), 0, 600 ), 'ages' => array_fill_keys( Dataset::AGES, null ) ]
				+ array_filter( [ 'look' => mb_substr( trim( sanitize_textarea_field( (string) ( is_scalar( $g['look'] ?? '' ) ? ( $g['look'] ?? '' ) : '' ) ) ), 0, 400 ) ], 'strlen' ); // "Waar let de trainer op?": behaviour you can see in a game
			// Leeraccent per age, only where the editor wrote one (otherwise the app makes it from the skills).
			$acc = [];
			foreach ( is_array( $g['accent'] ?? null ) ? $g['accent'] : [] as $a => $t ) {
				$t = is_scalar( $t ) ? mb_substr( trim( sanitize_textarea_field( (string) $t ) ), 0, 300 ) : '';
				if ( in_array( $a, Dataset::AGES, true ) && '' !== $t ) {
					$acc[ $a ] = $t;
				}
			}
			if ( $acc ) {
				$goals[ $code ]['accent'] = $acc;
			}
		}

		$skills = [];
		foreach ( $list( $in['skills'] ?? [] ) as $k ) {
			$code = (string) ( $k['code'] ?? '' );
			$name = $s( $k['name'] ?? '', 120 );
			if ( ! preg_match( '/^[A-Z]{3}-\d{3}$/', $code ) || isset( $skills[ $code ] ) ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Ongeldige of dubbele vaardigheid-code "%s".', 'online-basketball-coach' ), $code );
				continue;
			}
			if ( '' === $name ) {
				/* translators: %s: code */
				$err[] = sprintf( __( 'Vaardigheid %s heeft geen naam.', 'online-basketball-coach' ), $code );
			}
			$goal = (string) ( $k['goal'] ?? '' );
			if ( ! isset( $goals[ $goal ] ) ) {
				/* translators: %s: skill */
				$err[] = sprintf( __( 'Vaardigheid "%s" hoort niet bij een bestaand leerdoel.', 'online-basketball-coach' ), $name ?: $code );
			}
			$txt             = static fn( $v, int $max ) => mb_substr( trim( sanitize_textarea_field( (string) ( is_scalar( $v ) ? $v : '' ) ) ), 0, $max );
			// pr: the game principles of the skill; kern: those it is the core of (the others it supports);
			// basis: on purpose without a game principle (general movement skills, free throw).
			$pr              = self::ids( $k['pr'] ?? '' );
			$kern            = array_values( array_intersect( self::ids( $k['kern'] ?? '' ), $pr ) );
			$skills[ $code ] = [ 'code' => $code, 'cat' => $s( $k['cat'] ?? '', 60 ), 'name' => $name, 'goal' => $goal, 'pr' => implode( ',', $pr ), 'ages' => $ph( $k['ages'] ?? [] ) ]
				+ ( $kern ? [ 'kern' => implode( ',', $kern ) ] : [] )
				+ ( ! $pr && ! empty( $k['basis'] ) ? [ 'basis' => true ] : [] )
				// Explanation for trainers: what the skill is, and how to teach it (coaching points, one per line).
				+ array_filter( [ 'desc' => $txt( $k['desc'] ?? '', 600 ), 'teach' => $txt( $k['teach'] ?? '', 1200 ) ], 'strlen' );
			$media = SkillEditor::clean_media( $k['media'] ?? [] );
			if ( $media ) {
				$skills[ $code ]['media'] = $media;
			}
		}

		// A goal's phase is the least advanced phase of its active skills.
		foreach ( $skills as $k ) {
			if ( ! isset( $goals[ $k['goal'] ] ) ) {
				continue;
			}
			foreach ( $k['ages'] as $a => $p ) {
				$have = $goals[ $k['goal'] ]['ages'][ $a ];
				if ( $p && ( null === $have || Dataset::ORDER[ $p ] < Dataset::ORDER[ $have ] ) ) {
					$goals[ $k['goal'] ]['ages'][ $a ] = $p;
				}
			}
		}
		foreach ( $goals as $g ) {
			if ( ! array_filter( $g['ages'] ) ) {
				/* translators: %s: goal */
				$warn[] = sprintf( __( 'Leerdoel "%s" heeft geen vaardigheden met een fase en is bij geen enkele leeftijd te zien.', 'online-basketball-coach' ), $g['name'] ?: $g['code'] );
			}
		}
		foreach ( $themes as $t ) {
			if ( ! array_filter( $goals, static fn( $g ) => $g['theme'] === $t['code'] ) ) {
				/* translators: %s: theme */
				$warn[] = sprintf( __( 'Thema "%s" heeft geen leerdoelen.', 'online-basketball-coach' ), $t['name'] ?: $t['code'] );
			}
		}

		$principles = [];
		foreach ( $list( $in['principles'] ?? [] ) as $p ) {
			$id = (int) ( $p['id'] ?? 0 );
			if ( $id < 1 || $id > 99 || isset( $principles[ $id ] ) ) {
				$err[] = __( 'Ongeldig of dubbel nummer van een spelprincipe.', 'online-basketball-coach' );
				continue;
			}
			// en: the name in the NBB Masterplan (English), next to the Dutch name.
			$principles[ $id ] = [ 'id' => $id, 'moment' => $s( $p['moment'] ?? '', 60 ), 'name' => $s( $p['name'] ?? '', 200 ), 'coach' => $s( $p['coach'] ?? '', 400 ), 'ex' => $s( $p['ex'] ?? '', 400 ), 'ages' => $ph( $p['ages'] ?? [] ) ]
				+ array_filter( [ 'en' => $s( $p['en'] ?? '', 200 ) ], 'strlen' )
				+ self::principle_texts( $p );
			if ( '' === $principles[ $id ]['name'] ) {
				/* translators: %d: number */
				$err[] = sprintf( __( 'Spelprincipe %d heeft geen naam.', 'online-basketball-coach' ), $id );
			}
		}
		foreach ( $list( $in['cross'] ?? [] ) as $c ) {
			$d['cross'][] = [ 'name' => $s( $c['name'] ?? '', 200 ), 'text' => $s( $c['text'] ?? '', 600 ) ];
		}

		// Merged codes: only from a code that is gone to one that exists.
		$moves = [];
		foreach ( [ 'goals' => $goals, 'skills' => $skills ] as $set => $have ) {
			foreach ( (array) ( $in['moves'][ $set ] ?? [] ) as $from => $to ) {
				$from = (string) $from;
				$to   = (string) $to;
				if ( ! isset( $have[ $from ] ) && isset( $have[ $to ] ) && preg_match( 'goals' === $set ? '/^L\d{3}$/' : '/^[A-Z]{3}-\d{3}$/', $from ) ) {
					$moves[ $set ][ $from ] = $to;
				}
			}
		}

		uasort( $themes, static fn( $a, $b ) => $a['sort'] <=> $b['sort'] );
		$d['themes']     = array_values( $themes );
		$d['goals']      = array_values( $goals );
		$d['skills']     = array_values( $skills );
		$d['principles'] = array_values( $principles );
		if ( $moves ) {
			$d['moves'] = $moves;
		}
		return [ 'data' => $d, 'errors' => array_slice( array_values( array_unique( $err ) ), 0, 60 ), 'warnings' => array_slice( $warn, 0, 60 ), 'counts' => Dataset::counts( $d ) ];
	}

	/** Principle ids from "3,7" (or a list), unique, in order. */
	public static function ids( $v ): array {
		$out = [];
		foreach ( is_array( $v ) ? $v : explode( ',', (string) ( is_scalar( $v ) ? $v : '' ) ) as $x ) {
			$x = (int) $x;
			if ( $x >= 1 && $x <= 99 && ! in_array( $x, $out, true ) ) {
				$out[] = $x;
			}
		}
		return $out;
	}

	/**
	 * The texts of a game principle for trainers: "als … dan …" examples, coach questions and game situations. Each
	 * can hold for some ages only ("van", "tot": from and up to an age).
	 */
	public static function principle_texts( array $p ): array {
		$t    = static fn( $v, int $max ) => mb_substr( trim( sanitize_textarea_field( (string) ( is_scalar( $v ) ? $v : '' ) ) ), 0, $max );
		$span = static function ( array $x ): array {
			$v = in_array( $x['van'] ?? '', Dataset::AGES, true ) ? $x['van'] : null;
			$u = in_array( $x['tot'] ?? '', Dataset::AGES, true ) ? $x['tot'] : null;
			if ( $v && $u && array_search( $v, Dataset::AGES, true ) > array_search( $u, Dataset::AGES, true ) ) {
				[ $v, $u ] = [ $u, $v ];
			}
			return array_filter( [ 'van' => $v, 'tot' => $u ] );
		};
		$out  = [];
		$rows = static fn( $v, int $n ) => array_slice( array_values( array_filter( is_array( $v ) ? $v : [], 'is_array' ) ), 0, $n );
		foreach ( $rows( $p['alsdan'] ?? [], 10 ) as $x ) {
			$als = $t( $x['als'] ?? '', 300 );
			$dan = $t( $x['dan'] ?? '', 300 );
			if ( '' !== $als || '' !== $dan ) {
				$out['alsdan'][] = [ 'als' => $als, 'dan' => $dan ] + $span( $x );
			}
		}
		foreach ( [ 'vraag', 'situatie' ] as $k ) {
			foreach ( $rows( $p[ $k ] ?? [], 6 ) as $x ) {
				$tekst = $t( $x['tekst'] ?? '', 600 );
				if ( '' !== $tekst ) {
					$out[ $k ][] = [ 'tekst' => $tekst ] + $span( $x );
				}
			}
		}
		return $out;
	}

	/* ---------- in use by coaches ---------- */

	/**
	 * How much club data uses each goal and skill: exercises per skill; per goal the exercises (through its skills),
	 * trainings, season plans and the number of clubs.
	 */
	public static function usage( array $data ): array {
		global $wpdb;
		$goal_of = array_column( (array) ( $data['skills'] ?? [] ), 'goal', 'code' );
		$skills  = [];
		$goals   = [];
		$clubs   = [];
		$add     = static function ( string $g, string $k, int $club ) use ( &$goals, &$clubs ): void {
			$goals[ $g ]           ??= [ 'exercises' => 0, 'trainings' => 0, 'plans' => 0 ];
			$goals[ $g ][ $k ]++;
			$clubs[ $g ][ $club ] = true;
		};
		$t = Db::table( 'exercises' );
		foreach ( (array) $wpdb->get_results( "SELECT club_id, lrn_skills FROM {$t} WHERE lrn_skills IS NOT NULL AND lrn_skills <> ''", ARRAY_A ) as $r ) { // phpcs:ignore
			$seen = [];
			foreach ( Classifier::skill_codes( (string) $r['lrn_skills'] ) as $c ) {
				$skills[ $c ] = ( $skills[ $c ] ?? 0 ) + 1;
				$g            = $goal_of[ $c ] ?? null;
				if ( $g && ! isset( $seen[ $g ] ) ) {
					$seen[ $g ] = true;
					$add( $g, 'exercises', (int) $r['club_id'] );
				}
			}
		}
		$t = Db::table( 'trainings' );
		foreach ( (array) $wpdb->get_results( "SELECT club_id, lrn_goals FROM {$t} WHERE lrn_goals IS NOT NULL AND lrn_goals <> ''", ARRAY_A ) as $r ) { // phpcs:ignore
			$set = Trained::codes_in( $r['lrn_goals'] );
			foreach ( array_unique( array_merge( $set['auto'], $set['manual'] ) ) as $g ) {
				$add( $g, 'trainings', (int) $r['club_id'] );
			}
		}
		$t = Db::table( 'season_goals' );
		foreach ( (array) $wpdb->get_results( "SELECT club_id, goal_code FROM {$t}", ARRAY_A ) as $r ) { // phpcs:ignore
			$add( (string) $r['goal_code'], 'plans', (int) $r['club_id'] );
		}
		foreach ( $goals as $g => $x ) {
			$goals[ $g ]['clubs'] = count( $clubs[ $g ] ?? [] );
		}
		return [ 'skills' => (object) $skills, 'goals' => (object) $goals ];
	}

	/**
	 * Merged goals and skills: club data with the old code gets the new one. Returns the number of changed rows.
	 *
	 * @param array<string,string> $goals  old goal code → new goal code
	 * @param array<string,string> $skills old skill code → new skill code
	 * @param array<string,array>  $phases new leerlijn: skill code → phase per age. An exercise classified by hand
	 *                                     that gets other codes keeps only the ages where its skills are in the
	 *                                     leerlijn, each with a phase one of its skills has there (else the least
	 *                                     advanced one); automatic ones are recomputed on publishing anyway.
	 */
	public static function apply_moves( array $goals, array $skills, array $phases = [] ): int {
		global $wpdb;
		$n = 0;
		if ( $skills ) {
			$t = Db::table( 'exercises' );
			foreach ( (array) $wpdb->get_results( "SELECT id, lrn_skills, lrn_ages, lrn_mode FROM {$t} WHERE lrn_skills IS NOT NULL AND lrn_skills <> ''", ARRAY_A ) as $r ) { // phpcs:ignore
				$old = Classifier::skill_codes( (string) $r['lrn_skills'] );
				$new = array_values( array_unique( array_map( static fn( $c ) => $skills[ $c ] ?? $c, $old ) ) );
				if ( $new !== $old ) {
					$f = [ 'lrn_skills' => implode( ',', $new ) ];
					if ( $phases && 'manual' === $r['lrn_mode'] ) {
						$ages = [];
						foreach ( Classifier::ages_in( (string) $r['lrn_ages'] ) as $a => $p ) {
							$have = array_values( array_filter( array_map( static fn( $c ) => $phases[ $c ][ $a ] ?? null, $new ) ) );
							if ( ! $have ) {
								continue;
							}
							usort( $have, static fn( $x, $y ) => Dataset::ORDER[ $x ] <=> Dataset::ORDER[ $y ] );
							$ages[ $a ] = in_array( $p, $have, true ) ? $p : $have[0];
						}
						$f['lrn_ages'] = $ages ? Classifier::ages_out( $ages ) : null;
					}
					$wpdb->update( $t, $f, [ 'id' => (int) $r['id'] ] );
					$n++;
				}
			}
		}
		if ( $goals ) {
			$t = Db::table( 'trainings' );
			foreach ( (array) $wpdb->get_results( "SELECT id, lrn_goals FROM {$t} WHERE lrn_goals IS NOT NULL AND lrn_goals <> ''", ARRAY_A ) as $r ) { // phpcs:ignore
				$set  = Trained::codes_in( $r['lrn_goals'] );
				$auto = array_values( array_unique( array_map( static fn( $c ) => $goals[ $c ] ?? $c, $set['auto'] ) ) );
				$man  = array_values( array_unique( array_map( static fn( $c ) => $goals[ $c ] ?? $c, $set['manual'] ) ) );
				if ( $auto !== $set['auto'] || $man !== $set['manual'] ) {
					$wpdb->update( $t, [ 'lrn_goals' => Trained::codes_out( $auto, $man ) ], [ 'id' => (int) $r['id'] ] );
					$n++;
				}
			}
			$t = Db::table( 'season_goals' );
			foreach ( $goals as $from => $to ) {
				// The same goal twice in one block of a season plan: keep one.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, club_id, season_id, category_id, block FROM {$t} WHERE goal_code = %s", $from ), ARRAY_A ) as $r ) { // phpcs:ignore
					$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE club_id = %d AND season_id = %d AND category_id = %d AND block = %d AND goal_code = %s", $r['club_id'], $r['season_id'], $r['category_id'], $r['block'], $to ) ); // phpcs:ignore
					if ( $dup ) {
						$wpdb->delete( $t, [ 'id' => (int) $r['id'] ] );
					} else {
						$wpdb->update( $t, [ 'goal_code' => $to, 'updated_at' => Db::now() ], [ 'id' => (int) $r['id'] ] );
					}
					$n++;
				}
			}
		}
		return $n;
	}

	/* ---------- helpers ---------- */

	public static function draft(): ?array {
		global $wpdb;
		$t  = Leerlijn::table();
		$id = (int) $wpdb->get_var( "SELECT id FROM {$t} WHERE status = 'draft' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore
		return $id ? Leerlijn::version( $id ) : null;
	}

	private static function draft_out( array $v ): array {
		return [ 'id' => (int) $v['id'], 'label' => (string) $v['label'], 'filename' => (string) $v['filename'], 'created_at' => $v['created_at'], 'data' => $v['data'], 'report' => $v['report'] ];
	}

	public static function report( array $res ): array {
		$cur = Leerlijn::current();
		return [ 'errors' => $res['errors'], 'warnings' => $res['warnings'], 'counts' => $res['counts'], 'diff' => $cur ? Leerlijn::diff( $cur['data'], $res['data'] ) : null ];
	}

	public static function insert( array $data, string $filename ): int {
		global $wpdb;
		$res = self::check( $data );
		$wpdb->insert(
			Leerlijn::table(),
			[
				'label'      => mb_substr( (string) ( $res['data']['label'] ?: __( 'Concept', 'online-basketball-coach' ) ), 0, 120 ),
				'filename'   => mb_substr( sanitize_file_name( $filename ?: 'app' ), 0, 190 ),
				'sha256'     => hash( 'sha256', wp_json_encode( $res['data'] ) . microtime() ),
				'status'     => 'draft',
				'data'       => wp_json_encode( $res['data'] ),
				'report'     => wp_json_encode( self::report( $res ) ),
				'created_by' => get_current_user_id() ?: null,
				'created_at' => current_time( 'mysql', true ),
			]
		);
		return (int) $wpdb->insert_id;
	}

	/** "3.0" → "3.1"; "Leerlijn v3" → "Leerlijn v4"; otherwise " (concept)". */
	public static function next_label( string $label ): string {
		// A trailing date in brackets ("Leerlijn 4.2 (16 december 2026)") is not the version number: drop it.
		$label = trim( (string) preg_replace( '/\s*\([^()]*\d{4}[^()]*\)\s*$/', '', $label ) );
		// A trailing date in brackets ("Leerlijn 4.2 (16 december 2026)") is not the version number: drop it.
		$label = trim( (string) preg_replace( '/\s*\([^()]*\d{4}[^()]*\)\s*$/', '', $label ) );
		if ( preg_match( '/^(.*?)(\d+)(\D*)$/', $label, $m ) ) {
			return $m[1] . ( (int) $m[2] + 1 ) . $m[3];
		}
		return trim( $label . ' ' . __( '(concept)', 'online-basketball-coach' ) );
	}
}
