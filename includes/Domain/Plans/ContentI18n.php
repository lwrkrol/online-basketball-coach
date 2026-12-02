<?php
namespace OBC\Domain\Plans;

defined( 'ABSPATH' ) || exit;

/**
 * Translation layer for the shipped library content: the skills of onlinebasketballcoach.nl (plan template, group
 * "obc"), the basic planning and the exercises of onlinebasketballcoach.nl. The Dutch sources stay as they are; for a
 * site in another language data/i18n/content-<lang>.json.gz is laid over them when they are read, so the central bank
 * and every new workspace are filled in that language. Skills and exercises link by title, so titles are mapped
 * everywhere they occur (skills, related, basis planning, exercises). The Masterplan of Basketball Nederland itself is
 * not translated (yet): its own skills, plan and exercises keep their Dutch text; only categories and links to
 * translated skills follow.
 *
 * Content already in the database is not touched: a site keeps the language its library was filled in.
 */
final class ContentI18n {

	/** Language code of the overlay for the site language, or '' for Dutch (the source) and missing overlays. */
	public static function lang(): string {
		$locale = (string) get_locale();
		if ( 0 === strpos( $locale, 'nl' ) ) {
			return '';
		}
		$lang = strtolower( substr( $locale, 0, 2 ) );
		return is_readable( self::file( $lang ) ) ? $lang : ( is_readable( self::file( 'en' ) ) ? 'en' : '' );
	}

	/**
	 * Does the site work with Basketball Nederland (NBB): Masterplan, NBB age categories, references to the NBB? Only a
	 * Dutch site; a coach abroad has nothing to do with the NBB. Filter obc_nbb to change that.
	 */
	public static function nbb(): bool {
		return (bool) apply_filters( 'obc_nbb', '' === self::lang() );
	}

	private static function file( string $lang ): string {
		return OBC_DIR . 'data/i18n/content-' . sanitize_key( $lang ) . '.json.gz';
	}

	/** The overlay, or null when the site uses the Dutch source. */
	public static function data(): ?array {
		static $cache = [];
		$lang = self::lang();
		if ( '' === $lang ) {
			return null;
		}
		if ( ! array_key_exists( $lang, $cache ) ) {
			$raw            = gzdecode( (string) file_get_contents( self::file( $lang ) ) ); // phpcs:ignore
			$d              = json_decode( (string) $raw, true );
			$cache[ $lang ] = is_array( $d ) ? $d + [ 'titles' => [], 'types' => [], 'tags' => [], 'captions' => [], 'texts' => [], 'skills' => [], 'exercises' => [] ] : null;
		}
		return $cache[ $lang ];
	}

	private static function map( string $kind, $value ) {
		$d = self::data();
		if ( ! $d || ! is_string( $value ) ) {
			return $value;
		}
		return $d[ $kind ][ $value ] ?? $d[ $kind ][ trim( $value ) ] ?? $value;
	}

	public static function title( $t ) {
		return self::map( 'titles', $t );
	}

	private static function titles( $list ): array {
		return array_values( array_map( [ self::class, 'title' ], (array) $list ) );
	}

	/** Tags as a comma separated string or a list; the result has the same form. */
	private static function tags( $tags ) {
		if ( is_array( $tags ) ) {
			return array_values( array_map( static fn( $t ) => self::map( 'tags', $t ), $tags ) );
		}
		if ( ! is_string( $tags ) || '' === trim( $tags ) ) {
			return $tags;
		}
		return implode( ', ', array_map( static fn( $t ) => self::map( 'tags', trim( $t ) ), explode( ',', $tags ) ) );
	}

	/** Lists of titles nested in blocks (basis planning, season plan): every string that is a known title is mapped. */
	private static function deep_titles( $v ) {
		if ( is_array( $v ) ) {
			return array_map( [ self::class, 'deep_titles' ], $v );
		}
		return self::title( $v );
	}

	/** A plan template (data/plan-templates/*.json) in the site language. */
	public static function template( array $t ): array {
		$d = self::data();
		if ( ! $d ) {
			return $t;
		}
		foreach ( (array) ( $t['skills'] ?? [] ) as $i => $r ) {
			$src = (string) ( $r['title'] ?? '' );
			if ( 'obc' === ( $r['group'] ?? '' ) && isset( $d['skills'][ $src ] ) ) {
				$s = $d['skills'][ $src ];
				if ( isset( $s['d'] ) ) {
					$r['description'] = $s['d'];
				}
				if ( isset( $s['p'] ) ) {
					$r['points'] = $s['p'];
				}
			}
			$r['title'] = self::title( $src );
			if ( isset( $r['type'] ) ) {
				$r['type'] = self::map( 'types', $r['type'] );
			}
			if ( isset( $r['tags'] ) ) {
				$r['tags'] = self::tags( $r['tags'] );
			}
			if ( ! empty( $r['related'] ) ) {
				$r['related'] = self::titles( $r['related'] );
			}
			$t['skills'][ $i ] = $r;
		}
		foreach ( [ 'basis_obc', 'season_plan' ] as $k ) {
			if ( isset( $t[ $k ] ) ) {
				$t[ $k ] = self::deep_titles( $t[ $k ] );
			}
		}
		foreach ( (array) ( $t['exercises'] ?? [] ) as $i => $e ) {
			if ( ! empty( $e['skills'] ) ) {
				$t['exercises'][ $i ]['skills'] = self::titles( $e['skills'] );
			}
		}
		return $t;
	}

	/** The exercises of onlinebasketballcoach.nl (data/exercises/*.json.gz items) in the site language. */
	public static function exercises( array $items ): array {
		$d = self::data();
		if ( ! $d ) {
			return $items;
		}
		foreach ( $items as $i => $it ) {
			$tr = $d['exercises'][ (string) ( $it['src'] ?? '' ) ] ?? null;
			if ( is_array( $tr ) ) {
				foreach ( [ 'title', 'goal', 'description', 'variation' ] as $n => $f ) {
					if ( isset( $tr[ $n ] ) && '' !== $tr[ $n ] ) {
						$it[ $f ] = $tr[ $n ];
					}
				}
			}
			$it['skills'] = self::titles( $it['skills'] ?? [] );
			$it['tags']   = self::tags( $it['tags'] ?? [] );
			if ( isset( $it['diagrams'] ) ) {
				$it['diagrams'] = self::diagrams( (array) $it['diagrams'] );
			}
			$items[ $i ] = $it;
		}
		return $items;
	}

	/** Diagrams of an exercise: captions and the texts and labels of their objects in the site language. */
	public static function diagrams( array $list ): array {
		if ( ! self::data() ) {
			return $list;
		}
		foreach ( $list as $k => $dg ) {
			if ( ! is_array( $dg ) ) {
				continue;
			}
			if ( isset( $dg['caption'] ) ) {
				$dg['caption'] = self::map( 'captions', $dg['caption'] );
			}
			foreach ( (array) ( $dg['objects'] ?? [] ) as $o => $obj ) {
				foreach ( [ 'text', 'label' ] as $f ) {
					if ( isset( $obj[ $f ] ) && is_string( $obj[ $f ] ) ) {
						$dg['objects'][ $o ][ $f ] = self::map( 'texts', $obj[ $f ] );
					}
				}
			}
			$list[ $k ] = $dg;
		}
		return $list;
	}

	/** Name of a skill category (type) in the site language. */
	public static function type( string $name ): string {
		return (string) ( self::BUILT_IN[ self::lang() ][ $name ] ?? self::map( 'types', $name ) );
	}

	/** Age category name in the site language (the NBB categories are codes, only "Senioren" is a word). */
	public static function category( string $name ): string {
		return (string) ( self::BUILT_IN[ self::lang() ][ $name ] ?? $name );
	}

	/** Default names the plugin makes itself (skill categories, age category) that are not in the overlay. */
	private const BUILT_IN = [
		'en' => [
			'Spelinzicht' => 'Game insight',
			'Fysiek'      => 'Physical',
			'Houding'     => 'Attitude',
			'Senioren'    => 'Seniors',
			'U10 (Peanuts)' => 'U10',
		],
	];

	/** Tags (string or list) in the site language. */
	public static function tag_list( $tags ) {
		return self::tags( $tags );
	}

	/** Dutch source title (lower case) => title in the site language, for titles that change. Empty for Dutch. */
	public static function title_changes(): array {
		$d = self::data();
		if ( ! $d ) {
			return [];
		}
		$out = [];
		foreach ( (array) $d['titles'] as $nl => $tr ) {
			if ( is_string( $tr ) && '' !== $tr && $tr !== $nl ) {
				$out[ mb_strtolower( trim( (string) $nl ) ) ] = $tr;
			}
		}
		return $out;
	}

	/** A title in the site language, also when it is stored with other capitals than the source. */
	public static function title_ci( string $t ): string {
		return self::title_changes()[ mb_strtolower( trim( $t ) ) ] ?? (string) self::title( $t );
	}
}
