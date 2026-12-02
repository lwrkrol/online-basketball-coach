<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\AttachmentStore;
use OBC\Infrastructure\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Images and videos of a skill, kept as a json list in the `media` column of skill_library and plan_skills:
 * [{k: image, path, mime} | {k: video, url}]. Images are uploaded into the private store and served through the REST
 * routes; videos are https links (YouTube and Vimeo play inline). An image drawn in the diagram tool keeps its drawing
 * (d) so it can be edited again. A plan copies the list with the rest of the content,
 * so a file is never removed while an adopted version may still show it. Also handles the learning points (one per line).
 */
final class SkillMedia {

	public const MAX = 12;

	public static function decode( $json ): array {
		$list = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : [];
		return array_values( array_filter( is_array( $list ) ? $list : [], static fn( $m ) => is_array( $m ) && ( ( 'image' === ( $m['k'] ?? '' ) && ! empty( $m['path'] ) ) || ( 'video' === ( $m['k'] ?? '' ) && ! empty( $m['url'] ) ) ) ) );
	}

	public static function encode( array $list ): ?string {
		return $list ? wp_json_encode( array_values( $list ) ) : null;
	}

	/** A validated https video link. */
	public static function video( string $url, string $field = 'url' ): array {
		$url   = trim( $url );
		$clean = esc_url_raw( $url, [ 'https' ] );
		if ( '' === $url || ! preg_match( '#^https://[^\s/]+\.[^\s/]+\S*$#i', $clean ) ) {
			throw ApiException::invalid( 'invalid_url', __( 'Vul een volledige link in, beginnend met https://.', 'online-basketball-coach' ), [ 'field' => $field ] );
		}
		return [ 'k' => 'video', 'url' => mb_substr( $clean, 0, 500 ) ];
	}

	/** An uploaded image (png or jpg). */
	public static function image( int $club, array $file ): array {
		$row = AttachmentStore::store( $club, $file );
		if ( ! str_starts_with( (string) $row['mime'], 'image/' ) ) {
			AttachmentStore::remove( $club, [ 'kind' => 'file', 'path' => $row['path'] ] );
			throw ApiException::invalid( 'file_type', __( 'Kies een afbeelding (png of jpg) of plak een videolink.', 'online-basketball-coach' ) );
		}
		return [ 'k' => 'image', 'path' => $row['path'], 'mime' => $row['mime'] ];
	}

	/**
	 * An image downloaded from another site (WordPress import). wp_safe_remote_get refuses local and private addresses;
	 * the result must be a png, jpg, gif or webp of at most 10 MB.
	 */
	public static function remote( int $club, string $url ): array {
		$clean = esc_url_raw( trim( $url ), [ 'http', 'https' ] );
		if ( ! $clean || ! preg_match( '#^https?://[^\s/]+\.[^\s/]+/#i', $clean ) ) {
			throw ApiException::invalid( 'invalid_url', __( 'Ongeldig adres van de afbeelding.', 'online-basketball-coach' ), [ 'field' => 'remote_url' ] );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'obc-img' );
		$res = wp_safe_remote_get( $clean, [ 'timeout' => 20, 'redirection' => 3, 'stream' => true, 'filename' => $tmp, 'limit_response_size' => AttachmentStore::MAX_BYTES ] );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			@unlink( $tmp ); // phpcs:ignore
			/* translators: %s: reason */
			throw ApiException::invalid( 'download_failed', sprintf( __( 'De afbeelding kon niet worden opgehaald (%s).', 'online-basketball-coach' ), is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res ) ) );
		}
		$exts = [ 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp' ];
		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : null;
		if ( ! isset( $exts[ $mime ] ) || filesize( $tmp ) > AttachmentStore::MAX_BYTES ) {
			@unlink( $tmp ); // phpcs:ignore
			throw ApiException::invalid( 'file_type', __( 'Het bestand is geen afbeelding (png, jpg, gif of webp) of groter dan 10 MB.', 'online-basketball-coach' ) );
		}
		return [ 'k' => 'image', 'path' => AttachmentStore::store_local( $club, $tmp, $exts[ $mime ] ), 'mime' => $mime, 'src' => mb_substr( $clean, 0, 500 ) ];
	}

	/**
	 * A picture that ships with the plugin (data/skill-images/*.jpg, used by the plan templates): copied into the
	 * workspace's private folder. Null when the name is not a bundled picture.
	 */
	public static function bundled( int $club, string $rel ): ?array {
		if ( ! preg_match( '#^skill-images/[a-z0-9-]+\.jpg$#', $rel ) || ! is_readable( OBC_DIR . 'data/' . $rel ) ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'obc-img' );
		if ( ! @copy( OBC_DIR . 'data/' . $rel, $tmp ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return null;
		}
		return [ 'k' => 'image', 'path' => AttachmentStore::store_local( $club, $tmp, 'jpg' ), 'mime' => 'image/jpeg', 'src' => 'plugin:' . $rel ];
	}

	/** Item from a request: a file upload, {url} (video) or {remote_url} (image elsewhere). A request without any is an upload PHP dropped (too large). */
	public static function from_request( int $club, ?array $file, array $in ): array {
		if ( $file ) {
			$item = self::image( $club, $file );
			if ( ! empty( $in['diagram'] ) ) {
				$d = is_array( $in['diagram'] ) ? $in['diagram'] : json_decode( (string) $in['diagram'], true );
				if ( is_array( $d ) && strlen( (string) wp_json_encode( $d ) ) <= 65536 ) {
					$item['d'] = ExerciseService::diagram( $d );
				}
			}
			return $item;
		}
		if ( ! empty( $in['remote_url'] ) ) {
			return self::remote( $club, (string) $in['remote_url'] );
		}
		if ( ! isset( $in['url'] ) || '' === trim( (string) $in['url'] ) ) {
			$sent = (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ); // phpcs:ignore
			if ( $sent > 0 ) {
				/* translators: %s: maximum size, e.g. 8 MB */
				throw ApiException::invalid( 'file_too_large', sprintf( __( 'De afbeelding is te groot voor deze server (maximaal %s). Kies een kleinere afbeelding.', 'online-basketball-coach' ), size_format( wp_max_upload_size() ) ) );
			}
			throw ApiException::invalid( 'required', __( 'Kies een afbeelding of vul een videolink in.', 'online-basketball-coach' ) );
		}
		return self::video( (string) $in['url'] );
	}

	public static function add( array $list, array $item ): array {
		if ( count( $list ) >= self::MAX ) {
			/* translators: %d: maximum */
			throw ApiException::invalid( 'too_many_media', sprintf( __( 'Maximaal %d afbeeldingen en video’s per vaardigheid.', 'online-basketball-coach' ), self::MAX ) );
		}
		if ( 'video' === $item['k'] && in_array( $item['url'], array_column( $list, 'url' ), true ) ) {
			throw ApiException::conflict( 'media_exists', __( 'Deze video staat er al bij.', 'online-basketball-coach' ) );
		}
		if ( ! empty( $item['src'] ) && in_array( $item['src'], array_column( $list, 'src' ), true ) ) {
			throw ApiException::conflict( 'media_exists', __( 'Deze afbeelding staat er al bij.', 'online-basketball-coach' ) );
		}
		$list[] = $item;
		return $list;
	}

	private static function at( array $list, int $n ): array {
		if ( ! isset( $list[ $n ] ) ) {
			throw ApiException::not_found();
		}
		return $list[ $n ];
	}

	public static function remove( array $list, int $n ): array {
		self::at( $list, $n );
		array_splice( $list, $n, 1 );
		return $list;
	}

	public static function move( array $list, int $n, int $pos ): array {
		$item = self::at( $list, $n );
		array_splice( $list, $n, 1 );
		array_splice( $list, max( 0, min( count( $list ), $pos ) ), 0, [ $item ] );
		return $list;
	}

	/** Player url for YouTube and Vimeo links, null for other sites. */
	public static function embed( string $url ): ?string {
		if ( preg_match( '#^https://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m ) ) {
			return 'https://www.youtube-nocookie.com/embed/' . $m[1];
		}
		if ( preg_match( '#^https://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d+)#', $url, $m ) ) {
			return 'https://player.vimeo.com/video/' . $m[1];
		}
		return null;
	}

	/** For the app: [{kind, url, embed?, host?}]; $route is the image route up to /media. */
	public static function present( array $list, string $route ): array {
		$nonce = wp_create_nonce( 'wp_rest' );
		$out   = [];
		foreach ( $list as $n => $m ) {
			$out[] = 'image' === $m['k']
				? [ 'kind' => 'image', 'url' => add_query_arg( '_wpnonce', $nonce, rest_url( $route . '/media/' . $n ) ) ] + ( isset( $m['d'] ) && is_array( $m['d'] ) ? [ 'diagram' => $m['d'] ] : [] )
				: [ 'kind' => 'video', 'url' => $m['url'], 'embed' => self::embed( $m['url'] ), 'host' => preg_replace( '/^www\./', '', (string) wp_parse_url( $m['url'], PHP_URL_HOST ) ) ];
		}
		return $out;
	}

	public static function stream( int $club, array $list, int $n, string $title ): void {
		$m = self::at( $list, $n );
		if ( 'image' !== $m['k'] ) {
			throw ApiException::not_found();
		}
		$ext = [ 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' ][ $m['mime'] ] ?? 'jpg';
		AttachmentStore::stream( $club, [ 'kind' => 'file', 'path' => $m['path'], 'mime' => $m['mime'], 'filename' => sanitize_file_name( $title ) . '-' . ( $n + 1 ) . '.' . $ext ], true );
	}

	/** Learning points: one per line, bullets and empty lines dropped. Null when there are none. */
	public static function points_in( $raw ): ?string {
		$lines = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n/', (string) $raw );
		$lines = array_values( array_filter( array_map( static fn( $l ) => mb_substr( trim( preg_replace( '/^\s*(?:[-*•–·]|\d+[.)])\s*/u', '', sanitize_text_field( (string) $l ) ) ), 0, 300 ), $lines ), 'strlen' ) );
		return $lines ? implode( "\n", array_slice( $lines, 0, 60 ) ) : null;
	}

	public static function points_out( $stored ): array {
		return array_values( array_filter( array_map( 'trim', explode( "\n", (string) $stored ) ), 'strlen' ) );
	}
}
