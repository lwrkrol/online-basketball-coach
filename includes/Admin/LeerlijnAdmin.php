<?php
namespace OBC\Admin;

use OBC\Domain\Leerlijn\Classifier;
use OBC\Domain\Leerlijn\Dataset;
use OBC\Domain\Leerlijn\Leerlijn;

defined( 'ABSPATH' ) || exit;

/**
 * Basketball Coach → Leerlijn (site administrator): import a new version of the workbook, check the preview,
 * publish it, or put an older version back. Also the state of the classification of exercises.
 */
final class LeerlijnAdmin {

	private const CAP = 'obc_platform_admin';

	public static function init(): void {
		add_action( 'admin_menu', static fn() => add_submenu_page( 'obc', __( 'Leerlijn', 'online-basketball-coach' ), __( 'Leerlijn', 'online-basketball-coach' ), self::CAP, 'obc-leerlijn', [ self::class, 'page' ] ), 15 );
		foreach ( [ 'upload', 'publish', 'delete', 'refresh' ] as $a ) {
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

	public static function upload(): void {
		self::guard( 'upload' );
		$f = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $f || ! empty( $f['error'] ) || ! is_uploaded_file( $f['tmp_name'] ) || ! preg_match( '/\.xlsx$/i', (string) $f['name'] ) ) {
			self::back( [ 'msg' => 'nofile' ] );
		}
		try {
			$id = Leerlijn::stage( $f['tmp_name'], (string) $f['name'], get_current_user_id() );
		} catch ( \Throwable $e ) {
			set_transient( 'obc_lrn_err_' . get_current_user_id(), $e->getMessage(), 120 );
			self::back( [ 'msg' => 'error' ] );
		}
		self::back( [ 'v' => $id ] );
	}

	public static function publish(): void {
		self::guard( 'publish' );
		$id = (int) ( $_POST['id'] ?? 0 ); // phpcs:ignore
		try {
			Leerlijn::publish( $id );
		} catch ( \Throwable $e ) {
			set_transient( 'obc_lrn_err_' . get_current_user_id(), $e->getMessage(), 120 );
			self::back( [ 'v' => $id, 'msg' => 'error' ] );
		}
		self::back( [ 'msg' => 'published' ] );
	}

	public static function delete(): void {
		self::guard( 'delete' );
		Leerlijn::delete_draft( (int) ( $_POST['id'] ?? 0 ) ); // phpcs:ignore
		self::back( [ 'msg' => 'deleted' ] );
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
		$vid  = (int) ( $_GET['v'] ?? 0 ); // phpcs:ignore
		$view = $vid ? Leerlijn::version( $vid ) : null;
		$msg  = sanitize_key( $_GET['msg'] ?? '' ); // phpcs:ignore
		$err  = get_transient( 'obc_lrn_err_' . get_current_user_id() );
		delete_transient( 'obc_lrn_err_' . get_current_user_id() );
		$st   = Classifier::stats();
		$fmt  = static fn( $d ) => $d ? wp_date( get_option( 'date_format' ) . ' H:i', strtotime( $d . ' UTC' ) ) : '–';
		$labels = [ 'draft' => __( 'Concept', 'online-basketball-coach' ), 'published' => __( 'Gepubliceerd', 'online-basketball-coach' ), 'archived' => __( 'Vorige versie', 'online-basketball-coach' ) ];
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Leerlijn', 'online-basketball-coach' ); ?></h1>
			<p style="max-width:760px"><?php esc_html_e( 'De leerlijn bepaalt wat coaches onder Leerlijn zien: thema\'s, leerdoelen en per leeftijd de fase (A aanleren, T toepassen, V verbeteren). Je importeert een nieuwe versie van het Excel-bestand, controleert de voorvertoning en publiceert hem in één keer. Een eerdere versie zet je terug met één klik. Bestaande trainingen en plannen veranderen niet.', 'online-basketball-coach' ); ?></p>
			<?php if ( ! \OBC\Domain\Plans\ContentI18n::nbb() ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Deze site is niet Nederlandstalig: coaches zien de leerlijn hier niet.', 'online-basketball-coach' ); ?></p></div>
			<?php endif; ?>
			<?php if ( 'published' === $msg ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'De versie is gepubliceerd en de voorstellen voor oefeningen zijn bijgewerkt.', 'online-basketball-coach' ); ?></p></div>
			<?php elseif ( 'refreshed' === $msg ) : ?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Voorstellen opnieuw berekend; %d oefeningen gewijzigd.', 'online-basketball-coach' ), (int) ( $_GET['n'] ?? 0 ) ) ); // phpcs:ignore ?></p></div>
			<?php elseif ( 'nofile' === $msg ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Kies een Excel-bestand (.xlsx).', 'online-basketball-coach' ); ?></p></div>
			<?php elseif ( 'deleted' === $msg ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Concept verwijderd.', 'online-basketball-coach' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $err ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( (string) $err ); ?></p></div>
			<?php endif; ?>

			<?php if ( $view ) : $rep = $view['report']; ?>
				<h2><?php echo esc_html( sprintf( /* translators: %s: label */ __( 'Voorvertoning: %s', 'online-basketball-coach' ), $view['label'] ) ); ?></h2>
				<p><?php echo esc_html( $view['filename'] . ' · ' . $labels[ $view['status'] ] . ' · sha256 ' . substr( $view['sha256'], 0, 12 ) ); ?></p>
				<?php if ( ! empty( $rep['errors'] ) ) : ?>
					<div class="notice notice-error inline"><p><strong><?php esc_html_e( 'Fouten: deze versie kan niet worden gepubliceerd.', 'online-basketball-coach' ); ?></strong></p><ul style="list-style:disc;margin-left:20px">
					<?php foreach ( $rep['errors'] as $e ) : ?><li><?php echo esc_html( $e ); ?></li><?php endforeach; ?>
					</ul></div>
				<?php else : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'Geen fouten gevonden: werkbladen, codes, verwijzingen en fasen kloppen, en de brede en lange tabellen zijn gelijk.', 'online-basketball-coach' ); ?></p></div>
				<?php endif; ?>
				<?php if ( ! empty( $rep['warnings'] ) ) : ?>
					<div class="notice notice-warning inline"><ul style="list-style:disc;margin-left:20px"><?php foreach ( $rep['warnings'] as $w ) : ?><li><?php echo esc_html( $w ); ?></li><?php endforeach; ?></ul></div>
				<?php endif; ?>
				<?php self::counts_table( (array) ( $rep['counts'] ?? [] ) ); ?>
				<?php if ( ! empty( $rep['diff'] ) ) : ?>
					<h3><?php esc_html_e( 'Wat verandert ten opzichte van de gepubliceerde versie', 'online-basketball-coach' ); ?></h3>
					<?php
					$names = [ 'goals' => __( 'Leerdoelen', 'online-basketball-coach' ), 'skills' => __( 'Vaardigheden', 'online-basketball-coach' ), 'principles' => __( 'Spelprincipes', 'online-basketball-coach' ) ];
					foreach ( $rep['diff'] as $set => $dd ) :
						?>
						<p><strong><?php echo esc_html( $names[ $set ] ?? $set ); ?>:</strong> <?php echo (int) $dd['count']; ?> <?php esc_html_e( 'wijzigingen', 'online-basketball-coach' ); ?></p>
						<?php if ( $dd['list'] ) : ?>
							<table class="widefat striped" style="max-width:760px;margin-bottom:12px"><tbody>
							<?php foreach ( array_slice( $dd['list'], 0, 40 ) as $ch ) : ?>
								<tr><td style="width:80px"><code><?php echo esc_html( $ch['code'] ); ?></code></td><td><?php echo esc_html( $ch['name'] ); ?></td><td>
								<?php
								if ( 'phase' === $ch['what'] ) {
									echo esc_html( $ch['age'] . ': ' . ( $ch['old'] ?? '–' ) . ' → ' . ( $ch['new'] ?? '–' ) );
								} elseif ( 'new' === $ch['what'] ) {
									esc_html_e( 'nieuw', 'online-basketball-coach' );
								} elseif ( 'gone' === $ch['what'] ) {
									esc_html_e( 'vervalt', 'online-basketball-coach' );
								} else {
									echo esc_html( sprintf( /* translators: %s: old name */ __( 'was: %s', 'online-basketball-coach' ), $ch['old'] ) );
								}
								?>
								</td></tr>
							<?php endforeach; ?>
							</tbody></table>
						<?php endif; ?>
					<?php endforeach; ?>
				<?php endif; ?>
				<p>
					<?php if ( 'published' !== $view['status'] ) : ?>
						<?php echo self::button( 'publish', 'archived' === $view['status'] ? __( 'Deze versie terugzetten', 'online-basketball-coach' ) : __( 'Publiceren', 'online-basketball-coach' ), [ 'id' => $view['id'] ], 'button button-primary', ! empty( $rep['errors'] ), __( 'Coaches zien deze versie direct. Doorgaan?', 'online-basketball-coach' ) ); // phpcs:ignore ?>
					<?php endif; ?>
					<?php if ( 'draft' === $view['status'] ) : ?>
						<?php echo self::button( 'delete', __( 'Concept verwijderen', 'online-basketball-coach' ), [ 'id' => $view['id'] ], 'button' ); // phpcs:ignore ?>
					<?php endif; ?>
					<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=obc-leerlijn' ) ); ?>"><?php esc_html_e( 'Terug naar het overzicht', 'online-basketball-coach' ); ?></a>
				</p>
			<?php else : ?>
				<h2><?php esc_html_e( 'Gepubliceerde versie', 'online-basketball-coach' ); ?></h2>
				<?php if ( $cur ) : ?>
					<p><strong><?php echo esc_html( $cur['label'] ); ?></strong> · <?php echo esc_html( sprintf( /* translators: %s: date */ __( 'gepubliceerd op %s', 'online-basketball-coach' ), $fmt( $cur['published_at'] ) ) ); ?></p>
					<?php self::counts_table( Dataset::counts( $cur['data'] ) ); ?>
				<?php else : ?>
					<p><?php esc_html_e( 'Nog geen leerlijn gepubliceerd.', 'online-basketball-coach' ); ?></p>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Oefeningen', 'online-basketball-coach' ); ?></h2>
				<p style="max-width:760px"><?php esc_html_e( 'Een oefening verschijnt bij een leerdoel als ze een vaardigheid van dat leerdoel traint en geschikt is voor de leeftijd. De plugin stelt dat voor op basis van de gekoppelde vaardigheden en leeftijdscategorieën; coaches zien dat voorstel direct. Een auteur past het aan in de oefening (Leerlijn); dan blijft zijn keuze staan.', 'online-basketball-coach' ); ?></p>
				<ul style="list-style:disc;margin-left:20px">
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d met een automatisch voorstel', 'online-basketball-coach' ), $st['auto'] ) ); ?></li>
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d handmatig ingedeeld', 'online-basketball-coach' ), $st['manual'] ) ); ?></li>
					<li><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d nog niet ingedeeld (geen passende vaardigheid of leeftijd)', 'online-basketball-coach' ), $st['none'] ) ); ?></li>
				</ul>
				<p><?php echo self::button( 'refresh', __( 'Voorstellen opnieuw berekenen', 'online-basketball-coach' ) ); // phpcs:ignore ?></p>

				<h2><?php esc_html_e( 'Nieuwe versie importeren', 'online-basketball-coach' ); ?></h2>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="obc_lrn_upload">
					<?php wp_nonce_field( 'obc_lrn_upload' ); ?>
					<input type="file" name="file" accept=".xlsx" required>
					<button type="submit" class="button"><?php esc_html_e( 'Controleren', 'online-basketball-coach' ); ?></button>
					<p class="description"><?php esc_html_e( 'Excel-bestand met de werkbladen Themas, Leerdoelen, Vaardigheden, Spelprincipes, Skill_age, Goal_age, Principle_age, Leeftijden en Overkoepelend. Er wordt nog niets gepubliceerd.', 'online-basketball-coach' ); ?></p>
				</form>

				<h2><?php esc_html_e( 'Versies', 'online-basketball-coach' ); ?></h2>
				<table class="widefat striped" style="max-width:900px">
					<thead><tr><th><?php esc_html_e( 'Versie', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Bestand', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Status', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Geïmporteerd', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Gepubliceerd', 'online-basketball-coach' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php foreach ( Leerlijn::versions() as $v ) : ?>
						<tr>
							<td><?php echo esc_html( $v['label'] ); ?></td>
							<td><?php echo esc_html( $v['filename'] ); ?></td>
							<td><?php echo esc_html( $labels[ $v['status'] ] ?? $v['status'] ); ?><?php echo ! empty( $v['report']['errors'] ) ? ' · <span style="color:#b32d2e">' . esc_html__( 'fouten', 'online-basketball-coach' ) . '</span>' : ''; ?></td>
							<td><?php echo esc_html( $fmt( $v['created_at'] ) ); ?></td>
							<td><?php echo esc_html( $fmt( $v['published_at'] ) ); ?></td>
							<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=obc-leerlijn&v=' . $v['id'] ) ); ?>"><?php echo 'archived' === $v['status'] ? esc_html__( 'Bekijken of terugzetten', 'online-basketball-coach' ) : esc_html__( 'Bekijken', 'online-basketball-coach' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
