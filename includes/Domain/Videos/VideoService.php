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
		$skills = [];
		foreach ( SkillLibrary::visible_rows( $this->ctx ) as $s ) {
			$skills[] = [ 'id' => (int) $s['id'], 'title' => (string) $s['title'] ];
		}
		usort( $skills, static fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
		return [
			'items'      => array_map( fn( $r ) => $this->present( $r, (int) ( $counts[ (int) $r['id'] ] ?? 0 ) ), $rows ),
			'topics'     => array_map( static fn( $k, $v ) => [ 'key' => $k, 'label' => $v ], array_keys( self::topics() ), self::topics() ),
			'categories' => $cats,
			'skills'     => $skills,
			'can_post'   => true,
			'can_pin'    => $this->admin(),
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
	 * POST videos/{id}/training {training_id, block, minutes?}: the video as a part of one of the coach's trainings
	 * (title, link and what to look for).
	 */
	public function to_training( int $id, array $in ): array {
		$r    = $this->row( $id );
		$text = trim( __( 'Video:', 'online-basketball-coach' ) . ' ' . $r['url'] . "\n\n" . wp_strip_all_tags( (string) $r['notes'] ) );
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
			$out['notes'] = Input::text( $in, 'notes', 4000 ) ?: null;
		}
		if ( $all || array_key_exists( 'visibility', $in ) ) {
			$out['visibility'] = Input::enum( $in, 'visibility', self::VISIBILITY, 'all' );
		}
		if ( $all || array_key_exists( 'skill_id', $in ) ) {
			$sid  = Input::int( $in, 'skill_id' );
			$rows = array_column( SkillLibrary::visible_rows( $this->ctx ), null, 'id' );
			if ( $sid && ! isset( $rows[ $sid ] ) ) {
				throw ApiException::invalid( 'invalid_skill', __( 'Kies een vaardigheid uit de bibliotheek.', 'online-basketball-coach' ), [ 'field' => 'skill_id' ] );
			}
			$out['skill_id']    = $sid ?: null;
			$out['skill_title'] = $sid ? mb_substr( (string) $rows[ $sid ]['title'], 0, 160 ) : null;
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
		if ( array_key_exists( 'pinned', $in ) ) {
			if ( ! $this->admin() ) {
				throw ApiException::forbidden();
			}
			$out['pinned'] = empty( $in['pinned'] ) ? 0 : 1;
		}
		return $out;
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
		$skill = null;
		if ( ! empty( $r['skill_title'] ) ) {
			$sid   = (int) $r['skill_id'];
			$mine  = isset( $this->myskills[ $sid ] ) && $this->myskills[ $sid ] === mb_strtolower( trim( (string) $r['skill_title'] ) ) ? $sid : (int) ( array_search( mb_strtolower( trim( (string) $r['skill_title'] ) ), $this->myskills, true ) ?: 0 );
			$skill = [ 'id' => $mine ?: null, 'title' => (string) $r['skill_title'] ];
		}
		[ $prov ] = self::provider( (string) $r['url'] ) ?? [ null ];
		$out      = [
			'id'            => (int) $r['id'],
			'title'         => (string) $r['title'],
			'topic'         => (string) $r['topic'],
			'topic_name'    => self::topics()[ $r['topic'] ] ?? '',
			'url'           => (string) $r['url'],
			'provider'      => $prov,
			'skill'         => $skill,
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
			$out['chapters'] = json_decode( (string) $r['chapters'], true ) ?: [];
		}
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
