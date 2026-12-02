<?php
namespace OBC\Domain\Help;

defined( 'ABSPATH' ) || exit;

/**
 * Editable help: guides and FAQ are WordPress posts (Basketball Coach → Handleidingen / Veelgestelde vragen),
 * screen texts are one option (Basketball Coach → Schermteksten). data/help/help.json is the starting set:
 * on each plugin version, guides and questions that were never imported before are added as posts.
 * A post that nobody edited since the import follows a newer text in help.json (meta _obc_src = hash of the
 * imported content; older imports: never modified). An edited post is kept and listed as outdated in wp-admin.
 * Deleted posts stay deleted. The changelog ("Wat is nieuw") always comes from help.json.
 */
final class HelpContent {

	public const GUIDE    = 'obc_help';
	public const FAQ      = 'obc_faq';
	public const SEEDED   = 'obc_help_seeded';
	public const SYNCED   = 'obc_help_synced';
	public const SCREENS  = 'obc_help_screens';
	public const OUTDATED = 'obc_help_outdated';
	private const SRC     = '_obc_src';

	public static function init(): void {
		add_action( 'init', [ self::class, 'register' ] );
		add_action( 'init', [ self::class, 'maybe_sync' ], 20 );
	}

	private static function caps(): array {
		$c = 'obc_platform_admin';
		return array_fill_keys( [ 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'edit_published_posts', 'edit_private_posts', 'create_posts' ], $c );
	}

	public static function register(): void {
		$base = [
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => 'online-basketball-coach',
			'show_in_rest' => true,
			'rewrite'      => false,
			'query_var'    => false,
			'map_meta_cap' => true,
			'capabilities' => self::caps(),
		];
		register_post_type(
			self::GUIDE,
			$base + [
				'labels'   => [
					'name'          => __( 'Handleidingen', 'online-basketball-coach' ),
					'singular_name' => __( 'Handleiding', 'online-basketball-coach' ),
					'add_new'       => __( 'Nieuwe handleiding', 'online-basketball-coach' ),
					'add_new_item'  => __( 'Nieuwe handleiding', 'online-basketball-coach' ),
					'edit_item'     => __( 'Handleiding bewerken', 'online-basketball-coach' ),
					'all_items'     => __( 'Handleidingen', 'online-basketball-coach' ),
					'search_items'  => __( 'Handleidingen zoeken', 'online-basketball-coach' ),
					'not_found'     => __( 'Geen handleidingen.', 'online-basketball-coach' ),
				],
				'supports' => [ 'title', 'editor', 'page-attributes', 'revisions' ],
			]
		);
		register_post_type(
			self::FAQ,
			$base + [
				'labels'   => [
					'name'          => __( 'Veelgestelde vragen', 'online-basketball-coach' ),
					'singular_name' => __( 'Vraag', 'online-basketball-coach' ),
					'add_new'       => __( 'Nieuwe vraag', 'online-basketball-coach' ),
					'add_new_item'  => __( 'Nieuwe vraag', 'online-basketball-coach' ),
					'edit_item'     => __( 'Vraag bewerken', 'online-basketball-coach' ),
					'all_items'     => __( 'Veelgestelde vragen', 'online-basketball-coach' ),
					'not_found'     => __( 'Geen vragen.', 'online-basketball-coach' ),
				],
				'supports' => [ 'title', 'editor', 'page-attributes', 'revisions' ],
			]
		);
	}

	/** Once per plugin version and help.json content: import new guides/questions, follow newer texts for unedited ones. */
	public static function maybe_sync(): void {
		if ( get_option( self::SYNCED ) === self::stamp() || get_transient( 'obc_help_sync_lock' ) ) {
			return;
		}
		set_transient( 'obc_help_sync_lock', 1, MINUTE_IN_SECONDS );
		self::sync();
		delete_transient( 'obc_help_sync_lock' );
	}

	/**
	 * Position for a new guide or question at index $i of help.json: between the posts of its neighbours, so a text
	 * added in the middle of help.json also shows up there (a fresh install gets 10, 20, 30 …).
	 */
	private static function slot( array $orders, int $i ): int {
		$prev = null;
		for ( $k = $i - 1; $k >= 0 && null === $prev; $k-- ) {
			$prev = $orders[ $k ] ?? null;
		}
		$next = null;
		for ( $k = $i + 1, $n = count( $orders ); $k < $n && null === $next; $k++ ) {
			$next = $orders[ $k ] ?? null;
		}
		if ( null === $prev ) {
			return null === $next ? ( $i + 1 ) * 10 : max( 0, $next - 5 );
		}
		return null === $next || $next - $prev > 1 ? $prev + ( null === $next ? 10 : max( 1, intdiv( $next - $prev, 2 ) ) ) : $prev;
	}

	public static function sync(): int {
		$json     = HelpService::json_nl();
		$seeded   = (array) get_option( self::SEEDED, [] );
		$outdated = [];
		$added    = 0;
		$orders = [];
		foreach ( array_values( $json['guides'] ) as $i => $g ) {
			$post         = in_array( 'g:' . $g['key'], $seeded, true ) ? self::find( self::GUIDE, $g['key'], null ) : null;
			$orders[ $i ] = $post ? (int) $post->menu_order : null;
		}
		foreach ( array_values( $json['guides'] ) as $i => $g ) {
			$id      = 'g:' . $g['key'];
			$content = self::to_blocks( $g['blocks'] ?? [] );
			if ( in_array( $id, $seeded, true ) ) {
				$post = self::find( self::GUIDE, $g['key'], null );
				if ( $post && ! self::refresh( $post, $g['title'], $content ) ) {
					$outdated[ $id ] = $post->ID;
				}
				continue;
			}
			$pid = wp_insert_post( [ 'post_type' => self::GUIDE, 'post_status' => 'publish', 'post_title' => $g['title'], 'post_name' => $g['key'], 'post_content' => $content, 'menu_order' => self::slot( $orders, $i ) ] );
			$orders[ $i ] = (int) get_post_field( 'menu_order', $pid );
			self::mark( $pid );
			$seeded[] = $id;
			++$added;
		}
		$orders = [];
		foreach ( array_values( $json['faq'] ) as $i => $q ) {
			$post         = in_array( 'q:' . md5( $q['q'] ), $seeded, true ) ? self::find( self::FAQ, null, $q['q'] ) : null;
			$orders[ $i ] = $post ? (int) $post->menu_order : null;
		}
		foreach ( array_values( $json['faq'] ) as $i => $q ) {
			$id      = 'q:' . md5( $q['q'] );
			$content = self::to_blocks( [ [ 'p' => $q['a'] ] ] );
			if ( in_array( $id, $seeded, true ) ) {
				$post = self::find( self::FAQ, null, $q['q'] );
				if ( $post && ! self::refresh( $post, $q['q'], $content ) ) {
					$outdated[ $id ] = $post->ID;
				}
				continue;
			}
			$pid = wp_insert_post( [ 'post_type' => self::FAQ, 'post_status' => 'publish', 'post_title' => $q['q'], 'post_content' => $content, 'menu_order' => self::slot( $orders, $i ) ] );
			$orders[ $i ] = (int) get_post_field( 'menu_order', $pid );
			self::mark( $pid );
			$seeded[] = $id;
			++$added;
		}
		update_option( self::SEEDED, $seeded, false );
		update_option( self::OUTDATED, $outdated, false );
		update_option( self::SYNCED, self::stamp(), false );
		return $added;
	}

	private static function stamp(): string {
		$file = OBC_DIR . 'data/help/help.json';
		return OBC_VERSION . ':' . ( is_readable( $file ) ? md5_file( $file ) : '' );
	}

	private static function find( string $type, ?string $slug, ?string $title ): ?\WP_Post {
		$args  = [ 'post_type' => $type, 'post_status' => [ 'publish', 'draft', 'pending', 'private' ], 'numberposts' => 1, 'suppress_filters' => true ];
		$posts = $slug ? get_posts( $args + [ 'name' => $slug ] ) : get_posts( $args + [ 'title' => $title ] );
		return $posts[0] ?? null;
	}

	/** Remembers the content as imported, so a later version can tell whether someone edited it. */
	private static function mark( $pid ): void {
		if ( $pid && ! is_wp_error( $pid ) ) {
			update_post_meta( (int) $pid, self::SRC, md5( (string) get_post_field( 'post_content', (int) $pid, 'raw' ) ) );
		}
	}

	private static function untouched( \WP_Post $p ): bool {
		$src = (string) get_post_meta( $p->ID, self::SRC, true );
		return '' !== $src ? md5( (string) $p->post_content ) === $src : $p->post_modified_gmt === $p->post_date_gmt;
	}

	/** True when the post now matches help.json (updated or already equal); false when it was edited and differs. */
	private static function refresh( \WP_Post $p, string $title, string $content ): bool {
		if ( trim( (string) $p->post_content ) === trim( $content ) ) {
			return true;
		}
		if ( ! self::untouched( $p ) ) {
			return false;
		}
		self::adopt( $p->ID, $title, $content );
		return true;
	}

	/** Replaces the text with the shipped one (the old text stays as a revision). */
	public static function adopt( int $pid, string $title, string $content ): void {
		wp_update_post( [ 'ID' => $pid, 'post_title' => $title, 'post_content' => $content ] );
		self::mark( $pid );
	}

	/** The shipped [title, content] for a seeded id (g:key or q:md5). */
	public static function shipped( string $id ): ?array {
		$json = HelpService::json_nl();
		foreach ( $json['guides'] as $g ) {
			if ( 'g:' . $g['key'] === $id ) {
				return [ $g['title'], self::to_blocks( $g['blocks'] ?? [] ) ];
			}
		}
		foreach ( $json['faq'] as $q ) {
			if ( 'q:' . md5( $q['q'] ) === $id ) {
				return [ $q['q'], self::to_blocks( [ [ 'p' => $q['a'] ] ] ) ];
			}
		}
		return null;
	}

	/** help.json blocks → block editor markup. */
	public static function to_blocks( array $blocks ): string {
		$out = [];
		foreach ( $blocks as $b ) {
			if ( isset( $b['h'] ) ) {
				$out[] = "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . esc_html( $b['h'] ) . "</h3>\n<!-- /wp:heading -->";
			} elseif ( isset( $b['p'] ) ) {
				$out[] = "<!-- wp:paragraph -->\n<p>" . esc_html( $b['p'] ) . "</p>\n<!-- /wp:paragraph -->";
			} elseif ( isset( $b['ul'] ) || isset( $b['ol'] ) ) {
				$ol    = isset( $b['ol'] );
				$items = implode( '', array_map( static fn( $x ) => "<!-- wp:list-item -->\n<li>" . esc_html( $x ) . "</li>\n<!-- /wp:list-item -->", (array) ( $ol ? $b['ol'] : $b['ul'] ) ) );
				$tag   = $ol ? 'ol' : 'ul';
				$out[] = '<!-- wp:list' . ( $ol ? ' {"ordered":true}' : '' ) . " -->\n<{$tag} class=\"wp-block-list\">{$items}</{$tag}>\n<!-- /wp:list -->";
			}
		}
		return implode( "\n\n", $out );
	}

	private static function html( \WP_Post $p ): string {
		$c = (string) $p->post_content;
		$c = has_blocks( $c ) ? do_blocks( $c ) : wpautop( $c );
		return wp_kses_post( trim( $c ) );
	}

	private static function posts( string $type ): array {
		return get_posts( [ 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => [ 'menu_order' => 'ASC', 'title' => 'ASC' ], 'suppress_filters' => false ] );
	}

	/** Null until the first import ran: then help.json is used as is. */
	public static function guides(): ?array {
		if ( false === get_option( self::SYNCED, false ) ) {
			return null;
		}
		return array_map( static fn( \WP_Post $p ) => [ 'id' => $p->ID, 'key' => $p->post_name ?: 'h' . $p->ID, 'title' => get_the_title( $p ), 'html' => self::html( $p ) ], self::posts( self::GUIDE ) );
	}

	public static function faq(): ?array {
		if ( false === get_option( self::SYNCED, false ) ) {
			return null;
		}
		return array_map( static fn( \WP_Post $p ) => [ 'id' => $p->ID, 'q' => get_the_title( $p ), 'html' => self::html( $p ) ], self::posts( self::FAQ ) );
	}

	/** screen => [intro?, guide?] set in Schermteksten; empty fields fall back to help.json. */
	public static function screen_overrides(): array {
		return (array) get_option( self::SCREENS, [] );
	}
}
