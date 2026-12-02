<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Server-side PDF via mPDF. The release build (bin/build.sh) ships mPDF prefixed as OBC\Vendor\Mpdf in lib/; during
 * development `composer install` puts it unprefixed in vendor/. Without either, available() is false and callers fall
 * back (the app hides the PDF button, the final export skips the PDFs).
 *
 * Font: DejaVu Sans (ships with mPDF). Own TTF files in uploads/obc-pdf-fonts/ (regular.ttf, bold.ttf, optional
 * italic.ttf and bolditalic.ttf) are used instead. Temp files: uploads/obc-private/mpdf-tmp.
 */
final class Pdf {

	private static ?string $cls = null;
	private static ?string $why = null;

	/** Fully qualified mPDF class, or null when unavailable. */
	public static function cls(): ?string {
		if ( null !== self::$cls || null !== self::$why ) {
			return self::$cls;
		}
		foreach ( [ 'mbstring' => 'mb_strlen', 'gd' => 'imagecreate' ] as $ext => $fn ) {
			if ( ! function_exists( $fn ) ) {
				self::$why = sprintf( 'PHP-extensie %s ontbreekt', $ext );
				return null;
			}
		}
		// Outside the plugin folder survives plugin updates (WordPress replaces the whole folder): wp-content/obc-vendor/.
		$paths = [
			OBC_DIR . 'lib/autoload.php'                       => 'OBC\\Vendor\\Mpdf\\Mpdf',
			OBC_DIR . 'vendor/autoload.php'                    => 'Mpdf\\Mpdf',
			WP_CONTENT_DIR . '/obc-vendor/vendor/autoload.php' => 'Mpdf\\Mpdf',
		];
		foreach ( $paths as $file => $cls ) {
			if ( ! class_exists( $cls ) && is_readable( $file ) ) {
				require_once $file;
			}
			if ( class_exists( $cls ) ) {
				return self::$cls = $cls;
			}
		}
		self::$why = 'mPDF niet gevonden in ' . WP_CONTENT_DIR . '/obc-vendor/ of in de pluginmap';
		return null;
	}

	public static function available(): bool {
		return null !== self::cls();
	}

	/** User-facing error; site admins also see why mPDF is unavailable. */
	public static function unavailable_message( string $base ): string {
		self::cls();
		if ( self::$why && current_user_can( 'manage_options' ) ) {
			$base .= ' (' . self::$why . ')';
		}
		return $base;
	}

	/** One line for WP-CLI and the platform admin. */
	public static function status(): string {
		$cls = self::cls();
		if ( ! $cls ) {
			return 'niet beschikbaar: ' . self::$why;
		}
		$ver = defined( $cls . '::VERSION' ) ? constant( $cls . '::VERSION' ) : '?';
		return sprintf( 'mPDF %s (%s), lettertype %s', $ver, str_starts_with( $cls, 'OBC\\' ) ? 'lib' : 'vendor', self::custom_font() ? 'eigen (obc-pdf-fonts)' : 'DejaVu Sans' );
	}

	/**
	 * Renders HTML to a PDF string.
	 *
	 * With club, the club logo (organisation page) is printed at the top right of every page, next to the header.
	 *
	 * @param array{title?:string, header?:string, footer?:string, watermark?:string, landscape?:bool, club?:int} $o
	 */
	public static function render( string $css, string $body, array $o = [] ): string {
		$cls = self::cls();
		if ( ! $cls ) {
			throw new \RuntimeException( 'PDF niet beschikbaar: ' . self::$why );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		$ns     = substr( $cls, 0, -strlen( 'Mpdf' ) ); // "OBC\Vendor\Mpdf\" or "Mpdf\"
		$config = [
			'mode'             => 'utf-8',
			'format'           => ! empty( $o['landscape'] ) ? 'A4-L' : 'A4',
			'margin_left'      => 18,
			'margin_right'     => 18,
			'margin_top'       => 24,
			'margin_bottom'    => 20,
			'margin_header'    => 10,
			'margin_footer'    => 10,
			'tempDir'          => self::temp_dir(),
			'default_font'     => 'dejavusans',
			'autoScriptToLang' => false,
			'autoLangToFont'   => false,
			'useSubstitutions' => false,
		];
		$font = self::custom_font();
		if ( $font ) {
			$defaults             = ( new ( $ns . 'Config\\ConfigVariables' )() )->getDefaults();
			$fonts                = ( new ( $ns . 'Config\\FontVariables' )() )->getDefaults();
			$config['fontDir']    = array_merge( $defaults['fontDir'], [ $font['dir'] ] );
			$config['fontdata']   = $fonts['fontdata'] + [ 'huisstijl' => $font['files'] ];
			$config['default_font'] = 'huisstijl';
		}
		$config = apply_filters( 'obc_pdf_config', $config );
		try {
			$pdf = new $cls( $config );
			$pdf->SetCreator( obc_brand() );
			$pdf->SetTitle( (string) ( $o['title'] ?? '' ) );
			$logo = ! empty( $o['club'] ) ? \OBC\Domain\Core\ClubService::logo_path( (int) $o['club'] ) : null;
			if ( $logo ) {
				$o['header'] = '<table width="100%" style="border-collapse:collapse"><tr><td style="vertical-align:bottom">' . ( $o['header'] ?? '' ) . '</td><td style="width:45mm;text-align:right;vertical-align:bottom"><img src="' . esc_attr( $logo ) . '" style="height:11mm;width:auto" /></td></tr></table>';
			}
			if ( ! empty( $o['header'] ) ) {
				$pdf->SetHTMLHeader( $o['header'] );
			}
			$pdf->SetHTMLFooter( $o['footer'] ?? '<div class="pdf-foot"><span>{PAGENO} / {nbpg}</span></div>' );
			if ( ! empty( $o['watermark'] ) ) {
				$pdf->SetWatermarkText( $o['watermark'], 0.07 );
				$pdf->showWatermarkText = true;
			}
			$pdf->WriteHTML( $css, 1 );  // HTMLParserMode::HEADER_CSS
			$pdf->WriteHTML( $body, 2 ); // HTMLParserMode::HTML_BODY
			return $pdf->Output( '', 'S' );
		} catch ( \Throwable $e ) {
			throw new \RuntimeException( 'PDF maken mislukt: ' . $e->getMessage(), 0, $e );
		}
	}

	/** Sends a PDF to the browser and stops. */
	public static function stream( string $bin, string $filename, bool $inline = true ): void {
		$filename = sanitize_file_name( $filename ) ?: 'document.pdf';
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $bin ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bin; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/** Brand colours: the TC Portaal theme settings when active, otherwise the defaults. */
	public static function colors(): array {
		$get = static fn( string $k, string $d ) => function_exists( 'obc_theme_opt' ) ? ( sanitize_hex_color( (string) obc_theme_opt( $k ) ) ?: $d ) : $d;
		return [ 'accent' => $get( 'color_primary', '#fc6719' ), 'ink' => $get( 'color_ink', '#12293b' ) ];
	}

	/** Shared base styles for every TC Portaal PDF (mPDF supports a CSS 2.1 subset: no flex, grid or variables). */
	public static function base_css(): string {
		$c = self::colors();
		return "
body { font-size: 10pt; line-height: 1.45; color: {$c['ink']}; }
h1 { font-size: 19pt; line-height: 1.15; margin: 0 0 4pt; }
h2 { font-size: 12.5pt; margin: 16pt 0 5pt; padding-bottom: 3pt; border-bottom: 0.6pt solid #d3d7de; }
h3 { font-size: 10.5pt; margin: 10pt 0 3pt; }
p { margin: 0 0 6pt; }
.kicker { font-size: 8pt; font-weight: bold; letter-spacing: 0.6pt; text-transform: uppercase; color: {$c['accent']}; margin-bottom: 4pt; }
.muted { color: #5b6673; }
.small { font-size: 8.5pt; }
table { border-collapse: collapse; width: 100%; }
table.facts td { padding: 2pt 0; vertical-align: top; }
table.facts td.k { width: 30mm; color: #5b6673; }
table.list { page-break-inside: avoid; }
table.list.long { page-break-inside: auto; }
table.list thead { display: table-header-group; }
table.list tr { page-break-inside: avoid; }
table.list th { text-align: left; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.4pt; color: #5b6673; border-bottom: 0.6pt solid #d3d7de; padding: 3pt 4pt 3pt 0; }
table.list td { padding: 4pt 4pt 4pt 0; border-bottom: 0.4pt solid #e7e9ed; vertical-align: top; }
.box { border: 0.6pt solid #d3d7de; padding: 6pt 8pt; margin: 6pt 0; page-break-inside: avoid; }
.box-adopted { border-left: 2.4pt solid {$c['ink']}; }
.tag { font-size: 7.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; color: #5b6673; }
.pdf-head { font-size: 8pt; color: #5b6673; border-bottom: 0.6pt solid #d3d7de; padding-bottom: 3pt; }
.pdf-foot { font-size: 7.5pt; color: #5b6673; }
";
	}

	private static function temp_dir(): string {
		$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'obc-private/mpdf-tmp';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
		}
		return $dir;
	}

	/** @return array{dir:string, files:array<string,string>}|null */
	private static function custom_font(): ?array {
		$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'obc-pdf-fonts';
		if ( ! is_readable( $dir . '/regular.ttf' ) ) {
			return null;
		}
		$files = [ 'R' => 'regular.ttf' ];
		foreach ( [ 'B' => 'bold.ttf', 'I' => 'italic.ttf', 'BI' => 'bolditalic.ttf' ] as $k => $f ) {
			if ( is_readable( $dir . '/' . $f ) ) {
				$files[ $k ] = $f;
			}
		}
		return [ 'dir' => $dir, 'files' => $files ];
	}
}
