<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Reads any pdf with exercises with Claude (Anthropic API, the key of DiagramVision): one or many exercises per file,
 * any layout or language, scanned pages too. Claude gets the pdf itself and answers with the exercises as JSON:
 * title, goal, description, variation, coaching points, coach question, phase, players, intensity, the pages each
 * exercise is on, and suggestions for skills (from the library) and age categories. Nothing is stored here: the app
 * shows a preview and saves the chosen ones as usual. Only for the site administrator. At most DAILY pdfs per workspace
 * per day.
 */
final class ExercisePdfReader {

	public const DAILY     = 30;
	public const MAX_BYTES = 20 * 1024 * 1024;
	public const MAX_PAGES = 100;

	public function __construct( private Context $ctx ) {}

	/** Pages per call to Claude: a long pdf (clinic notes, a book) is read in parts, so no answer gets cut off. */
	public const CHUNK = 12;

	/**
	 * POST exercises/read-pdf (multipart: file, or token of an upload) {from, to}: the exercises that start on pages
	 * from..to (all when absent). The first call stores the pdf for an hour and returns a token; the next parts send
	 * the token instead of the file. The daily limit counts each pdf once.
	 */
	public function read( ?array $file, array $in = [] ): array {
		// Importing exercises is for the site administrator (central bank); coaches add their own by hand.
		if ( ! ExerciseService::may_create( $this->ctx ) || ! ExerciseService::site_admin( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
		if ( ! DiagramVision::configured() ) {
			throw ApiException::invalid( 'ai_unavailable', __( 'Pdf’s lezen met Claude is niet ingesteld. De sitebeheerder zet een Anthropic API-sleutel in wp-admin onder Basketball Coach.', 'online-basketball-coach' ) );
		}
		$token = preg_replace( '/[^a-f0-9]/', '', (string) ( $in['token'] ?? '' ) );
		if ( $token ) {
			$path = self::tmp_dir() . $token . '.pdf';
			if ( ! is_readable( $path ) ) {
				throw ApiException::invalid( 'expired', __( 'Het bestand is niet meer beschikbaar. Kies de pdf opnieuw.', 'online-basketball-coach' ) );
			}
			$bin = (string) file_get_contents( $path ); // phpcs:ignore
		} else {
			if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
				throw ApiException::invalid( 'no_file', __( 'Kies een pdf-bestand.', 'online-basketball-coach' ), [ 'field' => 'file' ] );
			}
			if ( (int) $file['size'] > self::MAX_BYTES ) {
				throw ApiException::invalid( 'too_large', __( 'Deze pdf is groter dan 20 MB. Splits hem in delen.', 'online-basketball-coach' ), [ 'field' => 'file' ] );
			}
			$bin = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore
			if ( 0 !== strncmp( $bin, '%PDF', 4 ) ) {
				throw ApiException::invalid( 'not_pdf', __( 'Dit is geen pdf-bestand.', 'online-basketball-coach' ), [ 'field' => 'file' ] );
			}
			$key   = 'obc_aipdf_' . $this->ctx->club . '_' . gmdate( 'Ymd' );
			$count = (int) get_transient( $key );
			if ( $count >= self::DAILY ) {
				/* translators: %d: maximum per day */
				throw ApiException::invalid( 'ai_limit', sprintf( __( 'Maximaal %d pdf’s per dag laten lezen. Probeer het morgen opnieuw.', 'online-basketball-coach' ), self::DAILY ) );
			}
			set_transient( $key, $count + 1, DAY_IN_SECONDS );
			self::cleanup();
			$token = bin2hex( random_bytes( 16 ) );
			wp_mkdir_p( self::tmp_dir() );
			@file_put_contents( self::tmp_dir() . 'index.html', '' ); // phpcs:ignore
			@file_put_contents( self::tmp_dir() . '.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			file_put_contents( self::tmp_dir() . $token . '.pdf', $bin ); // phpcs:ignore
		}
		$from = max( 1, (int) ( $in['from'] ?? 1 ) );
		$to   = max( $from, min( self::MAX_PAGES, (int) ( $in['to'] ?? self::MAX_PAGES ) ) );
		if ( ! empty( $in['last'] ) ) {
			wp_delete_file( self::tmp_dir() . $token . '.pdf' );
		}

		$skills = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
			$skills[ (int) $s['id'] ] = trim( (string) $s['title'] );
		}
		$cats = [];
		foreach ( PlanService::categories_for( $this->ctx ) as $c ) {
			$cats[ mb_strtoupper( (string) $c['code'] ) ] = (int) $c['id'];
		}
		$res = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 240,
				'headers' => [ 'x-api-key' => DiagramVision::key(), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'model'      => DiagramVision::model(),
						'max_tokens' => 20000,
						'messages'   => [
							[
								'role'    => 'user',
								'content' => [
									// The same pdf for every part: cached, so the next parts cost less.
									[ 'type' => 'document', 'source' => [ 'type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode( $bin ) ], 'cache_control' => [ 'type' => 'ephemeral' ] ],
									[ 'type' => 'text', 'text' => self::prompt( $skills, array_keys( $cats ) ) . self::range_note( $from, $to ) ],
								],
							],
						],
					]
				),
			]
		);
		if ( is_wp_error( $res ) ) {
			error_log( '[obc] anthropic pdf: ' . $res->get_error_message() ); // phpcs:ignore
			throw ApiException::invalid( 'ai_unreachable', __( 'Claude is niet bereikbaar. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 || ! is_array( $body ) ) {
			error_log( '[obc] anthropic pdf ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 500 ) ); // phpcs:ignore
			$msg = 401 === $code ? __( 'De API-sleutel klopt niet. Neem contact op met de platformbeheerder.', 'online-basketball-coach' )
				: ( 413 === $code || ( 400 === $code && str_contains( (string) wp_remote_retrieve_body( $res ), 'page' ) ) ? __( 'Deze pdf is te groot of heeft te veel pagina’s (maximaal 100). Splits hem in delen.', 'online-basketball-coach' ) : __( 'Het lezen van de pdf is niet gelukt. Probeer het opnieuw.', 'online-basketball-coach' ) );
			throw ApiException::invalid( 'ai_error', $msg );
		}
		$text = '';
		foreach ( (array) ( $body['content'] ?? [] ) as $part ) {
			if ( 'text' === ( $part['type'] ?? '' ) ) {
				$text .= (string) $part['text'];
			}
		}
		try {
			$out = self::exercises_from( $text, $skills, $cats );
		} catch ( ApiException $e ) {
			$out = [];
		}
		AuditLogger::log( $this->ctx->club, 'exercise.pdf_read', 'exercise', 0, [ 'exercises' => count( $out ) ] );
		return [ 'exercises' => $out, 'token' => empty( $in['last'] ) ? $token : null, 'from' => $from, 'to' => $to ];
	}

	private static function tmp_dir(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'obc-tmp/';
	}

	/** Stored pdfs older than an hour go. */
	private static function cleanup(): void {
		foreach ( glob( self::tmp_dir() . '*.pdf' ) ?: [] as $f ) {
			if ( filemtime( $f ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	private static function range_note( int $from, int $to ): string {
		if ( 1 === $from && $to >= self::MAX_PAGES ) {
			return '';
		}
		return "\n\nIMPORTANT: this time, only give the exercises whose title or start is on pages {$from} to {$to} (page 1 = the first page of the pdf). An exercise that starts on one of these pages and continues on later pages is included in full. Answer {\"exercises\":[]} if there are none on these pages.";
	}

	/** Claude's answer (JSON with "exercises") → cleaned exercises; skills by exact title, ages by code. */
	public static function exercises_from( string $text, array $skills, array $cats ): array {
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		$data = false !== $a && false !== $b ? json_decode( substr( $text, $a, $b - $a + 1 ), true ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['exercises'] ?? null ) ) {
			throw ApiException::invalid( 'ai_error', __( 'In deze pdf zijn geen oefeningen gevonden.', 'online-basketball-coach' ) );
		}
		$byname = [];
		foreach ( $skills as $id => $t ) {
			$byname[ mb_strtolower( $t ) ] = $id;
		}
		$out = [];
		foreach ( array_slice( $data['exercises'], 0, 60 ) as $x ) {
			if ( ! is_array( $x ) || '' === trim( (string) ( $x['title'] ?? '' ) ) ) {
				continue;
			}
			$str   = static fn( $k, $max = 8000 ) => mb_substr( trim( sanitize_textarea_field( (string) ( $x[ $k ] ?? '' ) ) ), 0, $max );
			$num   = static fn( $k, $max ) => ( $n = (int) ( $x[ $k ] ?? 0 ) ) >= 1 && $n <= $max ? $n : null;
			$sk    = array_values( array_unique( array_filter( array_map( static fn( $t ) => $byname[ mb_strtolower( trim( (string) $t ) ) ] ?? 0, (array) ( $x['skills'] ?? [] ) ) ) ) );
			$ages  = array_values( array_unique( array_filter( array_map( static fn( $c ) => $cats[ mb_strtoupper( trim( (string) $c ) ) ] ?? 0, (array) ( $x['ages'] ?? [] ) ) ) ) );
			$pages = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $x['pages'] ?? [] ) ), static fn( $p ) => $p >= 1 && $p <= self::MAX_PAGES ) ) );
			$out[] = [
				'title'       => mb_substr( trim( sanitize_text_field( (string) $x['title'] ) ), 0, 160 ),
				'goal'        => $str( 'goal', 2000 ),
				'description' => $str( 'description' ),
				'variation'   => $str( 'variation' ),
				'coaching'    => $str( 'coaching_points' ),
				'question'    => $str( 'question', 2000 ),
				'phase'       => in_array( $x['phase'] ?? '', ExerciseService::PHASES, true ) ? $x['phase'] : 'all',
				'min_players' => $num( 'min_players', ExerciseService::MAX_PLAYERS ),
				'intensity'   => $num( 'intensity', 10 ),
				'skill_ids'   => array_slice( $sk, 0, 5 ),
				'category_ids' => $ages,
				'tags'        => array_slice( array_values( array_filter( array_map( static fn( $t ) => mb_substr( trim( sanitize_text_field( (string) $t ) ), 0, 40 ), (array) ( $x['tags'] ?? [] ) ) ) ), 0, 8 ),
				'pages'       => $pages,
			];
		}
		if ( ! $out ) {
			throw ApiException::invalid( 'ai_error', __( 'In deze pdf zijn geen oefeningen gevonden.', 'online-basketball-coach' ) );
		}
		return 'nl' === ExerciseTranslator::language() ? Terms::apply_all( $out ) : $out;
	}

	private static function prompt( array $skills, array $ages ): string {
		$list = implode( "\n", array_map( static fn( $t ) => '- ' . $t, array_values( $skills ) ) );
		$ages = implode( ', ', $ages );
		// A Dutch site: everything in Dutch, as Dutch coaches talk; an English site in English; another: the language of the pdf.
		$lang = 'nl' === ExerciseTranslator::language()
			? '- Write everything in Dutch, the way a Dutch basketball coach talks to coaches: short and concrete, not a word-for-word translation. Keep the English basketball terms Dutch coaches use (wing, corner, top, helpside, weakside, close-out, drive, kick-out pass, cut, screen, pick-and-roll, box-out, fastbreak, outlet pass, rebound, lay-up). Use: schot, schutter, aanval, verdediging, bucket (not paint), achterlijn (not baseline), balverlies (not turnover), schotklok, transitie (also as a verb: "in transitie gaan"), man-meer-situatie / man-minder-situatie (not overtal / ondertal), halve veld / hele veld, verdedigende rebound, aanvallende rebound, vrije worp, voordeel, elleboog, vrijeworplijn, vrije man, contact maken, "een drive maken". Use Dish-pass (not dump-off pass) and finishen / de finish (not afwerken / afwerking). Write numbers of players as 1-tegen-1, 3-tegen-2, 5-tegen-5. If the pdf is already Dutch, keep its wording.'
			: ( 'en' === ExerciseTranslator::language() ? '- Write everything in English, short and concrete, the way basketball coaches talk to coaches. If the pdf is already English, keep its wording.' : '- Keep the language of the pdf; do not translate.' );
		return <<<TXT
This pdf contains one or more basketball exercises (drills) for a coach. Find every separate exercise and answer with JSON only, no other text:

{"exercises":[{"title":"","goal":"","description":"","variation":"","coaching_points":"","question":"","phase":"attack","min_players":8,"intensity":5,"pages":[1],"skills":[],"ages":[],"tags":[]}]}

Rules:
- One entry per exercise, in the order of the pdf. Skip covers, tables of contents, introductions, legends, ads and pages without an exercise.
- Sheets of onlinebasketballcoach.nl: every drill has exactly one "Organisatie" / "Organization" section (the setup). The "Uitvoering" / "Execution" sections after it, also on the next pages, are the next steps of that same drill, never new drills. Start a new exercise only at a new title with its own Organisatie. Organisatie is the set-up: put it in description under "## Opstelling". Each Uitvoering is a step of how it goes: put it under "## Zo gaat het" (with several: "## Zo gaat het 1", "## Zo gaat het 2", and so on).
- An exercise is a drill, game or practice form the players carry out (often called "Drill:", a numbered drill, a named shell drill, etc.). Clinic notes and newsletters also contain theory, rules, philosophy, scouting and team plays: those are not exercises. Do not merge several drills into one; drills can sit in the middle of running text, in columns, or next to their diagrams.
{$lang}
- title: the name of the exercise (keep a recognisable original name, without quotes or the word "Drill:").
- goal: one or two sentences: what the exercise trains.
- description: the set-up and how it goes. Plain text: blank line between paragraphs, "## " before a heading: "## Opstelling" for the organisation or set-up, "## Zo gaat het" for the execution (numbered when there are several steps), "• " before each list item. Keep all steps.
- variation: variations and progressions, same format.
- coaching_points: points of attention / coaching points, as "• " items.
- question: a question the coach can ask the players, only if the pdf has one; else "".
- phase, one of: attack (aanval), defense (verdediging), to_attack (transitie naar aanval), to_defense (transitie naar verdediging), all (warming-up, conditioning, mixed or unclear).
- min_players: the minimum number of players if stated or clear from the setup, else null. intensity 1-10 only if stated, else null.
- pages: the page numbers (1 = first page) the exercise is on, including the page with its drawing.
- skills: up to 3 titles copied exactly from this list of skills that the exercise trains most, or [] if none fits:
{$list}
- ages: age category codes from this list if the pdf says for which age it is, else []: {$ages}
- tags: up to 4 short keywords (in Dutch on a Dutch site). If the sheet has its own "Tags" field, copy those tags exactly instead.
- If the sheet lists "Vaardigheid" / "Vaardigheden" (linked skills) or "Minimaal aantal spelers", use those values for skills and min_players; such fields can be empty, then decide yourself.
- Leave out page footers: copyright notices (such as "onlinebasketballcoach.nl © 2020 INCITE"), website names in footers and page numbers (such as "1 / 2").
- Do not invent content that is not in the pdf (except the Dutch wording). Do not describe drawings in words if the text already explains the exercise.
TXT;
	}
}
