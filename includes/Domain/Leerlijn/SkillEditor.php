<?php
namespace OBC\Domain\Leerlijn;

use OBC\Domain\Plans\SkillMedia;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Editing the skills of the leerlijn in the draft (Leerlijn beheren → Vaardigheden, platform administrator): the
 * explanation (desc, teach), the phase per age, images and video links, also many at once (skill bank). Every
 * change is saved in the draft at once; coaches see it when the draft is published.
 * Images are kept in the private store of "workspace 0" (the site) and are never removed, as older versions may show them.
 */
final class SkillEditor {

	public const STORE = 0;

	/**
	 * PUT clubs/{club}/leerlijn/skills/{code} {desc, teach, ages?}. ages: the phase per age ({U10: 'A'|'T'|'V'|''});
	 * left out, the phases stay as they are. The phase of the goal follows from its skills.
	 */
	public static function save( ?Context $ctx, string $code, array $in ): array {
		$txt = static fn( string $k, int $max ) => mb_substr( trim( sanitize_textarea_field( (string) ( is_scalar( $in[ $k ] ?? '' ) ? ( $in[ $k ] ?? '' ) : '' ) ) ), 0, $max );
		$desc  = $txt( 'desc', 600 );
		$teach = $txt( 'teach', 1200 );
		$ages  = array_key_exists( 'ages', $in ) ? self::phases( $in['ages'] ) : null;
		$name  = array_key_exists( 'name', $in ) ? self::name( $code, $in['name'] ) : null;
		return self::edit(
			$ctx,
			$code,
			static function ( array $k ) use ( $desc, $teach, $ages, $name, $in ): array {
				// A field that is not sent stays as it is (only the name, for instance).
				$desc  = array_key_exists( 'desc', $in ) ? $desc : (string) ( $k['desc'] ?? '' );
				$teach = array_key_exists( 'teach', $in ) ? $teach : (string) ( $k['teach'] ?? '' );
				unset( $k['desc'], $k['teach'] );
				if ( null !== $ages ) {
					$k['ages'] = $ages;
				}
				if ( null !== $name ) {
					$k['name'] = $name;
				}
				return $k + array_filter( [ 'desc' => $desc, 'teach' => $teach ], 'strlen' );
			}
		);
	}

	/** A new name for a skill: required, and no other skill of the draft may have it. */
	private static function name( string $code, $raw ): string {
		$name = mb_substr( trim( sanitize_text_field( (string) ( is_scalar( $raw ) ? $raw : '' ) ) ), 0, 120 );
		if ( '' === $name ) {
			throw ApiException::invalid( 'name', __( 'Geef de vaardigheid een naam.', 'online-basketball-coach' ), [ 'field' => 'name' ] );
		}
		foreach ( ( self::source() ?: [ 'skills' => [] ] )['skills'] as $k ) {
			if ( ( $k['code'] ?? '' ) !== $code && mb_strtolower( trim( (string) ( $k['name'] ?? '' ) ) ) === mb_strtolower( $name ) ) {
				/* translators: 1: code, 2: name */
				throw ApiException::invalid( 'name_taken', sprintf( __( 'Vaardigheid %1$s heet al "%2$s".', 'online-basketball-coach' ), $k['code'], $name ), [ 'field' => 'name' ] );
			}
		}
		return $name;
	}

	/** {U10: 'A', U12: '', …} → a phase or null for every age; at least one age must have a phase. */
	private static function phases( $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw ApiException::invalid( 'ages', __( 'Ongeldige fasen.', 'online-basketball-coach' ) );
		}
		$out = [];
		foreach ( Dataset::AGES as $a ) {
			$p         = strtoupper( trim( (string) ( is_scalar( $raw[ $a ] ?? null ) ? $raw[ $a ] : '' ) ) );
			$out[ $a ] = in_array( $p, Dataset::PHASES, true ) ? $p : null;
		}
		if ( ! array_filter( $out ) ) {
			throw ApiException::invalid( 'no_phase', __( 'Kies bij minstens één leeftijd een fase.', 'online-basketball-coach' ) );
		}
		return $out;
	}

	/** POST …/media: an image (file) or a video ({url}). */
	public static function add_media( ?Context $ctx, string $code, ?array $file, array $in ): array {
		self::need();
		self::need_draft();
		self::find( $code, true );
		$item = SkillMedia::from_request( self::STORE, $file, $in );
		unset( $item['d'] );
		return self::edit( $ctx, $code, static fn( array $k ) => self::with_media( $k, SkillMedia::add( $k['media'] ?? [], $item ) ) );
	}

	public static function remove_media( ?Context $ctx, string $code, int $n ): array {
		return self::edit( $ctx, $code, static fn( array $k ) => self::with_media( $k, SkillMedia::remove( $k['media'] ?? [], $n ) ) );
	}

	public static function move_media( ?Context $ctx, string $code, int $n, array $in ): array {
		return self::edit( $ctx, $code, static fn( array $k ) => self::with_media( $k, SkillMedia::move( $k['media'] ?? [], $n, Input::int( $in, 'position' ) ) ) );
	}

	/** GET leerlijn/beheer/vaardigheden: every skill of the draft (or, without one, of the published leerlijn). */
	public static function overview(): array {
		self::need();
		$d = self::source();
		if ( ! $d ) {
			throw ApiException::not_found();
		}
		return [
			'draft'  => (bool) LeerlijnEditor::draft(),
			'themes' => array_map( static fn( $t ) => [ 'code' => $t['code'], 'name' => $t['name'] ], $d['themes'] ),
			'goals'  => array_map( static fn( $g ) => [ 'code' => $g['code'], 'name' => $g['name'], 'theme' => $g['theme'] ], $d['goals'] ),
			'skills' => array_map( static fn( $k ) => LeerlijnService::skill_out( null, $k ), $d['skills'] ),
		];
	}

	/** The data the administrator works on: the draft, or the published leerlijn when there is no draft. */
	public static function source(): ?array {
		$draft = LeerlijnEditor::draft();
		if ( $draft ) {
			return $draft['data'];
		}
		$cur = Leerlijn::current();
		return $cur ? $cur['data'] : null;
	}

	/** GET leerlijn/beheer/vaardigheden/{code}/media/{n}: an image, for the platform administrator. */
	public static function admin_media( string $code, int $n ): void {
		self::need();
		$k = self::find( $code, true );
		SkillMedia::stream( self::STORE, $k['media'] ?? [], $n, (string) $k['name'] );
	}

	/** GET …/media/{n}: an image, for everyone who can see the leerlijn. */
	public static function media( string $code, int $n ): void {
		$k = self::find( $code );
		SkillMedia::stream( self::STORE, $k['media'] ?? [], $n, (string) $k['name'] );
	}

	/** The media list of a skill as it is stored in the leerlijn: images in the platform store, https video links. */
	public static function clean_media( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $m ) {
			if ( ! is_array( $m ) || count( $out ) >= SkillMedia::MAX ) {
				continue;
			}
			if ( 'image' === ( $m['k'] ?? '' ) && preg_match( '/^[A-Za-z0-9]+\.[a-z0-9]+$/', (string) ( $m['path'] ?? '' ) ) && preg_match( '#^image/[a-z0-9.+-]+$#', (string) ( $m['mime'] ?? '' ) ) ) {
				$src   = (string) ( $m['src'] ?? '' );
				$out[] = [ 'k' => 'image', 'path' => (string) $m['path'], 'mime' => (string) $m['mime'] ]
					// A picture that ships with the plugin keeps where it came from, so it is not added twice.
					// An image from a zip keeps its fingerprint, for the same reason.
					+ ( preg_match( '#^(?:plugin:skill-images/[a-z0-9-]+\.jpg|sha1:[a-f0-9]{40})$#', $src ) ? [ 'src' => $src ] : [] );
			} elseif ( 'video' === ( $m['k'] ?? '' ) ) {
				$url = esc_url_raw( (string) ( $m['url'] ?? '' ), [ 'https' ] );
				if ( $url ) {
					$out[] = [ 'k' => 'video', 'url' => mb_substr( $url, 0, 500 ) ];
				}
			}
		}
		return $out;
	}

	/** The media of a skill for the app: images through the club's route, or the platform administration's without a club. */
	public static function present( ?Context $ctx, array $k ): array {
		$list = self::clean_media( $k['media'] ?? [] );
		$base = $ctx ? 'obc/v1/clubs/' . $ctx->club . '/leerlijn/skills/' : 'obc/v1/leerlijn/beheer/vaardigheden/';
		return $list ? SkillMedia::present( $list, $base . $k['code'] ) : [];
	}

	/* ---------- helpers ---------- */

	public static function need(): void {
		if ( ! Policy::is_platform_admin( get_current_user_id() ) ) {
			throw ApiException::forbidden();
		}
	}

	/** A skill of the published leerlijn, or with $work of what the administrator works on (the draft if there is one). */
	private static function find( string $code, bool $work = false ): array {
		$cur  = Leerlijn::current();
		$data = $work ? self::source() : ( $cur ? $cur['data'] : null );
		foreach ( $data ? $data['skills'] : [] as $k ) {
			if ( $k['code'] === $code ) {
				return $k;
			}
		}
		throw ApiException::not_found();
	}

	public static function with_media( array $k, array $list ): array {
		unset( $k['media'] );
		return $list ? $k + [ 'media' => array_values( $list ) ] : $k;
	}

	/**
	 * POST leerlijn/beheer/vaardigheden/uit-bank: the images and video links of the skill bank that ships with the
	 * plugin (Online Basketball Coach) are added to the matching skills (data/leerlijn/media-map.json). What a skill
	 * already has is kept and nothing is added twice, so it can be run again.
	 */
	public static function from_bank(): array {
		self::need();
		self::need_draft();
		$map  = (array) apply_filters( 'obc_leerlijn_media_map', json_decode( (string) file_get_contents( OBC_DIR . 'data/leerlijn/media-map.json' ), true )['map'] ?? [] );
		$tpl  = json_decode( (string) file_get_contents( OBC_DIR . 'data/plan-templates/nbb-masterplan-2026.json' ), true );
		$want = []; // code → [ ['image', rel] | ['video', url] ]
		foreach ( (array) ( $tpl['skills'] ?? [] ) as $b ) {
			foreach ( (array) ( $map[ (string) ( $b['title'] ?? '' ) ] ?? [] ) as $code ) {
				foreach ( (array) ( $b['images'] ?? [] ) as $rel ) {
					if ( is_string( $rel ) && preg_match( '#^skill-images/[a-z0-9-]+\.jpg$#', $rel ) ) {
						$want[ $code ][] = [ 'image', $rel ];
					}
				}
				foreach ( (array) ( $b['video_url'] ?? [] ) as $url ) {
					if ( is_string( $url ) && str_starts_with( $url, 'https://' ) ) {
						$want[ $code ][] = [ 'video', $url ];
					}
				}
			}
		}
		$copies = []; // rel → stored image, one copy for all skills
		$added  = [ 'images' => 0, 'videos' => 0, 'skills' => [] ];
		$fill   = static function ( array $data, bool $count ) use ( $want, &$copies, &$added ): array {
			foreach ( $data['skills'] as $i => $k ) {
				$list = self::clean_media( $k['media'] ?? [] );
				$have = array_merge( array_column( $list, 'url' ), array_column( $list, 'src' ) );
				$was  = count( $list );
				foreach ( $want[ $k['code'] ] ?? [] as [ $kind, $v ] ) {
					$key = 'image' === $kind ? 'plugin:' . $v : $v;
					if ( in_array( $key, $have, true ) || count( $list ) >= SkillMedia::MAX ) {
						continue;
					}
					if ( 'image' === $kind ) {
						$copies[ $v ] = $copies[ $v ] ?? SkillMedia::bundled( self::STORE, $v );
						if ( ! $copies[ $v ] ) {
							continue;
						}
						$list[] = $copies[ $v ];
					} else {
						$list[] = [ 'k' => 'video', 'url' => $v ];
					}
					$have[] = $key;
					if ( $count ) {
						++$added[ 'image' === $kind ? 'images' : 'videos' ];
					}
				}
				if ( count( $list ) > $was ) {
					$data['skills'][ $i ] = self::with_media( $k, $list );
					if ( $count ) {
						$added['skills'][] = $k['code'];
					}
				}
			}
			return $data;
		};
		$first = true;
		self::change(
			static function ( array $data ) use ( $fill, &$first ): array {
				$out   = $fill( $data, $first );
				$first = false;
				return $out;
			},
			[ 'from_bank' => true ]
		);
		$raw = self::raw_of( $added['skills'] );
		return [ 'images' => $added['images'], 'videos' => $added['videos'], 'changed' => count( $added['skills'] ), 'raw' => $raw ] + self::overview();
	}

	/** Applies $fn to the skill in the draft and returns the skill for the app. */
	private static function edit( ?Context $ctx, string $code, callable $fn ): array {
		self::need();
		self::need_draft();
		self::find( $code, true );
		self::change( static fn( array $data ) => self::apply( $data, $code, $fn ), [ 'skill' => $code ] );
		$k = self::find( $code, true );
		// raw: as stored, so Leerlijn beheren can keep its working copy of the draft in step.
		return [ 'skill' => LeerlijnService::skill_out( $ctx, $k ), 'raw' => self::raw_of( [ $code ] )[0] ];
	}

	/** The stored skills (explanation, media, phases), for the working copy in Leerlijn beheren. */
	public static function raw_of( array $codes ): array {
		$d   = self::source();
		$all = array_column( $d ? $d['skills'] : [], null, 'code' );
		return array_values(
			array_map(
				static fn( $c ) => [ 'code' => $c, 'name' => (string) ( $all[ $c ]['name'] ?? '' ), 'desc' => (string) ( $all[ $c ]['desc'] ?? '' ), 'teach' => (string) ( $all[ $c ]['teach'] ?? '' ), 'media' => $all[ $c ]['media'] ?? [], 'ages' => $all[ $c ]['ages'] ?? [] ],
				array_filter( $codes, static fn( $c ) => isset( $all[ $c ] ) )
			)
		);
	}

	public static function need_draft(): void {
		if ( ! LeerlijnEditor::draft() ) {
			throw ApiException::invalid( 'no_draft', __( 'Maak eerst een concept. Wijzigingen in de leerlijn komen in het concept; coaches zien ze na publiceren.', 'online-basketball-coach' ) );
		}
	}

	/** Applies $fn (data → data) to the draft and saves it. Returns the id of the draft. */
	public static function change( callable $fn, array $log ): int {
		$draft = LeerlijnEditor::draft();
		$res   = LeerlijnEditor::check( $fn( $draft['data'] ) );
		global $wpdb;
		$wpdb->update( Leerlijn::table(), [ 'data' => wp_json_encode( $res['data'] ), 'report' => wp_json_encode( LeerlijnEditor::report( $res ) ) ], [ 'id' => (int) $draft['id'] ] );
		AuditLogger::log( null, 'leerlijn.skill_edited', 'leerlijn', (int) $draft['id'], $log );
		return (int) $draft['id'];
	}

	private static function apply( array $data, string $code, callable $fn ): array {
		foreach ( $data['skills'] ?? [] as $i => $k ) {
			if ( ( $k['code'] ?? '' ) === $code ) {
				$data['skills'][ $i ] = $fn( $k );
			}
		}
		return $data;
	}
}
