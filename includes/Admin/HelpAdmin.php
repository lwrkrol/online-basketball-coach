<?php
namespace OBC\Admin;

use OBC\Domain\Help\HelpContent;
use OBC\Domain\Help\HelpService;

defined( 'ABSPATH' ) || exit;

/** Basketball Coach → Schermteksten: the short text and guide link behind the ?-button on each app screen. */
final class HelpAdmin {

	public static function init(): void {
		add_action( 'admin_menu', static fn() => add_submenu_page( 'online-basketball-coach', __( 'Schermteksten', 'online-basketball-coach' ), __( 'Schermteksten', 'online-basketball-coach' ), 'obc_platform_admin', 'obc-help-screens', [ self::class, 'render' ] ), 20 );
		add_action( 'admin_post_obc_help_screens', [ self::class, 'save' ] );
		add_action( 'admin_post_obc_help_import', [ self::class, 'import' ] );
		add_action( 'admin_post_obc_help_adopt', [ self::class, 'adopt' ] );
		add_action( 'admin_notices', [ self::class, 'notice' ] );
	}

	/** Short pointer on the guide/FAQ list screens. */
	public static function notice(): void {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $s || 'edit' !== $s->base || ! in_array( $s->post_type, [ HelpContent::GUIDE, HelpContent::FAQ ], true ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Deze teksten staan in de app onder Help. Gepubliceerde items zijn direct zichtbaar voor alle coaches; concepten niet. Het veld Volgorde (rechts bij het bewerken) bepaalt de volgorde in de app.', 'online-basketball-coach' ) . '</p></div>';
		$type = $s->post_type;
		$out  = array_filter( (array) get_option( HelpContent::OUTDATED, [] ), static fn( $pid ) => get_post_type( (int) $pid ) === $type );
		if ( isset( $_GET['obc_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['obc_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( ! $out ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Nieuwere standaardtekst beschikbaar', 'online-basketball-coach' ) . '</strong><br>' . esc_html__( 'Deze teksten zijn hier aangepast, en de plugin heeft er een nieuwere versie van. Jouw tekst blijft staan. Neem je de standaardtekst over, dan blijft jouw versie bewaard onder Revisies.', 'online-basketball-coach' ) . '</p><ul style="list-style:disc;padding-left:20px">';
		foreach ( $out as $id => $pid ) {
			$base = [ 'action' => 'obc_help_adopt', 'id' => $id, '_wpnonce' => wp_create_nonce( 'obc_help_adopt' ) ];
			echo '<li><a href="' . esc_url( get_edit_post_link( (int) $pid ) ) . '">' . esc_html( get_the_title( (int) $pid ) ) . '</a> — <a href="' . esc_url( add_query_arg( $base, admin_url( 'admin-post.php' ) ) ) . '">' . esc_html__( 'Standaardtekst overnemen', 'online-basketball-coach' ) . '</a> · <a href="' . esc_url( add_query_arg( $base + [ 'keep' => 1 ], admin_url( 'admin-post.php' ) ) ) . '">' . esc_html__( 'Mijn tekst houden', 'online-basketball-coach' ) . '</a></li>';
		}
		echo '</ul></div>';
	}

	/** Takes over the shipped text for one outdated guide/question, or keeps the own text and drops the notice. */
	public static function adopt(): void {
		if ( ! current_user_can( 'obc_platform_admin' ) || ! check_admin_referer( 'obc_help_adopt' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'online-basketball-coach' ), 403 );
		}
		$id   = sanitize_text_field( wp_unslash( $_GET['id'] ?? '' ) );
		$out  = (array) get_option( HelpContent::OUTDATED, [] );
		$pid  = (int) ( $out[ $id ] ?? 0 );
		$type = $pid ? get_post_type( $pid ) : HelpContent::GUIDE;
		$msg  = __( 'Je tekst blijft staan.', 'online-basketball-coach' );
		if ( $pid && empty( $_GET['keep'] ) && ( $s = HelpContent::shipped( $id ) ) ) {
			HelpContent::adopt( $pid, $s[0], $s[1] );
			$msg = __( 'Standaardtekst overgenomen. Je eigen versie staat onder Revisies.', 'online-basketball-coach' );
		}
		unset( $out[ $id ] );
		update_option( HelpContent::OUTDATED, $out, false );
		wp_safe_redirect( add_query_arg( [ 'post_type' => $type, 'obc_msg' => rawurlencode( $msg ) ], admin_url( 'edit.php' ) ) );
		exit;
	}

	public static function render(): void {
		$json   = HelpService::json_nl();
		$over   = HelpContent::screen_overrides();
		$guides = get_posts( [ 'post_type' => HelpContent::GUIDE, 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => [ 'menu_order' => 'ASC', 'title' => 'ASC' ] ] );
		$msg    = isset( $_GET['obc_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['obc_msg'] ) ) : ''; // phpcs:ignore
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Schermteksten', 'online-basketball-coach' ); ?></h1>
			<?php if ( $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>
			<p style="max-width:70ch"><?php esc_html_e( 'Elk scherm in de app heeft een vraagteken rechtsboven. Daarachter staat een korte uitleg en een link naar een handleiding. Laat een veld leeg voor de standaardtekst (lichtgrijs).', 'online-basketball-coach' ); ?></p>
			<p>
				<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . HelpContent::GUIDE ) ); ?>"><?php esc_html_e( 'Handleidingen bewerken', 'online-basketball-coach' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . HelpContent::FAQ ) ); ?>"><?php esc_html_e( 'Veelgestelde vragen bewerken', 'online-basketball-coach' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'obc_help_screens' ); ?>
				<input type="hidden" name="action" value="obc_help_screens">
				<table class="widefat striped" style="max-width:1100px">
					<thead><tr><th style="width:160px"><?php esc_html_e( 'Scherm', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Uitleg', 'online-basketball-coach' ); ?></th><th style="width:240px"><?php esc_html_e( 'Handleiding', 'online-basketball-coach' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $json['screens'] as $key => $sc ) : ?>
						<?php $o = (array) ( $over[ $key ] ?? [] ); ?>
						<tr>
							<td><strong><?php echo esc_html( $sc['title'] ?? $key ); ?></strong><br><code>#/<?php echo esc_html( $key ); ?></code></td>
							<td><textarea class="large-text" rows="3" name="screens[<?php echo esc_attr( $key ); ?>][intro]" placeholder="<?php echo esc_attr( $sc['intro'] ?? '' ); ?>"><?php echo esc_textarea( (string) ( $o['intro'] ?? '' ) ); ?></textarea></td>
							<td>
								<select name="screens[<?php echo esc_attr( $key ); ?>][guide]" style="max-width:100%">
									<option value=""><?php echo esc_html( sprintf( __( 'Standaard (%s)', 'online-basketball-coach' ), $sc['guide'] ?? '—' ) ); ?></option>
									<?php foreach ( $guides as $g ) : ?>
										<option value="<?php echo esc_attr( $g->post_name ); ?>" <?php selected( (string) ( $o['guide'] ?? '' ), $g->post_name ); ?>><?php echo esc_html( get_the_title( $g ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Opslaan', 'online-basketball-coach' ) ); ?>
			</form>
			<hr>
			<h2><?php esc_html_e( 'Standaardteksten', 'online-basketball-coach' ); ?></h2>
			<p class="description" style="max-width:70ch"><?php esc_html_e( 'Bij een update van de plugin worden nieuwe handleidingen en vragen automatisch toegevoegd. Wat je zelf hebt aangepast of verwijderd blijft zoals het is. Met de knop hieronder zet je verwijderde standaardteksten terug; bestaande teksten worden niet overschreven.', 'online-basketball-coach' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'obc_help_import' ); ?>
				<input type="hidden" name="action" value="obc_help_import">
				<?php submit_button( __( 'Ontbrekende standaardteksten terugzetten', 'online-basketball-coach' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	private static function guard( string $a ): void {
		if ( ! current_user_can( 'obc_platform_admin' ) ) {
			wp_die( esc_html__( 'Geen toegang.', 'online-basketball-coach' ), 403 );
		}
		check_admin_referer( $a );
	}

	private static function back( string $msg ): void {
		wp_safe_redirect( add_query_arg( [ 'page' => 'obc-help-screens', 'obc_msg' => rawurlencode( $msg ) ], admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save(): void {
		self::guard( 'obc_help_screens' );
		$known = HelpService::json_nl()['screens'];
		$out   = [];
		foreach ( (array) wp_unslash( $_POST['screens'] ?? [] ) as $key => $o ) { // phpcs:ignore
			$key = sanitize_key( $key );
			if ( ! isset( $known[ $key ] ) ) {
				continue;
			}
			$row = array_filter(
				[
					'intro' => mb_substr( sanitize_textarea_field( (string) ( $o['intro'] ?? '' ) ), 0, 600 ),
					'guide' => sanitize_title( (string) ( $o['guide'] ?? '' ) ),
				],
				'strlen'
			);
			if ( $row ) {
				$out[ $key ] = $row;
			}
		}
		update_option( HelpContent::SCREENS, $out, false );
		self::back( __( 'Schermteksten opgeslagen.', 'online-basketball-coach' ) );
	}

	/** Re-adds shipped guides/questions whose post is gone (trashed or deleted); never overwrites. */
	public static function import(): void {
		self::guard( 'obc_help_import' );
		$json   = HelpService::json_nl();
		$seeded = (array) get_option( HelpContent::SEEDED, [] );
		$have_g = wp_list_pluck( get_posts( [ 'post_type' => HelpContent::GUIDE, 'post_status' => [ 'publish', 'draft', 'pending', 'private' ], 'numberposts' => -1 ] ), 'post_name' );
		$have_q = array_map( static fn( $p ) => md5( $p->post_title ), get_posts( [ 'post_type' => HelpContent::FAQ, 'post_status' => [ 'publish', 'draft', 'pending', 'private' ], 'numberposts' => -1 ] ) );
		foreach ( $json['guides'] as $g ) {
			if ( ! in_array( $g['key'], $have_g, true ) ) {
				$seeded = array_diff( $seeded, [ 'g:' . $g['key'] ] );
			}
		}
		foreach ( $json['faq'] as $q ) {
			if ( ! in_array( md5( $q['q'] ), $have_q, true ) ) {
				$seeded = array_diff( $seeded, [ 'q:' . md5( $q['q'] ) ] );
			}
		}
		update_option( HelpContent::SEEDED, array_values( $seeded ), false );
		$n = HelpContent::sync();
		/* translators: %d: number of texts */
		self::back( $n ? sprintf( __( '%d standaardteksten teruggezet.', 'online-basketball-coach' ), $n ) : __( 'Er ontbrak niets.', 'online-basketball-coach' ) );
	}
}
