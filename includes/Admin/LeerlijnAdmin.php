<?php
namespace OBC\Admin;

use OBC\Domain\Leerlijn\Classifier;
use OBC\Domain\Leerlijn\Dataset;
use OBC\Domain\Leerlijn\Leerlijn;

defined( 'ABSPATH' ) || exit;

/**
 * Basketball Coach → Leerlijn (site administrator): the published version, the classification of exercises and a
 * link to Leerlijn beheren in the app, where the leerlijn is edited and published.
 */
final class LeerlijnAdmin {

	private const CAP = 'obc_platform_admin';

	public static function init(): void {
		add_action( 'admin_menu', static fn() => add_submenu_page( 'obc', __( 'Leerlijn', 'online-basketball-coach' ), __( 'Leerlijn', 'online-basketball-coach' ), self::CAP, 'obc-leerlijn', [ self::class, 'page' ] ), 15 );
		foreach ( [ 'refresh' ] as $a ) {
			add_action( 'admin_post_obc_lrn_' . $a, [ self::class, $a ] );
		}
	}

	private static function back( array $args = [] ): void {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=obc-leerlijn' ) ) );
		exit;
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Je hebt geen rechten voor deze handeling.', 'online-basketball-coach' ), 403 );
		}
		check_admin_referer( 'obc_lrn_' . $action );
	}

	public static function refresh(): void {
		self::guard( 'refresh' );
		$n = Classifier::refresh_all();
		self::back( [ 'msg' => 'refreshed', 'n' => $n ] );
	}

	private static function button( string $action, string $label, array $fields = [], string $class = 'button', bool $disabled = false, string $confirm = '' ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 6px 0 0" <?php echo $confirm ? 'onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : ''; ?>>
			<input type="hidden" name="action" value="obc_lrn_<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( 'obc_lrn_' . $action ); ?>
			<?php foreach ( $fields as $k => $v ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( (string) $v ); ?>">
			<?php endforeach; ?>
			<button type="submit" class="<?php echo esc_attr( $class ); ?>" <?php disabled( $disabled ); ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	private static function counts_table( array $c ): void {
		?>
		<table class="widefat striped" style="max-width:720px">
			<thead><tr><th><?php esc_html_e( 'Leeftijd', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Leerdoelen', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Vaardigheden (intern)', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Spelprincipes (intern)', 'online-basketball-coach' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( Dataset::AGES as $a ) : $r = $c['per_age'][ $a ] ?? []; ?>
				<tr><td><strong><?php echo esc_html( $a ); ?></strong></td><td><?php echo (int) ( $r['goals'] ?? 0 ); ?></td><td><?php echo (int) ( $r['skills'] ?? 0 ); ?></td><td><?php echo (int) ( $r['principles'] ?? 0 ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php
			/* translators: 1-5: counts */
			echo esc_html( sprintf( __( '%1$d thema\'s, %2$d leerdoelen, %3$d vaardigheden, %4$d spelprincipes, %5$d overkoepelende principes.', 'online-basketball-coach' ), $c['themes'] ?? 0, $c['goals'] ?? 0, $c['skills'] ?? 0, $c['principles'] ?? 0, $c['cross'] ?? 0 ) );
			?>
		</p>
		<?php
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$cur  = Leerlijn::current();
		$msg  = sanitize_key( $_GET['msg'] ?? '' ); // phpcs:ignore
		$st   = Classifier::stats();
		$fmt  = static fn( $d ) => $d ? wp_date( get_option( 'date_format' ) . ' H:i', strtotime( $d . ' UTC' ) ) : '–';
		$page = (int) get_option( 'obc_app_page_id' );
		$beheer = $page ? get_permalink( $page ) . '#/leerlijnbeheer' : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Leerlijn', 'online-basketball-coach' ); ?></h1>
			<p style="max-width:760px"><?php esc_html_e( 'De leerlijn bepaalt wat coaches onder Leerlijn zien: thema\'s, leerdoelen en per leeftijd de fase (A aanleren, T toepassen, V verbeteren). Je past hem aan en publiceert hem in de app onder Leerlijn beheren; daar zet je ook een eerdere versie terug. Bestaande trainingen en plannen veranderen niet.', 'online-basketball-coach' ); ?></p>
			<?php if ( ! \OBC\Domain\Plans\ContentI18n::nbb() ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Deze site is niet Nederlandstalig: coaches zien de leerlijn hier niet.', 'online-basketball-coach' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $beheer ) : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( $beheer ); ?>"><?php esc_html_e( 'Leerlijn beheren openen', 'online-basketball-coach' ); ?></a></p>
			<?php endif; ?>
			<?php if ( 'refreshed' === $msg ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Voorstellen opnieuw berekend; %d oefeningen gewijzigd.', 'online-basketball-coach' ), (int) ( $_GET['n'] ?? 0 ) ) ); // phpcs:ignore ?></p></div>
			<?php endif; ?>
				<h2><?php esc_html_e( 'Gepubliceerde versie', 'online-basketball-coach' ); ?></h2>
				<?php if ( $cur ) : ?>
					<p><strong><?php echo esc_html( $cur['label'] ); ?></strong> · <?php echo esc_html( sprintf( /* translators: %s: date */ __( 'gepubliceerd op %s', 'online-basketball-coach' ), $fmt( $cur['published_at'] ) ) ); ?></p>
					<?php self::counts_table( Dataset::counts( $cur['data'] ) ); ?>
				<?php else : ?>
					<p><?php esc_html_e( 'Nog geen leerlijn gepubliceerd.', 'online-basketball-coach' ); ?></p>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Oefeningen', 'online-basketball-coach' ); ?></h2>
				<p style="max-width:760px"><?php esc_html_e( 'Een oefening verschijnt bij een leerdoel als ze een vaardigheid van dat leerdoel traint en geschikt is voor de leeftijd. De plugin stelt dat voor op basis van de gekoppelde vaardigheden en leeftijdscategorieën; coaches zien dat voorstel direct. Een auteur past het aan in de oefening (Leerlijn); dan blijft die keuze staan.', 'online-basketball-coach' ); ?></p>
				<ul style="list-style:disc;margin-left:20px">
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d met een automatisch voorstel', 'online-basketball-coach' ), $st['auto'] ) ); ?></li>
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d handmatig ingedeeld', 'online-basketball-coach' ), $st['manual'] ) ); ?></li>
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d nog niet ingedeeld (geen passende vaardigheid of leeftijd)', 'online-basketball-coach' ), $st['none'] ) ); ?></li>
				</ul>
				<p><?php echo self::button( 'refresh', __( 'Voorstellen opnieuw berekenen', 'online-basketball-coach' ) ); // phpcs:ignore ?></p>

		</div>
		<?php
	}
}
