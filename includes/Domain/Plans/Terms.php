<?php
namespace OBC\Domain\Plans;

defined( 'ABSPATH' ) || exit;

/**
 * The preferred basketball terms of the woordenboek (as in TC Portaal): "Dish-pass" instead of "dump-off pass" and
 * "finishen" instead of "afwerken" (with "finish" for "afwerking"), "maakt een drive" instead of "drijft", "transitie"
 * instead of "omschakeling", "fast break" instead of "snelle aanval", "pivotvoet" instead of "draaivoet", and (woordenboek 1.3) "ballhandler", "boxed uit", "half veld" and "gap". Used for the bundled libraries, for the update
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
		// Drive: "drijft naar de basket" becomes "maakt een drive naar de basket". Not "drijft de balbezitter
		// naar …" (steering in defence): a verb with an object after it stays.
		[ '/\bdrijf verder\b/i', 'ga door met je drive' ],
		[ '/\bdrijft (hij|zij|ze|direct|meteen|daarna|zelf|opnieuw)\b/i', 'maakt $1 een drive' ],
		[ '/\bdrijf (direct|meteen|daarna|zelf|opnieuw)\b/i', 'maak $1 een drive' ],
		[ '/\bte drijven\b/i', 'een drive te maken' ],
		[ '/\bdrijven\b(?! (?:de|het|hem|haar|zijn|hun|je) )/i', 'een drive maken' ],
		[ '/\bdrijft\b(?! (?:de|het|hem|haar|zijn|hun|je) )(?: in(?= en\b|[,.;:]|$))?/i', 'maakt een drive' ],
		[ '/\bdrijf\b(?! (?:de|het|hem|haar|zijn|hun|je) )(?: in(?= en\b|[,.;:]|$))?/i', 'maak een drive' ],
		// v62: transitie, fast break, pivotvoet, man-meer- en man-minder-situatie. Only nouns: the verbs
		// "omschakelen" and "doorbewegen" depend on the sentence and stay as they are.
		[ '/omschakelingen/i', 'transities' ],
		[ '/omschakeling/i', 'transitie' ],
		[ '/omschakelspel/i', 'transitiespel' ],
		[ '/\bsnelle aanvallen\b/i', 'fast breaks' ],
		[ '/\bsnelle aanval\b/i', 'fast break' ],
		[ '/draaivoet/i', 'pivotvoet' ],
		[ '/\bovertal-?situatie(s?)\b/i', 'man-meer-situatie$1' ],
		[ '/\bondertal-?situatie(s?)\b/i', 'man-minder-situatie$1' ],
		// Woordenboek 1.3: ballhandler, "boxed uit", half veld, gap. "In de gaten houden" stays, and so does "een gat"
		// that means a free man; "uitgooien" is not changed (a pass of the post outwards is no inbound).
		[ '/balbezitters/i', 'ballhandlers' ],
		[ '/balbezitter/i', 'ballhandler' ],
		[ '/\bbal ?houders\b/i', 'ballhandlers' ],
		[ '/\bbal ?houder\b/i', 'ballhandler' ],
		[ '/\bboxt uit\b/i', 'boxed uit' ],
		[ '/\bde halve baan\b/i', 'het halve veld' ],
		[ '/\bhalve banen\b/i', 'halve velden' ],
		[ '/\bhalve baan\b/i', 'half veld' ],
		[ '/\bhet gat\b/i', 'de gap' ],
		[ '/\been gat\b(?! \(een vrije)/i', 'een gap' ],
		[ '/\bdubbele gaten\b/i', 'double gaps' ],
		[ '/(?<!in de )(?<!witte )\bgaten\b/i', 'gaps' ],
	];

	public static function apply( string $text ): string {
		if ( '' === $text || ! preg_match( '/dump[- ]off|afwerk|af te werken|afgewerkt|werken af|werkt af|drij[fv]|omschakel|snelle aanval|draaivoet|overtal|ondertal|balbezit|bal ?houder|boxt uit|halve ba|\bgat(?:en)?\b/i', $text ) ) {
			return $text;
		}
		foreach ( self::MAP as [ $re, $to ] ) {
			$text = (string) preg_replace_callback(
				$re,
				static function ( array $m ) use ( $to ): string {
					$to    = str_replace( '$1', (string) ( $m[1] ?? '' ), $to );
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
