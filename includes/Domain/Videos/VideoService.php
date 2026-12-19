<?php
namespace OBC\Domain\Videos;

use OBC\Domain\Core\ClubService;
use OBC\Domain\Plans\ExerciseService;
use OBC\Domain\Plans\SkillLibrary;
use OBC\Domain\Plans\SkillMedia;
use OBC\Domain\Plans\TrainingService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Audit\AuditLogger;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Db;
use OBC\Infrastructure\Input;
use OBC\Infrastructure\Repositories\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Video's: coaches share videos (YouTube or Vimeo links) per topic, with what to look for, chapters, a skill and ages,
 * questions and answers, and "add to training". Over all workspaces, as with exercises:
 * - mine: only the coach who posted it (and the site administrators);
 * - all:  every coach of the site. Videos posted in the central workspace are always for all coaches.
 * The site administrator can feature a video ("Uitgelicht") and can edit or remove any video and comment.
 * A video keeps the name of its skill and the codes of its age categories, so other coaches see them in their own
 * library (matched by title and code). Video ids are unique over the whole table.
 */
final class VideoService {

	public const VISIBILITY   = [ 'mine', 'all' ];
	public const MAX_CHAPTERS = 12;

	public function __construct( private Context $ctx ) {}

	/** Topics: the themes of the leerlijn, plus team agreements and other. Key => label. */
	public static function topics(): array {
		return [
			'samenspelen'    => __( 'Samenspelen', 'online-basketball-coach' ),
			'verdedigen'     => __( 'Verdedigen', 'online-basketball-coach' ),
			'transitie'      => __( 'Transitie', 'online-basketball-coach' ),
			'passen'         => __( 'Passen en vangen', 'online-basketball-coach' ),
			'schieten'       => __( 'Schieten', 'online-basketball-coach' ),
			'eentegeneen'    => __( '1-tegen-1', 'online-basketball-coach' ),
			'dribbelen'      => __( 'Dribbelen', 'online-basketball-coach' ),
			'afwerken'       => __( 'Lay-ups en finishen', 'online-basketball-coach' ),
			'rebounden'      => __( 'Rebounden', 'online-basketball-coach' ),
			'voetenwerk'     => __( 'Voetenwerk', 'online-basketball-coach' ),
			'balvaardigheid' => __( 'Balvaardigheid', 'online-basketball-coach' ),
			'bewegen'        => __( 'Veelzijdig bewegen', 'online-basketball-coach' ),
			'teamafspraken'  => __( 'Teamafspraken', 'online-basketball-coach' ),
			'overig'         => __( 'Overig', 'online-basketball-coach' ),
		];
	}

	/** Every coach in his workspace, and the site administrator, looks and posts. */
	public static function may_view( Context $ctx ): bool {
		return ExerciseService::may_create( $ctx ) || $ctx->can( 'team.read' ) || ExerciseService::site_admin( $ctx );
	}

	private function admin(): bool {
		return ExerciseService::site_admin( $this->ctx );
	}

	private function central(): int {
		return ClubService::central_id( false );
	}

	private function need_view(): void {
		if ( ! self::may_view( $this->ctx ) ) {
			throw ApiException::forbidden();
		}
	}

	private static function table( string $t = 'videos' ): string {
		return Db::table( $t );
	}

	private function mine( array $r ): bool {
		return (int) $r['club_id'] === (int) $this->ctx->club && $this->ctx->user && (int) $r['created_by'] === (int) $this->ctx->user;
	}

	private function sees( array $r ): bool {
		return $this->admin() || (int) $r['club_id'] === (int) $this->ctx->club || 'all' === $r['visibility'] || (int) $r['club_id'] === $this->central();
	}

	private function may_edit( array $r ): bool {
		return $this->admin() || $this->mine( $r );
	}

	private function find( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $r ?: null;
	}

	private function row( int $id ): array {
		$this->need_view();
		$r = $this->find( $id );
		if ( ! $r || ! $this->sees( $r ) ) {
			throw ApiException::not_found();
		}
		return $r;
	}

	/** GET videos: the wall, newest first, with what the app needs for its filters. */
	public function list( array $q = [] ): array {
		global $wpdb;
		$this->need_view();
		$t    = self::table();
		$rows = $this->admin()
			? (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY created_at DESC, id DESC", ARRAY_A ) // phpcs:ignore
			: (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE club_id = %d OR club_id = %d OR visibility = 'all' ORDER BY created_at DESC, id DESC", $this->ctx->club, $this->central() ), ARRAY_A ); // phpcs:ignore
		$counts = [];
		if ( $rows ) {
			$ids = implode( ',', array_map( static fn( $r ) => (int) $r['id'], $rows ) );
			foreach ( (array) $wpdb->get_results( 'SELECT video_id, COUNT(*) AS n FROM ' . self::table( 'video_comments' ) . " WHERE video_id IN ({$ids}) GROUP BY video_id", ARRAY_A ) as $c ) { // phpcs:ignore
				$counts[ (int) $c['video_id'] ] = (int) $c['n'];
			}
		}
		$cats = [];
		foreach ( $this->ctx->repo( 'categories' )->all() as $c ) {
			$cats[] = [ 'id' => (int) $c['id'], 'name' => (string) $c['name'] ];
		}
		$tmap   = array_column( \OBC\Domain\Plans\PlanService::types_for( $this->ctx ), null, 'id' );
		$skills = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
			$t        = ! empty( $s['type_id'] ) ? ( $tmap[ (int) $s['type_id'] ] ?? null ) : null;
			$skills[] = [ 'id' => (int) $s['id'], 'title' => (string) $s['title'], 'type' => $t ? [ 'id' => (int) $t['id'], 'name' => (string) $t['name'], 'color' => (string) ( $t['color'] ?? '' ) ] : null ];
		}
		usort( $skills, static fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
		return [
			'items'      => array_map( fn( $r ) => $this->present( $r, (int) ( $counts[ (int) $r['id'] ] ?? 0 ) ), $rows ),
			'topics'     => array_map( static fn( $k, $v ) => [ 'key' => $k, 'label' => $v ], array_keys( self::topics() ), self::topics() ),
			'categories' => $cats,
			'skills'     => $skills,
			'can_post'   => true,
			'can_pin'    => $this->admin(),
			'ai'         => \OBC\Domain\Plans\DiagramVision::configured(),
			'is_central' => (int) $this->ctx->club === $this->central(),
			'me'         => (int) $this->ctx->user,
		];
	}

	/** GET videos/{id}: one video with its questions and answers. */
	public function get( int $id ): array {
		global $wpdb;
		$r        = $this->row( $id );
		$comments = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'video_comments' ) . ' WHERE video_id = %d ORDER BY id', $id ), ARRAY_A ); // phpcs:ignore
		return [ 'item' => $this->present( $r, count( $comments ), true ) + [
			'comments' => array_map(
				fn( $c ) => [
					'id'       => (int) $c['id'],
					'author'   => $this->name( (int) $c['user_id'] ),
					'is_tc'    => $this->is_admin_user( (int) $c['user_id'] ),
					'body'     => (string) $c['body'],
					'at'       => (string) $c['created_at'],
					'can_edit' => $this->admin() || ( $this->ctx->user && (int) $c['user_id'] === (int) $this->ctx->user ),
				],
				$comments
			),
		] ];
	}

	/** POST videos: in the coach's own workspace. */
	public function create( array $in ): array {
		$this->need_view();
		$data = $this->fields( $in, true ) + [ 'created_by' => (int) $this->ctx->user ];
		if ( (int) $this->ctx->club === $this->central() ) {
			$data['visibility'] = 'all';
		}
		$id = $this->ctx->repo( 'videos' )->insert( $data );
		AuditLogger::log( $this->ctx->club, 'video.created', 'video', $id );
		return [ 'item_id' => $id ] + $this->get( $id );
	}

	/** PATCH videos/{id}: the poster or the site administrator. */
	public function update( int $id, array $in ): array {
		$r = $this->row( $id );
		if ( ! $this->may_edit( $r ) ) {
			throw ApiException::forbidden();
		}
		$data = $this->fields( $in, false );
		if ( (int) $r['club_id'] === $this->central() ) {
			unset( $data['visibility'] );
		}
		Repository::for( 'videos', (int) $r['club_id'] )->update( $id, $data );
		AuditLogger::log( $this->ctx->club, 'video.updated', 'video', $id );
		return $this->get( $id );
	}

	/** DELETE videos/{id}: the poster or the site administrator; its comments go with it. */
	public function delete( int $id ): array {
		global $wpdb;
		$r = $this->row( $id );
		if ( ! $this->may_edit( $r ) ) {
			throw ApiException::forbidden();
		}
		$wpdb->delete( self::table( 'video_comments' ), [ 'video_id' => $id ] );
		$wpdb->delete( self::table(), [ 'id' => $id ] );
		AuditLogger::log( $this->ctx->club, 'video.deleted', 'video', $id );
		return [ 'deleted' => true ];
	}

	/** POST videos/{id}/comments {body}: every coach who sees the video. */
	public function comment( int $id, array $in ): array {
		$r    = $this->row( $id );
		$body = trim( Input::text( $in, 'body', 2000 ) );
		if ( '' === $body ) {
			throw ApiException::invalid( 'required', __( 'Schrijf een vraag of reactie.', 'online-basketball-coach' ), [ 'field' => 'body' ] );
		}
		Repository::for( 'video_comments', (int) $r['club_id'] )->insert( [ 'video_id' => $id, 'user_id' => (int) $this->ctx->user, 'body' => $body ] );
		return $this->get( $id );
	}

	/** DELETE videos/{id}/comments/{n}: the writer or the site administrator. */
	public function uncomment( int $id, int $cid ): array {
		global $wpdb;
		$this->row( $id );
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'video_comments' ) . ' WHERE id = %d', $cid ), ARRAY_A ); // phpcs:ignore
		if ( ! $c || (int) $c['video_id'] !== $id ) {
			throw ApiException::not_found();
		}
		if ( ! $this->admin() && (int) $c['user_id'] !== (int) $this->ctx->user ) {
			throw ApiException::forbidden();
		}
		$wpdb->delete( self::table( 'video_comments' ), [ 'id' => $cid ] );
		return $this->get( $id );
	}

	/**
	 * POST videos/{id}/training {training_id, block, minutes?, start?}: the video as a part of one of the coach's trainings
	 * (title, link and what to look for).
	 */
	public function to_training( int $id, array $in ): array {
		$r     = $this->row( $id );
		$start = null;
		if ( '' !== trim( (string) ( $in['start'] ?? '' ) ) ) {
			$start = self::seconds( is_scalar( $in['start'] ) ? trim( (string) $in['start'] ) : '' );
			if ( null === $start ) {
				throw ApiException::invalid( 'invalid_start', __( 'Vul het startmoment in als minuten:seconden, bijvoorbeeld 2:30.', 'online-basketball-coach' ), [ 'field' => 'start' ] );
			}
		}
		$notes = trim( html_entity_decode( wp_strip_all_tags( str_replace( [ '</p>', '<br>', '<br />', '</li>' ], "\n", (string) $r['notes'] ) ), ENT_QUOTES, 'UTF-8' ) );
		$head  = $start ? sprintf( /* translators: %s: time like 2:30 */ __( 'Video vanaf %s:', 'online-basketball-coach' ), self::clock( $start ) ) : __( 'Video:', 'online-basketball-coach' );
		$text  = trim( $head . ' ' . self::at( (string) $r['url'], (int) $start ) . "\n\n" . preg_replace( "/\n{3,}/", "\n\n", $notes ) );
		$item = [ 'exercise_id' => null, 'title' => mb_substr( (string) $r['title'], 0, 160 ), 'text' => mb_substr( $text, 0, 4000 ), 'note' => '', 'minutes' => is_numeric( $in['minutes'] ?? null ) ? max( 0, min( 240, (int) $in['minutes'] ) ) : 0 ];
		$out  = ( new TrainingService( $this->ctx ) )->append_items( Input::int( $in, 'training_id' ), Input::int( $in, 'block' ), [ $item ] );
		AuditLogger::log( $this->ctx->club, 'video.to_training', 'video', $id, [ 'training' => Input::int( $in, 'training_id' ) ] );
		return $out;
	}

	private function fields( array $in, bool $all ): array {
		$out = [];
		if ( $all || array_key_exists( 'title', $in ) ) {
			$out['title'] = Input::required( Input::str( $in, 'title', 160 ), 'title' );
		}
		if ( $all || array_key_exists( 'url', $in ) ) {
			$url = SkillMedia::video( (string) ( $in['url'] ?? '' ), 'url' )['url'];
			if ( ! self::provider( $url ) ) {
				throw ApiException::invalid( 'invalid_url', __( 'Plak een link van YouTube of Vimeo.', 'online-basketball-coach' ), [ 'field' => 'url' ] );
			}
			$out['url'] = $url;
		}
		if ( $all || array_key_exists( 'topic', $in ) ) {
			$out['topic'] = Input::enum( $in, 'topic', array_keys( self::topics() ), 'overig' );
		}
		if ( $all || array_key_exists( 'notes', $in ) ) {
			$html = is_scalar( $in['notes'] ?? null ) ? \OBC\Domain\Wiki\WikiService::clean( (string) $in['notes'] ) : '';
			$text = trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
			if ( mb_strlen( $text ) > 4000 || strlen( $html ) > 20000 ) {
				throw ApiException::invalid( 'too_long', __( 'De tekst is te lang.', 'online-basketball-coach' ), [ 'field' => 'notes' ] );
			}
			$out['notes'] = '' === $text ? null : $html;
		}
		if ( $all || array_key_exists( 'visibility', $in ) ) {
			$out['visibility'] = Input::enum( $in, 'visibility', self::VISIBILITY, 'all' );
		}
		if ( $all || array_key_exists( 'skill_ids', $in ) || array_key_exists( 'skill_id', $in ) ) {
			$ids  = array_key_exists( 'skill_ids', $in ) ? array_map( 'intval', (array) ( $in['skill_ids'] ?? [] ) ) : [ Input::int( $in, 'skill_id' ) ];
			$ids  = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 20 );
			$rows = array_column( SkillLibrary::visible_rows( $this->ctx ), null, 'id' );
			if ( array_diff( $ids, array_map( 'intval', array_keys( $rows ) ) ) ) {
				throw ApiException::invalid( 'invalid_skill', __( 'Kies een vaardigheid uit de bibliotheek.', 'online-basketball-coach' ), [ 'field' => 'skill_ids' ] );
			}
			// The names go with the video, so other coaches find the skills in their own library.
			$titles               = array_map( static fn( $i ) => mb_substr( (string) $rows[ $i ]['title'], 0, 160 ), $ids );
			$out['skill_ids']     = $ids ? implode( ',', $ids ) : null;
			$out['skill_titles']  = $ids ? wp_json_encode( $titles ) : null;
			$out['skill_id']      = $ids[0] ?? null;
			$out['skill_title']   = $titles[0] ?? null;
		}
		if ( $all || array_key_exists( 'category_ids', $in ) ) {
			$codes = [];
			foreach ( $this->ctx->repo( 'categories' )->all() as $c ) {
				if ( in_array( (int) $c['id'], array_map( 'intval', (array) ( $in['category_ids'] ?? [] ) ), true ) ) {
					$codes[] = strtoupper( (string) $c['code'] );
				}
			}
			$out['category_codes'] = $codes ? implode( ',', array_unique( $codes ) ) : null;
		}
		if ( $all || array_key_exists( 'chapters', $in ) ) {
			$ch = [];
			foreach ( array_slice( (array) ( $in['chapters'] ?? [] ), 0, self::MAX_CHAPTERS ) as $c ) {
				$label = is_array( $c ) ? trim( sanitize_text_field( (string) ( $c['label'] ?? '' ) ) ) : '';
				$at    = is_array( $c ) ? self::seconds( $c['at'] ?? '' ) : null;
				if ( '' !== $label && null !== $at ) {
					$ch[] = [ 'at' => $at, 'label' => mb_substr( $label, 0, 120 ) ];
				}
			}
			usort( $ch, static fn( $a, $b ) => $a['at'] <=> $b['at'] );
			$out['chapters'] = $ch ? wp_json_encode( $ch ) : null;
		}
		if ( array_key_exists( 'transcript', $in ) ) {
			$tx = self::transcript_text( is_scalar( $in['transcript'] ) ? (string) $in['transcript'] : '' );
			if ( mb_strlen( $tx ) > self::MAX_TRANSCRIPT ) {
				throw ApiException::invalid( 'too_long', __( 'Het transcript is te lang.', 'online-basketball-coach' ), [ 'field' => 'transcript' ] );
			}
			$out['transcript'] = '' === $tx ? null : $tx;
		}
		if ( array_key_exists( 'summary', $in ) ) {
			$sum = self::clean_summary( is_scalar( $in['summary'] ) ? (string) $in['summary'] : '' );
			if ( mb_strlen( $sum ) > 8000 ) {
				throw ApiException::invalid( 'too_long', __( 'De samenvatting is te lang.', 'online-basketball-coach' ), [ 'field' => 'summary' ] );
			}
			$out['summary'] = '' === $sum ? null : $sum;
		}
		if ( array_key_exists( 'pinned', $in ) ) {
			if ( ! $this->admin() ) {
				throw ApiException::forbidden();
			}
			$out['pinned'] = empty( $in['pinned'] ) ? 0 : 1;
		}
		return $out;
	}

	/** The video's skills as [id in the poster's library, name], in the chosen order (older videos: the single skill). */
	public static function skill_pairs( array $r ): array {
		$ids    = array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $r['skill_ids'] ?? '' ) ) ) ) );
		$titles = json_decode( (string) ( $r['skill_titles'] ?? '' ), true );
		if ( $ids && is_array( $titles ) && count( $titles ) === count( $ids ) ) {
			return array_map( static fn( $i, $t ) => [ $i, (string) $t ], $ids, $titles );
		}
		return ! empty( $r['skill_title'] ) ? [ [ (int) $r['skill_id'], (string) $r['skill_title'] ] ] : [];
	}

	public const MAX_TRANSCRIPT = 150000;

	/**
	 * A transcript as stored: plain text, or subtitles (SRT or WebVTT) made into one line per caption with its start
	 * time ("2:31 Kijk eerst naar de verdediger."), repeated lines of rolling captions left out.
	 */
	public static function transcript_text( string $raw ): string {
		$raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		$cue = '/^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})[.,]\d{1,3}\s*-->/';
		$lines = explode( "\n", $raw );
		if ( ! array_filter( $lines, static fn( $l ) => preg_match( $cue, $l ) ) ) {
			$text = trim( sanitize_textarea_field( $raw ) );
			return (string) preg_replace( "/\n{3,}/", "\n\n", $text );
		}
		$out  = [];
		$at   = null;
		$buf  = [];
		$last = '';
		$flush = static function () use ( &$out, &$at, &$buf, &$last ): void {
			$t = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( implode( ' ', $buf ) ) ) );
			$t = html_entity_decode( $t, ENT_QUOTES, 'UTF-8' );
			if ( null !== $at && '' !== $t && $t !== $last ) {
				$out[] = self::clock( $at ) . ' ' . $t;
				$last  = $t;
			}
			$at  = null;
			$buf = [];
		};
		foreach ( $lines as $l ) {
			if ( preg_match( $cue, $l, $m ) ) {
				$flush();
				$at = (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
			} elseif ( '' === trim( $l ) ) {
				$flush();
			} elseif ( null !== $at && ! preg_match( '/^\d+$/', trim( $l ) ) ) {
				$buf[] = preg_replace( '/<[^>]*>/', '', $l ); // vtt styling such as <c> and <00:00:01.000>
			}
		}
		$flush();
		return sanitize_textarea_field( implode( "\n", $out ) );
	}

	/** Tags a summary may have (the editor: bold, italic, lists, subheading). */
	private const SUMMARY_TAGS = [ 'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 'ul' => [], 'ol' => [], 'li' => [], 'h4' => [], 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ];

	/**
	 * A summary as saved: html from the editor is cleaned; plain text (older summaries, the API) stays plain text.
	 *
	 * @param string $v Raw value.
	 */
	public static function clean_summary( string $v ): string {
		$v = trim( $v );
		if ( ! preg_match( '/<[a-z]/i', $v ) ) {
			return trim( sanitize_textarea_field( $v ) );
		}
		$v = force_balance_tags( wp_kses( $v, self::SUMMARY_TAGS ) );
		$v = trim( preg_replace( '#^(<p>(\s|&nbsp;|<br\s*/?>)*</p>)+|(<p>(\s|&nbsp;|<br\s*/?>)*</p>)+$#', '', $v ) );
		return '' === trim( wp_strip_all_tags( $v ) ) ? '' : $v;
	}

	/**
	 * Claude's answer (light markdown: "## kop", "- punt", "1. punt", **vet**, *schuin*) as html for the summary.
	 *
	 * @param string $text Answer.
	 */
	public static function summary_html( string $text ): string {
		$text = trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', trim( $text ) ) );
		// Claude sometimes answers in html (whole or partly): keep the allowed tags instead of showing them as text.
		if ( preg_match( '#<(p|ul|ol|li|h[1-6]|div)\b#i', $text ) ) {
			$text = preg_replace( [ '#<(/?)h[1-6]\b[^>]*>#i', '#>\s+<#' ], [ '<$1h4>', '><' ], $text );
			return self::clean_summary( preg_replace( '#\*\*(.+?)\*\*#u', '<strong>$1</strong>', $text ) );
		}
		$inline = static function ( string $t ): string {
			$t = wp_kses( trim( $t ), [ 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 'br' => [] ] ); // inline tags stay, the rest goes
			$t = preg_replace( '/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $t );
			return preg_replace( '/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/u', '<em>$1</em>', $t );
		};
		$out  = '';
		$list = '';
		$para = [];
		$flush = static function () use ( &$out, &$list, &$para ) {
			if ( $para ) {
				$out .= '<p>' . implode( '<br>', $para ) . '</p>';
				$para = [];
			}
			if ( '' !== $list ) {
				$out .= '</' . $list . '>';
				$list = '';
			}
		};
		foreach ( preg_split( '/\R/u', str_replace( "\r", '', $text ) ) as $line ) {
			if ( '' === trim( $line ) ) {
				$flush();
				continue;
			}
			if ( preg_match( '/^\s*#{1,6}\s+(.+)$/u', $line, $m ) ) {
				$flush();
				$out .= '<h4>' . $inline( trim( $m[1], " *\t" ) ) . '</h4>';
				continue;
			}
			$kind = preg_match( '/^\s*[-•*]\s+(.+)$/u', $line, $m ) ? 'ul' : ( preg_match( '/^\s*\d+[.)]\s+(.+)$/u', $line, $m ) ? 'ol' : '' );
			if ( '' !== $kind ) {
				if ( $para ) {
					$out .= '<p>' . implode( '<br>', $para ) . '</p>';
					$para = [];
				}
				if ( $list !== $kind ) {
					if ( '' !== $list ) {
						$out .= '</' . $list . '>';
					}
					$out .= '<' . $kind . '>';
					$list = $kind;
				}
				$out .= '<li>' . $inline( $m[1] ) . '</li>';
				continue;
			}
			if ( '' !== $list ) {
				$out .= '</' . $list . '>';
				$list = '';
			}
			$para[] = $inline( $line );
		}
		$flush();
		return self::clean_summary( $out );
	}

	/** A saved summary for the app; one with escaped tags (1.16.2, Claude answered in html) is shown as html again. */
	private static function summary_out( string $v ): string {
		if ( ! preg_match( '#&lt;/?(p|ul|ol|li|h[1-6]|strong|em|b|i|u|br)\s*/?&gt;#i', $v ) ) {
			return $v;
		}
		$v = preg_replace( '#&lt;(/?)h[1-6]\s*&gt;#i', '<$1h4>', $v );
		$v = preg_replace( '#&lt;(/?)(p|ul|ol|li|strong|em|b|i|u|br)\s*/?&gt;#i', '<$1$2>', $v );
		$v = preg_replace( '#<p>\s*(<(?:p|ul|ol|h4)>)#i', '$1', $v ); // a block that ended up inside a paragraph
		$v = preg_replace( '#(</(?:p|ul|ol|h4)>)\s*</p>#i', '$1', $v );
		return self::clean_summary( $v );
	}

	/** GET videos/zoek?q=: ids of the videos you see whose transcript or summary has every word. */
	public function search( array $q ): array {
		$this->need_view();
		$words = array_filter( preg_split( '/\s+/', mb_strtolower( trim( (string) ( $q['q'] ?? '' ) ) ) ) ?: [], static fn( $w ) => mb_strlen( $w ) > 1 );
		if ( ! $words ) {
			return [ 'ids' => [] ];
		}
		global $wpdb;
		$ids = [];
		foreach ( (array) $wpdb->get_results( 'SELECT id, club_id, visibility, transcript, summary FROM ' . self::table() . " WHERE transcript IS NOT NULL OR summary IS NOT NULL", ARRAY_A ) as $r ) { // phpcs:ignore
			$hay = mb_strtolower( (string) $r['transcript'] . ' ' . wp_strip_all_tags( (string) $r['summary'] ) );
			if ( $this->sees( $r ) && ! array_filter( $words, static fn( $w ) => false === mb_strpos( $hay, $w ) ) ) {
				$ids[] = (int) $r['id'];
			}
		}
		return [ 'ids' => $ids ];
	}

	public const DAILY_SUMMARIES = 30;

	/**
	 * POST videos/{id}/samenvatting: Claude writes a summary from the transcript (the poster or the site administrator); it is saved
	 * as the video's summary, which they can change afterwards.
	 */
	public function summarize( int $id ): array {
		$r = $this->row( $id );
		if ( ! $this->may_edit( $r ) ) {
			throw ApiException::forbidden();
		}
		$tx = trim( (string) $r['transcript'] );
		if ( '' === $tx ) {
			throw ApiException::invalid( 'no_transcript', __( 'Voeg eerst een transcript toe.', 'online-basketball-coach' ) );
		}
		if ( ! \OBC\Domain\Plans\DiagramVision::configured() ) {
			throw ApiException::invalid( 'ai_off', __( 'Samenvatten staat niet aan: de sitebeheerder zet hiervoor een API-sleutel onder Basketball Coach in wp-admin.', 'online-basketball-coach' ) );
		}
		$key   = 'obc_video_sum_' . (int) $this->ctx->club . '_' . gmdate( 'Ymd' );
		$count = (int) get_transient( $key );
		if ( $count >= self::DAILY_SUMMARIES ) {
			/* translators: %d: maximum per day */
			throw ApiException::invalid( 'ai_limit', sprintf( __( 'Maximaal %d samenvattingen per dag. Probeer het morgen opnieuw.', 'online-basketball-coach' ), self::DAILY_SUMMARIES ) );
		}
		set_transient( $key, $count + 1, DAY_IN_SECONDS );
		$prompt = "Je schrijft voor basketbalcoaches, ook jonge en beginnende coaches. Hieronder staat het transcript van de video \"" . $r['title'] . "\".\n\n"
			. "Schrijf in gewoon Nederlands een samenvatting van hoogstens 200 woorden, in deze opbouw:\n- eerst in één of twee zinnen waar de video over gaat;\n- dan de regel \"## Belangrijkste punten\" met daaronder de punten voor de training als korte regels die met \"- \" beginnen; zet het kernwoord van elk punt tussen ** (vet);\n- dan de regel \"## Mee naar de training\" met één of twee zinnen over hoe je het in een training gebruikt.\nGebruik deze termen: finishen (niet afwerken), transitie (niet omschakeling), fast break, pivotvoet, het screen, Dish-pass, druk op de bal, spacing, Help & Recover. Geen inleiding of afsluiting, alleen de samenvatting. Schrijf gewone tekst met deze tekens, geen html-codes.\n\n"
			. "Transcript:\n" . mb_substr( $tx, 0, 60000 );
		$res = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 150,
				'headers' => [ 'x-api-key' => \OBC\Domain\Plans\DiagramVision::key(), 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'model'      => \OBC\Domain\Plans\DiagramVision::model(),
						'max_tokens' => 6000,
						'messages'   => [ [ 'role' => 'user', 'content' => $prompt ] ],
					]
				),
			]
		);
		if ( is_wp_error( $res ) ) {
			error_log( '[online-basketball-coach] anthropic: ' . $res->get_error_message() ); // phpcs:ignore
			throw ApiException::invalid( 'ai_unreachable', __( 'Samenvatten is nu niet bereikbaar. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$text = '';
		foreach ( (array) ( is_array( $body ) ? ( $body['content'] ?? [] ) : [] ) as $part ) {
			if ( 'text' === ( $part['type'] ?? '' ) ) {
				$text .= (string) $part['text'];
			}
		}
		$text = self::summary_html( \OBC\Domain\Plans\Terms::apply( $text ) );
		if ( $code >= 400 ) {
			error_log( '[online-basketball-coach] anthropic ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $res ), 0, 500 ) ); // phpcs:ignore
			throw ApiException::invalid( 'ai_error', \OBC\Domain\Plans\DiagramVision::api_message( $code, (string) wp_remote_retrieve_body( $res ), __( 'Het samenvatten is niet gelukt. Probeer het opnieuw of schrijf de samenvatting zelf.', 'online-basketball-coach' ) ) );
		}
		if ( '' === $text ) {
			throw ApiException::invalid( 'ai_error', __( 'Claude gaf geen samenvatting terug. Probeer het opnieuw of schrijf de samenvatting zelf.', 'online-basketball-coach' ) );
		}
		Repository::for( 'videos', (int) $r['club_id'] )->update( $id, [ 'summary' => mb_substr( $text, 0, 8000 ) ] );
		AuditLogger::log( $this->ctx->club, 'video.summarized', 'video', $id );
		return $this->get( $id ) + [ 'notice' => __( 'Samenvatting gemaakt. Lees hem na en pas hem zo nodig aan.', 'online-basketball-coach' ) ];
	}

	/** 150 => "2:30", 3725 => "1:02:05". */
	public static function clock( int $s ): string {
		$h = intdiv( $s, 3600 );
		$m = intdiv( $s % 3600, 60 );
		return ( $h ? $h . ':' . str_pad( (string) $m, 2, '0', STR_PAD_LEFT ) : (string) $m ) . ':' . str_pad( (string) ( $s % 60 ), 2, '0', STR_PAD_LEFT );
	}

	/** The link that starts the video at $s seconds (YouTube: t=…, Vimeo: #t=…s). */
	public static function at( string $url, int $s ): string {
		$p = self::provider( $url );
		if ( ! $p || $s <= 0 ) {
			return $url;
		}
		return 'youtube' === $p[0] ? 'https://youtu.be/' . $p[1] . '?t=' . $s : 'https://vimeo.com/' . $p[1] . '#t=' . $s . 's';
	}

	/** "2:32", "1:02:05" or a number of seconds; null when it is none of these. */
	public static function seconds( $v ): ?int {
		if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) {
			return max( 0, min( 86400, (int) $v ) );
		}
		if ( is_string( $v ) && preg_match( '/^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\s*$/', $v, $m ) ) {
			return min( 86400, (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3] );
		}
		return null;
	}

	/** youtube, vimeo or null, with the video's id: [provider, id]. */
	public static function provider( string $url ): ?array {
		if ( preg_match( '#^https://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m ) ) {
			return [ 'youtube', $m[1] ];
		}
		if ( preg_match( '#^https://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d+)#', $url, $m ) ) {
			return [ 'vimeo', $m[1] ];
		}
		return null;
	}

	private ?array $mycats = null;
	private ?array $myskills = null;

	/** The video's ages as this coach's categories (by code); its skill as one in this coach's library (by id or title). */
	private function present( array $r, int $comments, bool $full = false ): array {
		if ( null === $this->mycats ) {
			$this->mycats = [];
			foreach ( $this->ctx->repo( 'categories' )->all() as $c ) {
				$this->mycats[ strtoupper( (string) $c['code'] ) ] = [ 'id' => (int) $c['id'], 'name' => (string) $c['name'] ];
			}
			$this->myskills = [];
			foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
				$this->myskills[ (int) $s['id'] ] = mb_strtolower( trim( (string) $s['title'] ) );
			}
		}
		$cats = [];
		foreach ( array_filter( explode( ',', (string) $r['category_codes'] ) ) as $code ) {
			$cats[] = $this->mycats[ strtoupper( $code ) ] ?? [ 'id' => 0, 'name' => $code ];
		}
		$skills = [];
		foreach ( self::skill_pairs( $r ) as [ $sid, $title ] ) {
			$low      = mb_strtolower( trim( $title ) );
			$mine     = isset( $this->myskills[ $sid ] ) && $this->myskills[ $sid ] === $low ? $sid : (int) ( array_search( $low, $this->myskills, true ) ?: 0 );
			$skills[] = [ 'id' => $mine ?: null, 'title' => $title ];
		}
		[ $prov ] = self::provider( (string) $r['url'] ) ?? [ null ];
		$out      = [
			'id'            => (int) $r['id'],
			'title'         => (string) $r['title'],
			'topic'         => (string) $r['topic'],
			'topic_name'    => self::topics()[ $r['topic'] ] ?? '',
			'url'           => (string) $r['url'],
			'provider'      => $prov,
			'skill'         => $skills[0] ?? null,
			'skills'        => $skills,
			'categories'    => $cats,
			'visibility'    => (string) $r['visibility'],
			'pinned'        => (bool) (int) $r['pinned'],
			'author'        => $this->name( (int) $r['created_by'] ),
			'by_tc'         => (int) $r['club_id'] === $this->central() || $this->is_admin_user( (int) $r['created_by'] ),
			'mine'          => $this->mine( $r ),
			'comment_count' => $comments,
			'created_at'    => (string) $r['created_at'],
			'can_edit'      => $this->may_edit( $r ),
		];
		if ( $full ) {
			$out['notes']    = (string) $r['notes'];
			$out['chapters']   = json_decode( (string) $r['chapters'], true ) ?: [];
			$out['transcript'] = (string) $r['transcript'];
		}
		$out['summary']        = self::summary_out( (string) $r['summary'] );
		$out['has_transcript'] = '' !== trim( (string) $r['transcript'] );
		return $out;
	}

	private function is_admin_user( int $uid ): bool {
		return $uid && \OBC\Infrastructure\Authorization\Policy::is_platform_admin( $uid );
	}

	private array $names = [];

	private function name( int $uid ): string {
		if ( ! isset( $this->names[ $uid ] ) ) {
			$u                   = $uid ? get_userdata( $uid ) : null;
			$this->names[ $uid ] = $u ? (string) $u->display_name : __( 'Onbekend', 'online-basketball-coach' );
		}
		return $this->names[ $uid ];
	}
}
