<?php
namespace OBC\Domain\Plans;

use OBC\Infrastructure\Context;

defined( 'ABSPATH' ) || exit;

/**
 * The basic development plan: a concept without the Masterplan, for every coach (and the only template on a site in
 * another language). Chapters with a starting text the coach rewrites, and the skills of onlinebasketballcoach.nl in
 * the age category where the basic planning starts them, repeated where that planning comes back to them.
 */
final class BasisTemplate {

	public const KEY = 'obc-basis';

	/** The template in the shape of data/plan-templates/*.json; null without the plan template file. */
	public static function get( Context $ctx ): ?array {
		$tpls = PlanService::templates( $ctx );
		$src  = $tpls['nbb-masterplan-2026'] ?? null;
		if ( ! $src ) {
			return null;
		}
		$plan  = (array) ( $src['basis_obc'] ?? [] );
		$order = array_keys( $plan );
		// Per skill (lower case): the age categories of the basic planning in which it comes, in order.
		$where = [];
		foreach ( $plan as $code => $blocks ) {
			foreach ( (array) $blocks as $titles ) {
				foreach ( (array) $titles as $t ) {
					$k = mb_strtolower( (string) $t );
					if ( ! in_array( (string) $code, $where[ $k ] ?? [], true ) ) {
						$where[ $k ][] = (string) $code;
					}
				}
			}
		}
		$skills = [];
		foreach ( (array) ( $src['skills'] ?? [] ) as $r ) {
			if ( 'obc' !== ( $r['group'] ?? '' ) ) {
				continue;
			}
			$cats  = $where[ mb_strtolower( (string) $r['title'] ) ] ?? [];
			$start = (string) ( $r['start'] ?? '' ) ?: ( $cats[0] ?? '' );
			$at    = array_search( $start, $order, true );
			$rep   = array_values( array_filter( $cats, static fn( $c ) => $c !== $start && false !== $at && array_search( $c, $order, true ) > $at ) );
			$r['start']  = $start;
			$r['repeat'] = implode( ',', $rep );
			$skills[]    = $r;
		}
		return [
			'key'         => self::KEY,
			'name'        => __( 'Basisplan', 'online-basketball-coach' ),
			'short'       => __( 'het basisplan', 'online-basketball-coach' ),
			'description' => __( 'Een opleidingsplan met hoofdstukken om zelf aan te vullen en de vaardigheden van de vaardighedenbank in de leeftijdscategorie waarin ze worden aangeleerd, met herhalingen voor de oudere teams.', 'online-basketball-coach' ),
			'source'      => obc_brand(),
			/* translators: %s: season name */
			'title'       => __( 'Opleidingsplan %s', 'online-basketball-coach' ),
			'chapters'    => self::chapters(),
			'skills'      => $skills,
			'basis_obc'   => $plan,
		];
	}

	/** [kind, title, body]: in the site language. */
	private static function chapters(): array {
		$rows = '' === ContentI18n::lang() ? self::nl() : self::en();
		return array_map( static fn( $c ) => [ 'kind' => $c[0], 'title' => $c[1], 'body' => $c[2] ], $rows );
	}

	private static function nl(): array {
		return [
			[ 'text', 'Visie en doelen', '<p>Dit plan beschrijft hoe ik spelers opleid: wat ze per leeftijd leren, in welke volgorde en hoe ik dat in trainingen en wedstrijden breng. Het is een basis; pas de tekst aan aan je eigen situatie.</p><p><strong>Mijn visie</strong></p><ul><li>Spelers leren basketbal door het te spelen: zoveel mogelijk balcontacten, beslissingen en plezier.</li><li>Eerst de basis (balbehandeling, voetenwerk, passen, afronden), daarna samenspel en spelinzicht.</li><li>Ontwikkeling gaat voor de uitslag, zeker in de jeugd.</li><li>Elke speler wordt beter, niet alleen de beste spelers.</li></ul><p><strong>Doelen voor dit seizoen</strong> (vul aan)</p><ul><li>…</li><li>…</li><li>…</li></ul>' ],
			[ 'text', 'Mijn teams en spelers', '<p>Beschrijf voor welke teams dit plan geldt: leeftijd, niveau, aantal spelers, aantal trainingen per week en de trainingsduur.</p><table><thead><tr><th>Team</th><th>Leeftijd</th><th>Niveau</th><th>Trainingen per week</th></tr></thead><tbody><tr><td>…</td><td>…</td><td>…</td><td>…</td></tr></tbody></table><p>Noteer ook wat opvalt aan de groep: sterke punten, aandachtspunten en spelers die extra uitdaging of begeleiding nodig hebben.</p>' ],
			[ 'skills', 'Opleidingslijn', '<p>Per leeftijdscategorie de vaardigheden die daar worden aangeleerd. Een vaardigheid begint in één categorie en komt in oudere categorieën terug als herhaling (↻). Zet vaardigheden aan of uit, verplaats ze of voeg je eigen vaardigheden toe. Het planbord verdeelt ze daarna over de blokken van het seizoen.</p>' ],
			[ 'text', 'Accenten per leeftijd', '<p><strong>U10</strong>: plezier en bewegen. Balgevoel, dribbelen met links en rechts, stoppen en starten, eenvoudige passes en de lay-up. Veel kleine spelvormen, korte uitleg.</p><p><strong>U12</strong>: de basistechniek. Passen en vangen, de pivot, het schot met goede techniek, de eerste 1-tegen-1 situaties en eenvoudig samenspel (passen en snijden). Iedereen speelt op alle posities.</p><p><strong>U14</strong>: techniek onder druk en de eerste spelprincipes. Spacing, give and go, back cut, help-verdediging en rebound. Meer 2-tegen-2 en 3-tegen-3.</p><p><strong>U16</strong>: spelinzicht. Lezen en reageren, het eerste blokspel (pick and roll), team-verdediging en transitie. Fysieke training wordt belangrijker.</p><p><strong>U18 en ouder</strong>: verfijnen en specialiseren. Spelsystemen, scouting, wedstrijdvoorbereiding en rollen in het team. Belangrijke vaardigheden komen terug als herhaling.</p>' ],
			[ 'text', 'Seizoensopbouw', '<p>Het seizoen is verdeeld in blokken van ongeveer tien weken. Per blok staan op het planbord de vaardigheden waar ik in die periode de nadruk op leg. In de trainingen kies ik eerst oefeningen bij de vaardigheden van de week.</p><ul><li><strong>Blok 1</strong> (start seizoen): de basis herhalen, team leren kennen, regels en afspraken.</li><li><strong>Blok 2</strong>: nieuwe techniek en de eerste spelprincipes.</li><li><strong>Blok 3</strong>: toepassen in spelvormen en wedstrijdsituaties.</li><li><strong>Blok 4</strong> (einde seizoen): verdiepen, evalueren en vooruitkijken.</li></ul><p>Vakanties en wedstrijdvrije weken zet je op het planbord uit.</p>' ],
			[ 'text', 'Trainingsopbouw', '<p>Een training bestaat uit vaste blokken:</p><ol><li><strong>Warming-up</strong> (10–15 min): bewegen met bal, een spelletje, mobiliteit.</li><li><strong>Techniek</strong> (20–30 min): de vaardigheid van de week, eerst zonder en dan met weerstand.</li><li><strong>Spelvorm</strong> (20–30 min): de vaardigheid toepassen in 2-tegen-2, 3-tegen-3 of 5-tegen-5.</li><li><strong>Afsluiting</strong> (5–10 min): vrije worpen, terugblik, afspraken.</li></ol><p>Zoveel mogelijk spelers tegelijk bezig, korte uitleg, veel herhaling en zoveel mogelijk wedstrijdecht.</p>' ],
			[ 'text', 'Coachstijl en werkwijze', '<p>Beschrijf hoe je coacht (vul aan):</p><ul><li>Hoe geef ik uitleg en feedback? (kort, positief, één aandachtspunt tegelijk)</li><li>Hoe verdeel ik speeltijd?</li><li>Welke afspraken gelden in training en wedstrijd?</li><li>Hoe betrek ik ouders en spelers?</li></ul>' ],
			[ 'text', 'Evaluatie en herziening', '<p>Halverwege en aan het einde van het seizoen kijk ik terug: wat beheersen de spelers, wat nog niet, en wat pas ik aan in het plan of op het planbord? Na het seizoen maak ik een nieuwe versie van dit plan voor het volgende seizoen.</p><ul><li>Evaluatiemoment 1: …</li><li>Evaluatiemoment 2: …</li></ul>' ],
		];
	}

	private static function en(): array {
		return [
			[ 'text', 'Vision and goals', '<p>This plan describes how I develop players: what they learn at each age, in what order, and how I bring that into practices and games. It is a starting point; adapt the text to your own situation.</p><p><strong>My vision</strong></p><ul><li>Players learn basketball by playing it: as many touches, decisions and as much fun as possible.</li><li>Fundamentals first (ball handling, footwork, passing, finishing), then playing together and game insight.</li><li>Development comes before the score, especially in youth basketball.</li><li>Every player gets better, not just the best players.</li></ul><p><strong>Goals for this season</strong> (fill in)</p><ul><li>…</li><li>…</li><li>…</li></ul>' ],
			[ 'text', 'My teams and players', '<p>Describe the teams this plan is for: age, level, number of players, practices per week and practice length.</p><table><thead><tr><th>Team</th><th>Age</th><th>Level</th><th>Practices per week</th></tr></thead><tbody><tr><td>…</td><td>…</td><td>…</td><td>…</td></tr></tbody></table><p>Also note what stands out about the group: strengths, points to work on, and players who need an extra challenge or extra support.</p>' ],
			[ 'skills', 'Development pathway', '<p>For each age group, the skills that are taught there. A skill starts in one age group and comes back in older age groups as a repetition (↻). Switch skills on or off, move them or add your own. The planning board then spreads them over the blocks of the season.</p>' ],
			[ 'text', 'Focus by age', '<p><strong>U10</strong>: fun and movement. Ball feel, dribbling with both hands, stopping and starting, simple passes and the layup. Lots of small-sided games, short explanations.</p><p><strong>U12</strong>: the fundamentals. Passing and catching, the pivot, shooting with good form, the first 1-on-1 situations and simple team play (pass and cut). Everyone plays every position.</p><p><strong>U14</strong>: fundamentals under pressure and the first principles of play. Spacing, give and go, back cut, help defense and rebounding. More 2-on-2 and 3-on-3.</p><p><strong>U16</strong>: game insight. Read and react, the first screening game (pick and roll), team defense and transition. Physical training becomes more important.</p><p><strong>U18 and older</strong>: refining and specialising. Offensive and defensive systems, scouting, game preparation and roles within the team. Key skills come back as repetitions.</p>' ],
			[ 'text', 'Season structure', '<p>The season is divided into blocks of about ten weeks. For each block the planning board shows the skills I focus on in that period. In practices I first pick drills for the skills of the week.</p><ul><li><strong>Block 1</strong> (start of the season): review the fundamentals, get to know the team, rules and agreements.</li><li><strong>Block 2</strong>: new technique and the first principles of play.</li><li><strong>Block 3</strong>: applying it in games and game situations.</li><li><strong>Block 4</strong> (end of the season): deepening, evaluating and looking ahead.</li></ul><p>Mark holidays and weeks without practice on the planning board.</p>' ],
			[ 'text', 'Practice structure', '<p>A practice has fixed parts:</p><ol><li><strong>Warm-up</strong> (10–15 min): moving with the ball, a game, mobility.</li><li><strong>Technique</strong> (20–30 min): the skill of the week, first without and then with resistance.</li><li><strong>Game situation</strong> (20–30 min): applying the skill in 2-on-2, 3-on-3 or 5-on-5.</li><li><strong>Cool-down</strong> (5–10 min): free throws, looking back, agreements.</li></ol><p>As many players active at once as possible, short explanations, lots of repetition and as game-like as possible.</p>' ],
			[ 'text', 'Coaching style and approach', '<p>Describe how you coach (fill in):</p><ul><li>How do I explain and give feedback? (short, positive, one point at a time)</li><li>How do I divide playing time?</li><li>Which agreements apply in practices and games?</li><li>How do I involve parents and players?</li></ul>' ],
			[ 'text', 'Evaluation and review', '<p>Halfway through and at the end of the season I look back: what have the players mastered, what not yet, and what do I change in the plan or on the planning board? After the season I make a new version of this plan for the next season.</p><ul><li>Evaluation moment 1: …</li><li>Evaluation moment 2: …</li></ul>' ],
		];
	}
}
