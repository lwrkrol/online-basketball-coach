<?php
namespace OBC\Infrastructure;


defined( 'ABSPATH' ) || exit;

/**
 * Private storage for uploaded files (skill and exercise images, imported plans): wp-content/uploads/obc-private/{club}/, blocked from direct web access
 * (.htaccess for Apache, index.php everywhere; on nginx add a "deny all" for /obc-private/). Files are served only
 * through the REST download route after a permission check. Max 10 MB, office/pdf/text/image types.
 */
final class AttachmentStore {

	public const MAX_BYTES = 10485760;
	private const MIMES    = [
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'xls'  => 'application/vnd.ms-excel',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'ppt'  => 'application/vnd.ms-powerpoint',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
		'txt'  => 'text/plain',
		'csv'  => 'text/csv',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
	];

	public static function base(): string {
		$base = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'obc-private';
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
			@file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			@file_put_contents( $base . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
		}
		return $base;
	}

	private static function dir( int $club ): string {
		$base = self::base();
		$dir = $base . '/' . $club;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
		}
		return $dir;
	}

	/** Validates and moves an uploaded file ($_FILES entry). Returns the attachment columns. */
	public static function store( int $club, array $file ): array {
		if ( in_array( (int) ( $file['error'] ?? 0 ), [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) ) {
			/* translators: %s: maximum size, e.g. 8 MB */
			throw ApiException::invalid( 'file_too_large', sprintf( __( 'Het bestand is te groot voor deze server (maximaal %s).', 'online-basketball-coach' ), size_format( min( wp_max_upload_size(), self::MAX_BYTES ) ) ) );
		}
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw ApiException::invalid( 'upload_failed', __( 'Het uploaden is mislukt. Probeer het opnieuw.', 'online-basketball-coach' ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			throw ApiException::invalid( 'file_too_large', __( 'Een bestand mag maximaal 10 MB zijn.', 'online-basketball-coach' ) );
		}
		$name  = sanitize_file_name( (string) $file['name'] );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name, self::MIMES );
		if ( ! $check['ext'] || ! $check['type'] ) {
			throw ApiException::invalid( 'file_type', __( 'Dit bestandstype is niet toegestaan. Gebruik pdf, Office, OpenDocument, txt, csv of een afbeelding.', 'online-basketball-coach' ) );
		}
		$stored = wp_generate_password( 24, false, false ) . '.' . $check['ext'];
		if ( ! @move_uploaded_file( $file['tmp_name'], self::dir( $club ) . '/' . $stored ) ) { // phpcs:ignore
			throw ApiException::invalid( 'upload_failed', __( 'Het bestand kon niet worden opgeslagen.', 'online-basketball-coach' ) );
		}
		return [ 'filename' => mb_substr( $name, 0, 190 ), 'path' => $stored, 'mime' => $check['type'], 'size' => (int) $file['size'] ];
	}

	/** Stores a file already on disk (a download); $ext from a checked mime. Returns the stored name. */
	public static function store_local( int $club, string $tmp, string $ext ): string {
		$stored = wp_generate_password( 24, false, false ) . '.' . preg_replace( '/[^a-z0-9]/', '', strtolower( $ext ) );
		if ( ! @rename( $tmp, self::dir( $club ) . '/' . $stored ) && ! ( @copy( $tmp, self::dir( $club ) . '/' . $stored ) && @unlink( $tmp ) ) ) { // phpcs:ignore
			throw ApiException::invalid( 'upload_failed', __( 'Het bestand kon niet worden opgeslagen.', 'online-basketball-coach' ) );
		}
		return $stored;
	}

	public static function remove( int $club, array $row ): void {
		if ( 'file' === $row['kind'] && $row['path'] && preg_match( '/^[A-Za-z0-9]+\.[a-z0-9]+$/', $row['path'] ) ) {
			@unlink( self::dir( $club ) . '/' . $row['path'] ); // phpcs:ignore
		}
	}

	/** Absolute path of a stored file (null for links or an invalid name). Also creates the private folder. */
	public static function path( int $club, array $row ): ?string {
		$dir = self::dir( $club );
		$p   = (string) ( $row['path'] ?? '' );
		return preg_match( '/^[A-Za-z0-9]+\.[a-z0-9]+$/', $p ) ? $dir . '/' . $p : null;
	}

	/** Types that can be shown in the browser: kind for the viewer => content type sent inline. */
	public const VIEWABLE = [
		'pdf'  => [ 'pdf', 'application/pdf' ],
		'png'  => [ 'image', 'image/png' ],
		'jpg'  => [ 'image', 'image/jpeg' ],
		'jpeg' => [ 'image', 'image/jpeg' ],
		'txt'  => [ 'text', 'text/plain; charset=utf-8' ],
		'csv'  => [ 'text', 'text/plain; charset=utf-8' ],
	];

	public static function ext( array $row ): string {
		return strtolower( pathinfo( (string) ( $row['path'] ?? '' ), PATHINFO_EXTENSION ) );
	}

	public static function file( int $club, array $row ): string {
		$path = preg_match( '/^[A-Za-z0-9]+\.[a-z0-9]+$/', (string) $row['path'] ) ? self::dir( $club ) . '/' . $row['path'] : '';
		if ( ! $path || ! is_readable( $path ) ) {
			throw ApiException::not_found();
		}
		return $path;
	}

	/** $inline: show in the browser (pdf, image, text) instead of downloading.  */
	public static function stream( int $club, array $row, bool $inline = false ): void {
		$path = self::file( $club, $row );
		$view = $inline ? ( self::VIEWABLE[ self::ext( $row ) ] ?? null ) : null;
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		if ( $view ) {
			header( 'Content-Type: ' . $view[1] );
			header( 'Content-Length: ' . filesize( $path ) );
			header( 'Content-Disposition: inline; filename="' . str_replace( '"', '', $row['filename'] ?: 'bestand' ) . '"' );
			header( 'X-Frame-Options: SAMEORIGIN' );
			if ( 'pdf' !== $view[0] ) {
				header( "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox" );
			}
			readfile( $path ); // phpcs:ignore
			exit;
		}
		header( 'Content-Type: ' . ( $row['mime'] ?: 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $row['filename'] ?: 'bestand' ) . '"' );
		readfile( $path ); // phpcs:ignore
		exit;
	}
}
