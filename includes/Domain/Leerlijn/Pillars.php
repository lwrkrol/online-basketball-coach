<?php
/**
 * The five development pillars of the Masterplan (ontwikkelpijlers) and the fixed link from the themes of the
 * leerlijn to them. Mentaal sterk and Basketbal toegewijd have no learning goals: the trainer writes about them in the
 * handover of a team.
 *
 * @package OBC
 */

declare( strict_types=1 );

namespace OBC\Domain\Leerlijn;

final class Pillars {

	public const KEYS = [ 'wedstrijdbewust', 'technicus', 'fysiek', 'mentaal', 'toegewijd' ];

	/** Pillars without learning goals: the trainer writes a text in the handover. */
	public const TEXT = [ 'mentaal', 'toegewijd' ];

	/** Theme code of the leerlijn → pillar. Other themes (own leerlijn) count as Vaardige technicus. */
	public const THEMES = [
		'T01' => 'technicus', // Voetenwerk aanval
		'T02' => 'technicus', // Balvaardigheid
		'T03' => 'technicus', // Dribbelen
		'T04' => 'technicus', // Passen en vangen
		'T05' => 'technicus', // Schieten
		'T06' => 'technicus', // Lay-ups en finishen
		'T07' => 'technicus', // 1-tegen-1
		'T10' => 'technicus', // Rebounden
		'T14' => 'technicus', // Posten
		'T16' => 'technicus', // Voetenwerk verdediging
		'T08' => 'wedstrijdbewust', // Samenspelen
		'T09' => 'wedstrijdbewust', // Verdedigen
		'T11' => 'wedstrijdbewust', // Transitie aanval
		'T13' => 'wedstrijdbewust', // Transitie verdediging
		'T15' => 'wedstrijdbewust', // Screenen
		'T17' => 'wedstrijdbewust', // Screens verdedigen
		'T12' => 'fysiek', // Veelzijdig bewegen
	];

	public static function of_theme( string $code ): string {
		return self::THEMES[ strtoupper( $code ) ] ?? 'technicus';
	}

	/** [[key, name]] in the order of the Masterplan. */
	public static function all(): array {
		$names = [
			'wedstrijdbewust' => __( 'Wedstrijdbewust', 'online-basketball-coach' ),
			'technicus'       => __( 'Vaardige technicus', 'online-basketball-coach' ),
			'fysiek'          => __( 'Fysiek robuust', 'online-basketball-coach' ),
			'mentaal'         => __( 'Mentaal sterk', 'online-basketball-coach' ),
			'toegewijd'       => __( 'Basketbal toegewijd', 'online-basketball-coach' ),
		];
		return array_map( static fn( $k ) => [ 'key' => $k, 'name' => $names[ $k ] ], self::KEYS );
	}
}
