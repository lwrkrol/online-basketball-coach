<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a picture of a drawn exercise (e.g. from an imported pdf) into an editable diagram with Claude (Anthropic API).
 * The platform admin sets the API key (wp-admin → Basketball Coach, or the constant OBC_ANTHROPIC_KEY). Only the
 * picture is sent; the answer is cleaned like any diagram. At most DAILY pictures per club per day.
 */
final class DiagramVision {

	public const DAILY         = 100;
	public const DEFAULT_MODEL = 'claude-sonnet-5-5';

	public function __construct( private Context $ctx ) {}

	public static function key(): string {
		return defined( 'OBC_ANTHROPIC_KEY' ) ? (string) OBC_ANTHROPIC_KEY : (string) get_option( 'obc_anthropic_key', '' );
	}

	public static function model(): string {
		return sanitize_text_field( (string) get_option( 'obc_anthropic_model', '' ) ) ?: self::DEFAULT_MODEL;
	}

	public static function configured(): bool {
		return '' !== trim( self::key() );
	}

	/**
	 * What went wrong at Claude, in plain Dutch, for an error answer of the API (code >= 400). Known causes get their
	 * own text (key, credit, model, busy); otherwise the fallback with Claude's own message, so the cause is visible
	 * without the server log.
	 */
	public static function api_message( int $code, string $raw, string $fallback ): string {
		$err  = json_decode( $raw, true );
		$type = (string) ( $err['error']['type'] ?? '' );
		$msg  = trim( (string) ( $err['error']['message'] ?? '' ) );
		$low  = strtolower( $msg );
		if ( 401 === $code || 'authentication_error' === $type ) {
			return __( 'De API-sleutel klopt niet. De sitebeheerder vult een geldige sleutel in onder Basketball Coach in wp-admin.', 'online-basketball-coach' );
		}
		if ( str_contains( $low, 'credit balance' ) || 'billing_error' === $type ) {
			return __( 'Er is geen tegoed meer op het account bij Anthropic. Zet tegoed op het account (console.anthropic.com → Billing) en probeer het opnieuw.', 'online-basketball-coach' );
		}
		if ( 404 === $code || 'not_found_error' === $type || str_contains( $low, 'model' ) && str_contains( $low, 'not' ) ) {
			/* translators: %s: model name */
			return sprintf( __( 'Het model "%s" is niet beschikbaar. Kies een ander model onder Basketball Coach in wp-admin, of laat het veld leeg voor het standaardmodel.', 'online-basketball-coach' ), self::model() );
		}
		if ( 403 === $code || 'permission_error' === $type ) {
			return __( 'Deze API-sleutel mag dit niet gebruiken. Controleer de sleutel en het model onder Basketball Coach in wp-admin.', 'online-basketball-coach' );
		}
		if ( 429 === $code || 'rate_limit_error' === $type ) {
			return __( 'Er gaan nu te veel verzoeken naar Claude. Probeer het over een minuut opnieuw.', 'online-basketball-coach' );
		}
		if ( $code >= 500 || 'overloaded_error' === $type || 'api_error' === $type ) {
			return __( 'Claude is even overbelast. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' );
		}
		/* translators: %s: error message from Claude (English) */
		return '' !== $msg ? $fallback . ' ' . sprintf( __( '(Melding van Claude: %s)', 'online-basketball-coach' ), mb_substr( $msg, 0, 200 ) ) : $fallback;
	}

	private static function prompt(): string {
		return <<<'TXT'
You convert a picture of a basketball exercise diagram into JSON for a drawing tool. Answer with JSON only, no other text.

Coordinates are in units of 10 cm on a FIBA court of 15 x 28 m. x runs 0 (left sideline) to 150 (right sideline).
- Half court ("size":"half"): y runs 0 (baseline with the basket) to 140 (midline). The basket ring is at (75, 15.75); the free-throw line at y = 58; the lane is x 50.5..99.5; the three-point arc has radius 67.5 around the basket and straight parts at x = 9 and x = 141 up to y = 29.9.
- Full court ("size":"full"): y runs 0..280, the second basket at (75, 264.25), midline y = 140.
Use the half court when the picture shows one basket. If that basket is at the bottom of the picture, mirror vertically (y = 140 - y) so the basket is at the top. Keep left and right as in the picture.

Schema:
{"field":{"size":"half"|"full"},"objects":[ ... ]}
Objects:
- Player: {"kind":"player","style":"attack"|"ball"|"alt"|"defense","label":"1","x":75,"y":95}
  attack = a number without circle; ball = a number with a circle around it (player with the ball); alt = a filled circle with a number; defense = an X or a number preceded by X (label "X1", "X2", or "X" if no number). If an object is clearly drawn in a colour, add "color" with one of "blue", "red", "orange", "green", "purple", "grey" (players, lines and text alike); leave it out for black or dark lines.
- Line: {"kind":"line","type":"move"|"pass"|"dribble"|"screen","nodes":[{"t":"M","x":..,"y":..},{"t":"L","x":..,"y":..},{"t":"Q","cx":..,"cy":..,"x":..,"y":..}]}
  move = solid line with arrow; pass = dashed line with arrow; dribble = wavy/zigzag line with arrow; screen = line ending in a short perpendicular bar. The first node is "M" at the start, the last node is at the arrow tip or bar. Use "Q" (quadratic curve, cx/cy the control point) for curves, "L" for straight parts, at most 6 nodes. Start lines at the edge of the player, not in its centre.
- Other: {"kind":"misc","what":"ball"|"pylon"|"pole"|"basket"|"text","x":..,"y":..,"rot":0,"label":""} (pylon = cone, pole = flag/stick; text only for written words on the court, label = the words). Do not add the court's own basket.

Ignore the court lines themselves, titles, legends and logos. Be precise about positions.
TXT;
	}

	/** POST exercises/recognize {image: data url} → {diagram} */
	public function recognize( array $in ): array {
		if ( ! ExerciseService::may_create( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
		if ( ! ExerciseService::diagrams_enabled( $this->ctx ) ) {
			throw ApiException::invalid( 'diagrams_unavailable', __( 'Diagrammen zijn voorlopig alleen beschikbaar voor basketbal.', 'online-basketball-coach' ) );
		}
		if ( ! self::configured() ) {
			throw ApiException::invalid( 'ai_unavailable', __( 'Tekeningen herkennen is niet ingesteld. De sitebeheerder zet een API-sleutel onder Basketball Coach in wp-admin.', 'online-basketball-coach' ) );
		}
		$img = (string) ( $in['image'] ?? '' );
		if ( strlen( $img ) > ExerciseService::MAX_UNDERLAY || ! preg_match( '#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#', $img, $m ) ) {
			throw ApiException::invalid( 'invalid_image', __( 'De afbeelding kon niet worden gelezen.', 'online-basketball-coach' ), [ 'field' => 'image' ] );
		}
		$count_key = 'obc_ai_' . $this->ctx->club . '_' . gmdate( 'Ymd' );
		$count     = (int) get_transient( $count_key );
		if ( $count >= self::DAILY ) {
			/* translators: %d: maximum per day */
			throw ApiException::invalid( 'ai_limit', sprintf( __( 'Maximaal %d tekeningen per dag laten herkennen. Probeer het morgen opnieuw.', 'online-basketball-coach' ), self::DAILY ) );
		}
		set_transient( $count_key, $count + 1, DAY_IN_SECONDS );

		$res = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 150,
				'headers' => [ 'x-api-key' => self::key(), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'model'      => self::model(),
						'max_tokens' => 12000,
						'messages'   => [
							[
								'role'    => 'user',
								'content' => [
									[ 'type' => 'image', 'source' => [ 'type' => 'base64', 'media_type' => 'image/' . $m[1], 'data' => $m[2] ] ],
									[ 'type' => 'text', 'text' => self::prompt() ],
								],
							],
						],
					]
				),
			]
		);
		if ( is_wp_error( $res ) ) {
			error_log( '[online-basketball-coach] anthropic: ' . $res->get_error_message() ); // phpcs:ignore
			throw ApiException::invalid( 'ai_unreachable', __( 'De herkenning is niet bereikbaar. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 || ! is_array( $body ) ) {
			error_log( '[online-basketball-coach] anthropic ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 500 ) ); // phpcs:ignore
			throw ApiException::invalid( 'ai_error', self::api_message( $code, (string) wp_remote_retrieve_body( $res ), __( 'Het herkennen is niet gelukt. Probeer het opnieuw of teken het diagram zelf.', 'online-basketball-coach' ) ) );
		}
		$text = '';
		foreach ( (array) ( $body['content'] ?? [] ) as $part ) {
			if ( 'text' === ( $part['type'] ?? '' ) ) {
				$text .= (string) $part['text'];
			}
		}
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		$data = false !== $a && false !== $b ? json_decode( substr( $text, $a, $b - $a + 1 ), true ) : null;
		if ( ! is_array( $data ) ) {
			throw ApiException::invalid( 'ai_error', __( 'Het herkennen is niet gelukt. Probeer het opnieuw of teken het diagram zelf.', 'online-basketball-coach' ) );
		}
		$size = 'full' === ( $data['field']['size'] ?? '' ) ? 'full' : 'half';
		$d    = ExerciseService::diagram( [ 'field' => [ 'size' => $size, 'margin' => false ], 'objects' => $data['objects'] ?? [] ] );
		AuditLogger::log( $this->ctx->club, 'exercise.diagram_recognized', 'exercise', 0, [ 'objects' => count( $d['objects'] ) ] );
		return [ 'diagram' => $d ];
	}
}
