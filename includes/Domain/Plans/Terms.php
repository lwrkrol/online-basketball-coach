<?php
namespace OBC\Domain\Plans;

defined( 'ABSPATH' ) || exit;

/**
 * The preferred basketball terms of the woordenboek (as in TC Portaal): "Dish-pass" instead of "dump-off pass" and
 * "finishen" instead of "afwerken" (with "finish" for "afwerking"). Used for the bundled libraries, for the update
 * of existing texts (v59) and for exercises that come in through an import or a pdf.
 */
final class Terms {

	/** [ regex, replacement ] in this order; the case of the first letter is kept. */
	private const MAP = [
		[ '/dump[- ]off(?:[- ]pass)?/i', 'dish-pass' ],
		[ '/af te werken/i', 'te finishen' ],
		[ '/afgewerkt/i', 'gefinisht' ],
		[ '/afwerkingen/i', 'finishes' ],
		[ '/afwerkings/i', 'finish' ],
		[ '/afwerking/i', 'finish' ],
		[ '/afwerken/i', 'finishen' ],
		[ '/afwerkt/i', 'finisht' ],
		[ '/afwerk/i', 'finish' ],
		[ '/\bwerken af\b/i', 'finishen' ],
		[ '/\bwerkt af\b/i', 'finisht' ],
	];

	public static function apply( string $text ): string {
		if ( '' === $text || ! preg_match( '/dump[- ]off|afwerk|af te werken|afgewerkt|werken af|werkt af/i', $text ) ) {
			return $text;
		}
		foreach ( self::MAP as [ $re, $to ] ) {
			$text = (string) preg_replace_callback(
				$re,
				static function ( array $m ) use ( $to ): string {
					$first = mb_substr( $m[0], 0, 1 );
					return mb_strtoupper( $first ) === $first && mb_strtolower( $first ) !== $first ? mb_strtoupper( mb_substr( $to, 0, 1 ) ) . mb_substr( $to, 1 ) : $to;
				},
				$text
			);
		}
		return $text;
	}

	/** The same for every string in an array (recursively), for example an exercise or a list of diagrams. */
	public static function apply_all( $value ) {
		if ( is_string( $value ) ) {
			return self::apply( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::apply_all( $v );
			}
		}
		return $value;
	}
}
