<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Rich text from the editor (plan chapters, skill and exercise texts), cleaned with an allowlist of tags.
 * Overgenomen uit TC Manager (WikiService::clean).
 */
final class Html {

	public static function clean( string $html ): string {
		$html = preg_replace( [ '#<div[^>]*>#i', '#</div>#i' ], [ '<p>', '</p>' ], $html );
		$cell = [ 'colspan' => true, 'rowspan' => true ];
		$tags = [
			'h2' => [], 'h3' => [], 'h4' => [], 'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
			'ul' => [], 'ol' => [], 'li' => [], 'blockquote' => [], 'hr' => [], 'code' => [], 'pre' => [],
			'a' => [ 'href' => true, 'title' => true ], 'img' => [ 'src' => true, 'alt' => true ],
			'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => $cell, 'td' => $cell,
		];
		$html = wp_kses( (string) $html, $tags, wp_allowed_protocols() );
		$html = preg_replace( '#<p>\s*(?:&nbsp;|\s)*</p>#i', '', $html );
		return mb_substr( trim( $html ), 0, 500000 );
	}
}
