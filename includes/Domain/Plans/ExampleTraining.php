<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Leerlijn\Classifier;
use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Example training of a block (fase 7): a training that fits the hall time, made from the goals of the block.
 * Opening with a game form, practising the main goal (two exercises, three from 80 minutes), a game form again and a
 * short look back with a coaching question. The minutes add up to the length of the training. The result has the
 * shape of the blocks of a training, so a trainer can take it over as their own training.
 */
final class ExampleTraining {

	public const LOOK_BACK = 5;
	private const RANK     = [ 'accent' => 0, 'herhaling' => 1, '' => 2, 'doorlopend' => 3 ];

	/** @var array<int, array> Visible exercises by id (shared or own), sorted by title. */
	private array $rows = [];

	public function __construct( private Context $ctx, ?array $rows = null ) {
		if ( null !== $rows ) {
			$this->rows = $rows;
			return;
		}
		// Own exercises, the central bank and those shared by coaches (the site admin: all), by title.
		foreach ( ExerciseService::rows_visible( $ctx ) as $r ) {
			$this->rows[ (int) $r['id'] ] = $r;
		}
	}

	/* ---------- ranking ---------- */

	public static function for_cat( array $r, int $cid ): int {
		$cats = SkillLibrary::ids( $r['category_ids'] );
		return in_array( $cid, $cats, true ) ? 2 : ( $cats ? 0 : 1 );
	}

	/**
	 * Exercises for a learning goal: per skill of the goal it covers, more when the exercise is in the same phase at
	 * this age (6) or at least for this age (3) than otherwise (1); an exercise for this category scores a bit more.
	 */
	public static function by_goal( array $rows, array $skills, string $age, int $cid ): array {
		$phase = array_column( $skills, 'phase', 'code' );
		$out   = [];
		foreach ( $rows as $id => $r ) {
			$codes = array_intersect( Classifier::skill_codes( $r['lrn_skills'] ?? '' ), array_keys( $phase ) );
			if ( ! $codes ) {
				continue;
			}
			$ages  = Classifier::ages_in( $r['lrn_ages'] ?? '' );
			$score = 0;
			foreach ( $codes as $c ) {
				$score += $age && ( $ages[ $age ] ?? '' ) === $phase[ $c ] ? 6 : ( $age && isset( $ages[ $age ] ) ? 3 : 1 );
			}
			$out[ $id ] = $score + self::for_cat( $r, $cid );
		}
		return self::ranked( $out );
	}

	/** Ids by score (high first), then by title (the rows are sorted by title). */
	public static function ranked( array $scores ): array {
		$ids = array_keys( $scores );
		$pos = array_flip( $ids );
		usort( $ids, static fn( $a, $b ) => [ -$scores[ $a ], $pos[ $a ] ] <=> [ -$scores[ $b ], $pos[ $b ] ] );
		return $ids;
	}

	/* ---------- the training ---------- */

	/** Goals of a block in the order of their role: accent, herhaling, plain, doorlopend (carried ones left out). */
	public static function main_goals( array $goals ): array {
		$goals = array_values( array_filter( $goals, static fn( $g ) => empty( $g['from'] ) ) );
		$order = array_flip( array_keys( $goals ) );
		uksort( $goals, static fn( $x, $y ) => [ self::RANK[ $goals[ $x ]['role'] ?? '' ] ?? 2, $order[ $x ] ] <=> [ self::RANK[ $goals[ $y ]['role'] ?? '' ] ?? 2, $order[ $y ] ] );
		return array_values( $goals );
	}

	/** Minutes of the parts: opening game form, practice (one per exercise), closing game form, look back. */
	public static function minutes( int $total, int $practice ): array {
		$total = max( 30, min( 180, $total ) );
		$open  = max( 5, (int) round( $total * 0.2 / 5 ) * 5 );
		$close = max( 5, (int) floor( $total * 0.25 / 5 ) * 5 );
		$left  = $total - self::LOOK_BACK - $open - $close;
		// Whole five minutes per exercise where possible; what is left over goes to the closing game form.
		$n     = max( 1, $practice );
		$base  = (int) floor( $left / $n / 5 ) * 5;
		$parts = $base >= 5 ? array_fill( 0, $n, $base ) : array_values( TrainingService::spread( array_fill( 0, $n, 1 ), $left ) );
		for ( $i = 0, $rest = $left - array_sum( $parts ); $base >= 5 && $rest >= 5 && $i < $n; $i++, $rest -= 5 ) {
			$parts[ $i ] += 5;
		}
		$close += $left - array_sum( $parts );
		return [ 'open' => $open, 'practice' => $parts, 'close' => $close, 'back' => self::LOOK_BACK ];
	}

	/**
	 * The example training for one day of a block. $goals: goal items of the block (with skills); $main: the code of
	 * the goal to practise (else the first by role, turning with $day); $moments: the game moments of the block
	 * (Moments::per_block), for the coaching question; $accent: goal code => phase the team puts the accent on; $turn:
	 * the how-manieth time this goal comes up (the week plan), so later weeks take other exercises and game forms.
	 * [title, minutes, goal => {goal, name, role}, blocks => training blocks (exercise items with their title)] or null.
	 */
	public function build( array $goals, ?string $age, int $cid, int $minutes, int $day = 0, ?string $main = null, ?array $moments = null, array $accent = [], int $turn = 0 ): ?array {
		$list = self::main_goals( $goals );
		if ( ! $list ) {
			return null;
		}
		$goal = null;
		foreach ( $list as $g ) {
			if ( null !== $main && $g['goal'] === $main ) {
				$goal = $g;
			}
		}
		$goal ??= $list[ $day % count( $list ) ];
		$age  = (string) $age;
		$rank = function ( array $g ) use ( $age, $cid, $accent ): array {
			$skills = $g['skills'] ?? [];
			if ( isset( $accent[ $g['goal'] ] ) ) { // the team's accent: exercises in that phase first
				$skills = array_map( static fn( $k ) => [ 'phase' => $accent[ $g['goal'] ] ] + $k, $skills );
			}
			return self::by_goal( $this->rows, $skills, $age, $cid );
		};
		$is_ssg = fn( int $id ): bool => ExerciseService::is_ssg( $this->rows[ $id ]['tags'] ?? null, (string) ( $this->rows[ $id ]['title'] ?? '' ) );

		$mine  = $rank( $goal );
		$count = $minutes >= 80 ? 3 : ( $minutes < 45 ? 1 : 2 );
		$drill = array_values( array_filter( $mine, static fn( $id ) => ! $is_ssg( $id ) ) );
		if ( $turn > 0 && count( $drill ) > $count ) { // another turn of this goal: the next exercises of it
			$k     = ( $turn * $count ) % count( $drill );
			$drill = array_merge( array_slice( $drill, $k ), array_slice( $drill, 0, $k ) );
		}
		foreach ( $list as $g ) { // too few: from the other goals of the block
			if ( count( $drill ) >= $count ) {
				break;
			}
			if ( $g['goal'] !== $goal['goal'] ) {
				$drill = array_values( array_unique( array_merge( $drill, array_filter( $rank( $g ), static fn( $id ) => ! $is_ssg( $id ) ) ) ) );
			}
		}
		$drill = array_slice( $drill, 0, $count );

		// Game forms: those with players against each other first ("3-tegen-2"), then other game forms; per
		// group those of the main goal, then of the other goals, then any for this age. Turning per day.
		[ $found, $ssg ] = $this->games( $list, $goal, $mine, $age, $rank, $is_ssg );
		$strict          = fn( int $id ): bool => null !== $this->size( $id );
		$ssg = array_values( array_diff( $ssg, $drill ) ); // an exercise once per training
		$found = array_values( array_diff( $found, $drill ) );
		$ssg = array_slice( $ssg, 0, max( 2, count( array_filter( $found, $strict ) ) ) );
		$n     = count( $ssg );
		$at    = $day + $turn * 2;
		$open  = $n ? $ssg[ $at % $n ] : null;
		$close = $n > 1 ? $ssg[ ( $at + 1 ) % $n ] : null;

		$warm = $this->warmup( $age, $minutes, $turn * 2 + $day, array_merge( $drill, array_filter( [ $open, $close ] ) ) );
		$m    = self::minutes( max( 30, min( 180, $minutes ) ) - $warm['minutes'], max( 1, count( $drill ) ) );
		$name = (string) $goal['name'];
		$look = self::first_line( (string) ( $goal['look'] ?? '' ) );
		$form = self::form( $age );
		$ex   = fn( int $id, int $min, string $note ): array => [ 'exercise_id' => $id, 'title' => (string) ( $this->rows[ $id ]['title'] ?? '' ), 'minutes' => $min, 'note' => $note ];
		$text = static fn( string $title, string $txt, int $min, string $note = '' ): array => [ 'exercise_id' => null, 'title' => $title, 'text' => $txt, 'minutes' => $min, 'note' => $note ];

		/* translators: %s: learning goal */
		$open_note = sprintf( __( 'Laat spelen en kijk wat al lukt bij %s.', 'online-basketball-coach' ), $name );
		$open_item = $open ? $ex( $open, $m['open'], $open_note )
			/* translators: %s: game form, e.g. 2-tegen-2 */
			: $text( sprintf( __( 'Spelvorm %s', 'online-basketball-coach' ), $form ), sprintf( __( 'Speel %s op een half veld. Weinig regels, veel balcontact.', 'online-basketball-coach' ), $form ), $m['open'], $open_note );

		$codes = array_column( $goal['skills'] ?? [], 'name', 'code' );
		$drill_items = [];
		foreach ( $drill as $i => $id ) {
			$covers        = array_values( array_intersect_key( $codes, array_flip( Classifier::skill_codes( $this->rows[ $id ]['lrn_skills'] ?? '' ) ) ) );
			$drill_items[] = $ex( $id, $m['practice'][ $i ] ?? 0, $covers ? implode( ', ', array_slice( $covers, 0, 3 ) ) : '' );
		}
		if ( ! $drill_items ) {
			/* translators: %s: learning goal */
			$drill_items[] = $text( sprintf( __( 'Oefenen: %s', 'online-basketball-coach' ), $name ), (string) ( $goal['desc'] ?? '' ), $m['practice'][0] ?? 0 );
		}

		/* translators: %s: what the trainer looks at */
		$close_note = $look ? sprintf( __( 'Coach op: %s', 'online-basketball-coach' ), $look ) : sprintf( __( 'Coach op: %s', 'online-basketball-coach' ), $name );
		$close_item = $close ? $ex( $close, $m['close'], $close_note )
			/* translators: 1: game form, 2: learning goal */
			: $text( sprintf( __( 'Spelvorm %s', 'online-basketball-coach' ), $form ), sprintf( __( 'Speel %1$s. Een extra punt als het team laat zien: %2$s.', 'online-basketball-coach' ), $form, $name ), $m['close'], $close_note );

		$question = '';
		foreach ( (array) ( $moments['moments'] ?? [] ) as $mo ) {
			if ( '' === $question && in_array( $goal['goal'], array_column( $mo['goals'] ?? [], 'goal' ), true ) ) {
				$question = (string) ( $mo['question'] ?? '' );
			}
		}
		/* translators: %s: learning goal */
		$question = '' !== $question ? $question : sprintf( __( 'Terugblik op %s: wat lukte vandaag al goed, en wat oefen je de volgende keer?', 'online-basketball-coach' ), $name );

		$cut    = static fn( string $s ) => mb_substr( $s, 0, 60 );
		$blocks = [
			$warm,
			[ 'key' => 'open', 'name' => __( 'Openen met een spelvorm', 'online-basketball-coach' ), 'minutes' => $m['open'], 'items' => [ $open_item ] ],
			/* translators: %s: learning goal */
			[ 'key' => 'practice', 'name' => $cut( sprintf( __( 'Oefenen: %s', 'online-basketball-coach' ), $name ) ), 'minutes' => (int) array_sum( array_column( $drill_items, 'minutes' ) ), 'items' => $drill_items ],
			[ 'key' => 'close', 'name' => __( 'Spelvorm', 'online-basketball-coach' ), 'minutes' => $m['close'], 'items' => [ $close_item ] ],
			[ 'key' => 'back', 'name' => __( 'Terugblik', 'online-basketball-coach' ), 'minutes' => $m['back'], 'items' => [ $text( __( 'Terugblik', 'online-basketball-coach' ), $question, $m['back'] ) ] ],
		];
		return [
			/* translators: %s: learning goal */
			'title'   => mb_substr( sprintf( __( 'Voorbeeldtraining: %s', 'online-basketball-coach' ), $name ), 0, 160 ),
			'minutes' => (int) array_sum( array_column( $blocks, 'minutes' ) ),
			'goal'    => [ 'goal' => (string) $goal['goal'], 'name' => $name, 'role' => (string) ( $goal['role'] ?? '' ) ],
			'blocks'  => $blocks,
		];
	}

	/**
	 * Game forms for a goal: [found, ordered]. Found: small sided games of the main goal, then of the other goals, then
	 * any with players against each other for this age. Ordered: those with "x-tegen-y" first.
	 */
	private function games( array $list, array $goal, array $mine, string $age, callable $rank, callable $is_ssg ): array {
		$found = array_values( array_filter( $mine, $is_ssg ) );
		foreach ( $list as $g ) {
			if ( $g['goal'] !== $goal['goal'] ) {
				$found = array_values( array_unique( array_merge( $found, array_filter( $rank( $g ), $is_ssg ) ) ) );
			}
		}
		if ( '' !== $age ) {
			foreach ( $this->rows as $id => $r ) {
				if ( ! in_array( $id, $found, true ) && null !== $this->size( (int) $id ) && isset( Classifier::ages_in( $r['lrn_ages'] ?? '' )[ $age ] ) ) {
					$found[] = (int) $id;
				}
			}
		}
		$strict = fn( $id ) => null !== $this->size( (int) $id );
		return [ $found, array_values( array_merge( array_filter( $found, $strict ), array_filter( $found, static fn( $id ) => ! $strict( $id ) ) ) ) ];
	}

	/** Players per side of a game form ("3-tegen-2" → 3), from the title or a tag; null without such a form. */
	private function size( int $id ): ?int {
		$r = $this->rows[ $id ] ?? [];
		return preg_match( '/\b([1-5])\s*-?\s*(?:tegen|vs?\.?)\s*-?\s*([1-5])\b/iu', (string) ( $r['title'] ?? '' ) . ',' . (string) ( $r['tags'] ?? '' ), $m ) ? min( (int) $m[1], (int) $m[2] ) : null;
	}

	/**
	 * Training 2 of the week (Masterplan, basismodel): toepassen en beslissen. The same goal as training 1, now only in
	 * game forms from small to large (2-tegen-2, 3-tegen-3, 4-tegen-4); the trainer gives few instructions, watches and
	 * asks. A short warm-up game form, 1–3 game forms by length, a longer look back. Same return shape as build().
	 */
	public function apply( array $goals, ?string $age, int $cid, int $minutes, ?string $main = null, ?array $moments = null, int $turn = 0, array $used = [], bool $keep = false ): ?array {
		$list = self::main_goals( $goals );
		if ( ! $list ) {
			return null;
		}
		$goal = current( array_filter( $list, static fn( $g ) => $g['goal'] === $main ) ) ?: $list[0];
		$age  = (string) $age;
		$rank = fn( array $g ): array => self::by_goal( $this->rows, $g['skills'] ?? [], $age, $cid );
		$is_ssg = fn( int $id ): bool => ExerciseService::is_ssg( $this->rows[ $id ]['tags'] ?? null, (string) ( $this->rows[ $id ]['title'] ?? '' ) );
		[ , $ssg ] = $this->games( $list, $goal, $rank( $goal ), $age, $rank, $is_ssg );
		if ( $turn > 0 && count( $ssg ) > 1 ) {
			$k   = $turn % count( $ssg );
			$ssg = array_merge( array_slice( $ssg, $k ), array_slice( $ssg, 0, $k ) );
		}
		// Exercises of the earlier trainings of the week ($used) come last, as a fallback. With $keep one of them
		// returns first: the same exercise as part 2 of 2 (training 1 learns it, training 2 applies it).
		if ( $used ) {
			$again = array_values( array_intersect( $used, $ssg ) );
			$first = $keep && $again ? [ $again[0] ] : [];
			$ssg   = array_values( array_unique( array_merge( $first, array_diff( $ssg, $used ), $again ) ) );
		}
		$total = max( 30, min( 180, $minutes ) );
		$n     = $total >= 80 ? 3 : ( $total < 45 ? 1 : 2 );
		// One game form per size where possible (small to large), then the next ones.
		$pick  = [];
		$sizes = [];
		foreach ( $ssg as $id ) {
			$z = $this->size( $id ) ?? 9;
			if ( count( $pick ) < $n && ! isset( $sizes[ $z ] ) ) {
				$pick[]      = $id;
				$sizes[ $z ] = true;
			}
		}
		foreach ( $ssg as $id ) {
			if ( count( $pick ) < $n && ! in_array( $id, $pick, true ) ) {
				$pick[] = $id;
			}
		}
		usort( $pick, fn( $a, $b ) => ( $this->size( $a ) ?? 9 ) <=> ( $this->size( $b ) ?? 9 ) );
		$warm  = $this->warmup( $age, $total, $turn * 2 + 1, array_merge( $pick, $used ) );

		$back  = $total >= 60 ? 10 : self::LOOK_BACK;
		$open  = $warm['minutes'];
		// Whole five minutes where possible, the larger forms last.
		$left  = $total - $open - $back;
		$cnt   = max( 1, count( $pick ) );
		$base  = (int) floor( $left / $cnt / 5 ) * 5;
		$parts = array_fill( 0, $cnt, $base );
		for ( $j = $cnt - 1, $rest = $left - $base * $cnt; $rest > 0; $j = ( $j - 1 + $cnt ) % $cnt ) {
			$add          = min( 5, $rest );
			$parts[ $j ] += $add;
			$rest        -= $add;
		}
		$name  = (string) $goal['name'];
		$ex    = fn( int $id, int $min, string $note ): array => [ 'exercise_id' => $id, 'title' => (string) ( $this->rows[ $id ]['title'] ?? '' ), 'minutes' => $min, 'note' => $note ];
		$text  = static fn( string $title, string $txt, int $min, string $note = '' ): array => [ 'exercise_id' => null, 'title' => $title, 'text' => $txt, 'minutes' => $min, 'note' => $note ];
		$form  = self::form( $age );

		$question = '';
		foreach ( (array) ( $moments['moments'] ?? [] ) as $mo ) {
			if ( '' === $question && in_array( $goal['goal'], array_column( $mo['goals'] ?? [], 'goal' ), true ) ) {
				$question = (string) ( $mo['question'] ?? '' );
			}
		}
		$look  = self::first_line( (string) ( $goal['look'] ?? '' ) );
		$look  = '' !== $look ? $look : $name;
		$look  = rtrim( $look, '.' ) . '.';
		$notes = [
			__( 'Laat spelen. Kijk en vraag tussendoor: “Wat zag je, en wat deed je toen?”', 'online-basketball-coach' ),
			/* translators: %s: what the trainer looks at, or the learning goal */
			sprintf( __( 'Let op: %s Geef weinig aanwijzingen, laat spelers zelf kiezen.', 'online-basketball-coach' ), $look ),
			__( 'Laat het team het zelf oplossen. Leg alleen stil als het steeds misgaat.', 'online-basketball-coach' ),
		];
		$items = [];
		foreach ( $pick as $i => $id ) {
			$items[] = $ex( $id, $parts[ $i ] ?? 0, $notes[ min( $i, 2 ) ] );
		}
		if ( ! $items ) {
			/* translators: 1: game form, 2: learning goal */
			$items[] = $text( sprintf( __( 'Spelvorm %s', 'online-basketball-coach' ), $form ), sprintf( __( 'Speel %1$s. Een extra punt als het team laat zien: %2$s.', 'online-basketball-coach' ), $form, $name ), $parts[0] ?? 0, $notes[0] );
		}
		/* translators: %s: learning goal */
		$q      = '' !== $question ? $question : sprintf( __( 'Wat lukte vandaag bij %s?', 'online-basketball-coach' ), $name );
		$blocks = [
			$warm,
			[ 'key' => 'apply', 'name' => __( 'Toepassen in spelvormen', 'online-basketball-coach' ), 'minutes' => (int) array_sum( array_column( $items, 'minutes' ) ), 'items' => $items ],
			[ 'key' => 'back', 'name' => __( 'Terugblik', 'online-basketball-coach' ), 'minutes' => $back, 'items' => [ $text( __( 'Terugblik', 'online-basketball-coach' ), $q . ' ' . __( 'Laat spelers zelf vertellen wat werkte.', 'online-basketball-coach' ), $back ) ] ],
		];
		return [
			/* translators: %s: learning goal */
			'title'   => mb_substr( sprintf( __( 'Voorbeeldtraining: %s', 'online-basketball-coach' ), $name ), 0, 160 ),
			'minutes' => (int) array_sum( array_column( $blocks, 'minutes' ) ),
			'goal'    => [ 'goal' => (string) $goal['goal'], 'name' => $name, 'role' => (string) ( $goal['role'] ?? '' ) ],
			'blocks'  => $blocks,
		];
	}

	/** Minutes of the warm-up (Masterplan: 10–15 minutes, 15 from a training of 75 minutes). */
	public static function warm_minutes( int $total ): int {
		return $total >= 75 ? 15 : ( $total >= 45 ? 10 : 5 );
	}

	/**
	 * How much an exercise is a warm-up game (Masterplan: active game forms, preferably with a ball; tag games,
	 * all-round movement): 0 = not one. A small sided game with players against each other is not a warm-up game.
	 */
	public function warm_score( int $id ): int {
		$r     = $this->rows[ $id ] ?? [];
		$tags  = array_map( 'mb_strtolower', array_map( 'trim', explode( ',', (string) ( $r['tags'] ?? '' ) ) ) );
		$title = (string) ( $r['title'] ?? '' );
		$score = 0;
		if ( in_array( 'warming-up', $tags, true ) || in_array( 'tikspel', $tags, true ) || preg_match( '/tikker|tikspel|warming-up/iu', $title ) ) {
			$score = 3;
		} elseif ( preg_match( '/estafette|trefbal/iu', $title ) ) {
			$score = 2;
		} elseif ( in_array( 'veelzijdig bewegen', $tags, true ) || in_array( 'coördinatie', $tags, true ) ) {
			$score = 1;
		}
		if ( ! $score || null !== $this->size( $id ) ) {
			return 0;
		}
		$text = $title . ' ' . wp_strip_all_tags( (string) ( $r['description'] ?? '' ) );
		return $score + ( preg_match( '/\b(bal|ballen|dribbel\w*)\b/iu', $text ) ? 1 : 0 );
	}

	/**
	 * The warm-up block (Masterplan, RAMP): a tag game or game of all-round movement for this age, another one each
	 * turn; from U16 then a short 1-tegen-1 or 2-tegen-2 at match tempo. $avoid: exercises the training already has.
	 */
	public function warmup( string $age, int $total, int $turn, array $avoid = [] ): array {
		$min   = self::warm_minutes( $total );
		$found = [];
		foreach ( $this->rows as $id => $r ) {
			$id = (int) $id;
			if ( in_array( $id, $avoid, true ) || ( '' !== $age && ! isset( Classifier::ages_in( $r['lrn_ages'] ?? '' )[ $age ] ) ) ) {
				continue;
			}
			$sc = $this->warm_score( $id );
			if ( $sc ) {
				$found[ $id ] = $sc;
			}
		}
		$list = self::ranked( $found );
		$best = array_values( array_filter( $list, static fn( $id ) => $found[ $id ] >= 3 ) );
		$list = count( $best ) >= 3 ? $best : $list; // the real warm-up games when there are enough of them
		$pick = $list ? $list[ $turn % count( $list ) ] : null;
		$old  = in_array( $age, [ 'U16', 'U18', 'U20', 'senior', 'Senioren' ], true ) && $min >= 10;
		$m1   = $old ? $min - 5 : $min;
		$note = __( 'Iedereen in beweging, met bal waar het kan. Weinig uitleg, meteen spelen.', 'online-basketball-coach' );
		$items = [ $pick ? [ 'exercise_id' => $pick, 'title' => (string) ( $this->rows[ $pick ]['title'] ?? '' ), 'minutes' => $m1, 'note' => $note ]
			: [ 'exercise_id' => null, 'title' => __( 'Tikspel met bal', 'online-basketball-coach' ), 'text' => __( 'Bijvoorbeeld dribbeltikkertje: iedereen dribbelt, ook de tikker. Wie getikt is of de bal kwijtraakt, wordt tikker.', 'online-basketball-coach' ), 'minutes' => $m1, 'note' => $note ] ];
		if ( $old ) {
			$fast = null;
			foreach ( $this->rows as $id => $r ) {
				$z = $this->size( (int) $id );
				if ( null === $fast && null !== $z && $z <= 2 && ! in_array( (int) $id, $avoid, true ) && ( '' === $age || isset( Classifier::ages_in( $r['lrn_ages'] ?? '' )[ $age ] ) ) ) {
					$fast = (int) $id;
				}
			}
			$tempo   = __( 'Op hoog tempo, kort en fel.', 'online-basketball-coach' );
			$items[] = $fast ? [ 'exercise_id' => $fast, 'title' => (string) ( $this->rows[ $fast ]['title'] ?? '' ), 'minutes' => 5, 'note' => $tempo ]
				: [ 'exercise_id' => null, 'title' => __( '1-tegen-1 op tempo', 'online-basketball-coach' ), 'text' => __( 'Korte duels 1-tegen-1 vanaf de wing, op hoog tempo. Snel wisselen.', 'online-basketball-coach' ), 'minutes' => 5, 'note' => $tempo ];
		}
		return [ 'key' => 'warm', 'name' => __( 'Warming-up', 'online-basketball-coach' ), 'minutes' => $min, 'items' => $items ];
	}

	/** The game form of an age for when there is no small sided game to take. */
	/**
	 * What part $n of $of of an exercise asks, when the week uses it in more than one training: Makkelijker of the
	 * exercise for the first part and Moeilijker for the later ones.
	 */
	public function part( int $id, int $n, int $of ): string {
		$lc  = static fn( string $t ): string => preg_match( '/^\p{Lu}\p{Ll}/u', $t ) ? mb_strtolower( mb_substr( $t, 0, 1 ) ) . mb_substr( $t, 1 ) : $t;
		$var = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '</p>', '</p> ', (string) ( $this->rows[ $id ][ 1 === $n ? 'easier' : 'harder' ] ?? '' ) ) ), ENT_QUOTES ) ) );
		if ( 1 === $n ) {
			/* translators: %s: the easier variant of the exercise */
			return '' !== $var ? sprintf( __( 'Aanleren: %s Rustig opbouwen, eerst de techniek.', 'online-basketball-coach' ), rtrim( $lc( $var ), '.' ) . '.' )
				: __( 'Aanleren: rustig opbouwen met weinig weerstand, eerst de techniek.', 'online-basketball-coach' );
		}
		/* translators: %s: the harder variant of the exercise */
		return '' !== $var ? sprintf( __( 'Toepassen: %s Live spelen, weinig aanwijzingen; vraag wat ze zagen.', 'online-basketball-coach' ), rtrim( $lc( $var ), '.' ) . '.' )
			: __( 'Toepassen: live spelen met volle weerstand, weinig aanwijzingen; vraag wat ze zagen.', 'online-basketball-coach' );
	}

	public static function form( string $age ): string {
		return [ 'U10' => '2-tegen-2', 'U12' => '3-tegen-3', 'U14' => '3-tegen-3' ][ $age ] ?? '4-tegen-4';
	}

	private static function first_line( string $s ): string {
		$s = trim( wp_strip_all_tags( $s ) );
		$s = preg_split( '/\R|(?<=[.!?])\s/u', $s )[0] ?? '';
		return mb_substr( trim( $s ), 0, 140 );
	}

	/** Length in minutes of a session "HH:MM(:SS)" to "HH:MM(:SS)" (0 when unknown). */
	public static function span( string $from, string $to ): int {
		$a = strtotime( '2000-01-01 ' . $from );
		$b = strtotime( '2000-01-01 ' . $to );
		return $a && $b && $b > $a ? (int) ( ( $b - $a ) / 60 ) : 0;
	}

	/** Length of a training when the schedule says nothing: 60 minutes for the youngest, else 90. */
	public static function default_minutes( ?string $age ): int {
		return in_array( $age, [ 'U10', 'U12' ], true ) ? 60 : 90;
	}
}
