<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Exercises read from a pdf without Claude keep the language of the pdf. On a Dutch site they are translated into
 * Dutch right away, before the preview, with Claude (the API key of DiagramVision): the way Dutch coaches talk, with
 * the preferred terms of the woordenboek. Only the texts are sent; the formatting (paragraphs, lists, bold) stays.
 * At most DAILY calls per club per day.
 */
final class ExerciseTranslator {

	public const DAILY  = 60;
	public const MAX    = 20;
	public const FIELDS = [ 'title', 'situation', 'goal', 'setup', 'description', 'easier', 'harder', 'variation', 'coaching', 'effect', 'question' ];

	public function __construct( private Context $ctx ) {}

	/** nl when the site is Dutch (the language of the content, as ContentI18n). Can be changed with the filter obc_content_language. */
	public static function language(): string {
		$lang = ContentI18n::lang();
		return (string) apply_filters( 'obc_content_language', '' === $lang ? 'nl' : $lang );
	}

	/** Importing from pdf is for the site administrator (central bank), so translating too. */
	public static function available( Context $ctx ): bool {
		return 'nl' === self::language() && DiagramVision::configured() && ExerciseService::may_create( $ctx ) && ExerciseService::site_admin( $ctx );
	}

	/** POST exercises/translate {exercises: [{title, goal, description, …, captions: [], tags: []}]} → the same, in Dutch. */
	public function translate( array $in ): array {
		if ( ! ExerciseService::may_create( $this->ctx ) || ! ExerciseService::site_admin( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
		if ( 'nl' !== self::language() ) {
			throw ApiException::invalid( 'not_dutch', __( 'Vertalen is er alleen voor een Nederlandse site.', 'online-basketball-coach' ) );
		}
		if ( ! DiagramVision::configured() ) {
			throw ApiException::invalid( 'ai_unavailable', __( 'Vertalen gaat met Claude en is niet ingesteld. De sitebeheerder zet een Anthropic API-sleutel in wp-admin onder Basketball Coach.', 'online-basketball-coach' ) );
		}
		$list = [];
		foreach ( array_slice( (array) ( $in['exercises'] ?? [] ), 0, self::MAX ) as $x ) {
			if ( ! is_array( $x ) ) {
				continue;
			}
			$one = [];
			foreach ( self::FIELDS as $f ) {
				$one[ $f ] = mb_substr( (string) ( $x[ $f ] ?? '' ), 0, 12000 );
			}
			$one['captions'] = array_map( static fn( $c ) => mb_substr( (string) $c, 0, 2000 ), array_slice( array_values( (array) ( $x['captions'] ?? [] ) ), 0, 12 ) );
			$one['tags']     = array_map( static fn( $c ) => mb_substr( (string) $c, 0, 40 ), array_slice( array_values( (array) ( $x['tags'] ?? [] ) ), 0, 8 ) );
			$list[]          = $one;
		}
		if ( ! $list ) {
			return [ 'exercises' => [] ];
		}
		$key   = 'obc_aitr_' . $this->ctx->club . '_' . gmdate( 'Ymd' );
		$count = (int) get_transient( $key );
		if ( $count >= self::DAILY ) {
			/* translators: %d: maximum per day */
			throw ApiException::invalid( 'ai_limit', sprintf( __( 'Maximaal %d keer per dag vertalen. Probeer het morgen opnieuw.', 'online-basketball-coach' ), self::DAILY ) );
		}
		set_transient( $key, $count + 1, DAY_IN_SECONDS );
		$res = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 180,
				'headers' => [ 'x-api-key' => DiagramVision::key(), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'model'      => DiagramVision::model(),
						'max_tokens' => 16000,
						'messages'   => [ [ 'role' => 'user', 'content' => self::prompt() . "\n\n" . wp_json_encode( [ 'exercises' => $list ], JSON_UNESCAPED_UNICODE ) ] ],
					]
				),
			]
		);
		if ( is_wp_error( $res ) ) {
			error_log( '[obc] anthropic translate: ' . $res->get_error_message() ); // phpcs:ignore
			throw ApiException::invalid( 'ai_unreachable', __( 'Claude is niet bereikbaar. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 || ! is_array( $body ) ) {
			error_log( '[obc] anthropic translate ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 500 ) ); // phpcs:ignore
			throw ApiException::invalid( 'ai_error', DiagramVision::api_message( $code, (string) wp_remote_retrieve_body( $res ), __( 'Vertalen is niet gelukt. Probeer het opnieuw.', 'online-basketball-coach' ) ) );
		}
		$text = '';
		foreach ( (array) ( $body['content'] ?? [] ) as $part ) {
			if ( 'text' === ( $part['type'] ?? '' ) ) {
				$text .= (string) $part['text'];
			}
		}
		$out = self::from_answer( $text, $list );
		AuditLogger::log( $this->ctx->club, 'exercise.translated', 'exercise', 0, [ 'exercises' => count( $out ) ] );
		return [ 'exercises' => $out ];
	}

	/**
	 * Claude's answer → per exercise the translated fields, cleaned like the rest of the app; a missing or empty field
	 * keeps the original. Always with the preferred terms.
	 */
	public static function from_answer( string $text, array $list ): array {
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		$data = false !== $a && false !== $b ? json_decode( substr( $text, $a, $b - $a + 1 ), true ) : null;
		$got  = is_array( $data ) && is_array( $data['exercises'] ?? null ) ? array_values( $data['exercises'] ) : [];
		if ( ! $got ) {
			throw ApiException::invalid( 'ai_error', __( 'Vertalen is niet gelukt. Probeer het opnieuw.', 'online-basketball-coach' ) );
		}
		$out = [];
		foreach ( $list as $i => $orig ) {
			$t   = is_array( $got[ $i ] ?? null ) ? $got[ $i ] : [];
			$one = [];
			foreach ( self::FIELDS as $f ) {
				$v         = trim( (string) ( $t[ $f ] ?? '' ) );
				$v         = '' === $v ? (string) $orig[ $f ] : ( 'title' === $f ? sanitize_text_field( $v ) : wp_kses_post( $v ) );
				$one[ $f ] = Terms::apply( 'title' === $f ? mb_substr( $v, 0, 160 ) : $v );
			}
			foreach ( [ 'captions' => 2000, 'tags' => 40 ] as $f => $max ) {
				$got_f     = array_values( (array) ( $t[ $f ] ?? [] ) );
				$orig_f    = (array) ( $orig[ $f ] ?? [] );
				$one[ $f ] = array_map( static fn( $c, $k ) => Terms::apply( mb_substr( '' !== trim( (string) ( $got_f[ $k ] ?? '' ) ) ? wp_kses_post( (string) $got_f[ $k ] ) : (string) $c, 0, $max ) ), $orig_f, array_keys( $orig_f ) );
			}
			$out[] = $one;
		}
		return $out;
	}

	public static function prompt(): string {
		return <<<'TXT'
Translate these basketball exercises (drills) into Dutch for Dutch basketball coaches. Answer with JSON only, no other text: the same structure, the same number of exercises in the same order, the same keys.

Rules:
- Write the way a Dutch basketball coach talks to coaches: short, concrete and natural, not word for word. Address players and coaches as "je" / "hij" like a coaching sheet does.
- Keep the HTML exactly: the same tags (<p>, <ul>, <ol>, <li>, <strong>, <em>, <br>, <h3>) around the translated text. Do not add or remove paragraphs or list items. "Opstelling:" and "Zo gaat het:" stay as they are.
- Keep the English basketball terms Dutch coaches use: wing, corner, top, helpside, weakside, close-out, drive, kick-out pass, cut, backdoor, screen, pick-and-roll, box-out, fastbreak, outlet pass, rebound, lay-up, floater, hook shot, jumpshot, crossover, pivot, shell drill, lane.
- Use these Dutch terms: schot, schutter, aanval, verdediging, verdediger, aanvaller, bucket (not paint), achterlijn (not baseline), zijlijn, middenlijn, balverlies (not turnover), transitie (not omschakeling), transitie naar aanval / transitie naar verdediging, fast break (not snelle aanval), man-meer-situatie / man-minder-situatie (not overtal / ondertal), uitboxen (box-out), Help & Recover, druk op de bal, opvullen (filling a spot after a pass), stance, triple threat, pivoteren / pivotvoet (not draaivoet), spacing, help (help defense), switch, halve veld / hele veld, verdedigende rebound, aanvallende rebound, vrije worp, vrijeworplijn, elleboog, het screen, Dish-pass (not dump-off pass), finishen / de finish (not afwerken / afwerking), "een drive maken". Players in numbers: 1-tegen-1, 3-tegen-2, 5-tegen-5.
- The title: a short Dutch name; keep a recognisable original drill name (such as "Mikan drill", "Shell drill") as it is.
- Leave names of people, numbers, letters and player labels (1, 2, X1, C) unchanged. A text that is already Dutch stays as it is; an empty text stays empty.
- Do not add explanations or content that is not in the original.
TXT;
	}
}
