<?php
namespace OBC\Admin;

use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\Db;

defined( 'ABSPATH' ) || exit;

/**
 * wp-admin: Online Basketball Coach → instellingen (app-pagina, zelf aanmelden, AI-herkenning) en werkruimtes.
 */
final class SettingsAdmin {

	/** The yearly price from the settings form: text in euros (or dollars) to cents; cents stay cents. */
	public static function price_in( $v ): int {
		if ( is_int( $v ) ) {
			return max( 100, $v );
		}
		$t = preg_replace( '/[^0-9,.]/', '', (string) $v );
		// "1.234,56" and "1,234.56": the last separator is the decimal one when two digits or fewer follow it.
		if ( preg_match( '/^(.*)[.,](\d{1,2})$/', $t, $m ) ) {
			$t = preg_replace( '/[.,]/', '', $m[1] ) . '.' . $m[2];
		} else {
			$t = preg_replace( '/[.,]/', '', $t );
		}
		return max( 100, (int) round( (float) $t * 100 ) );
	}

	public static function init(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_init', [ self::class, 'settings' ] );
		add_action( 'admin_post_obc_create_workspace', [ self::class, 'create_workspace' ] );
		add_action( 'admin_post_obc_exempt', [ self::class, 'exempt' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( OBC_FILE ), [ self::class, 'links' ] );
	}

	public static function links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=obc' ) ) . '">' . esc_html__( 'Instellingen', 'online-basketball-coach' ) . '</a>' );
		return $links;
	}

	public static function menu(): void {
		add_menu_page( obc_brand(), 'Basketball Coach', 'obc_platform_admin', 'obc', [ self::class, 'page' ], 'dashicons-awards', 58 );
	}

	public static function settings(): void {
		register_setting( 'obc', 'obc_app_page_id', [ 'type' => 'integer', 'sanitize_callback' => 'absint' ] );
		register_setting( 'obc', 'obc_allow_signup', [ 'type' => 'integer', 'sanitize_callback' => static fn( $v ) => $v ? 1 : 0, 'default' => 1 ] );
		register_setting( 'obc', 'obc_support_email', [ 'type' => 'string', 'sanitize_callback' => 'sanitize_email' ] );
		register_setting( 'obc', 'obc_brand', [ 'type' => 'string', 'sanitize_callback' => static fn( $v ) => mb_substr( sanitize_text_field( (string) $v ), 0, 80 ) ] );
		register_setting( 'obc', 'obc_billing_on', [ 'type' => 'integer', 'sanitize_callback' => static fn( $v ) => $v ? 1 : 0, 'default' => 0 ] );
		register_setting( 'obc', 'obc_mollie_key', [ 'type' => 'string', 'sanitize_callback' => static fn( $v ) => preg_replace( '/[^A-Za-z0-9_]/', '', (string) $v ) ] );
		// The form sends the price as text ("89,00", "89.00", "€ 89"); WordPress may run this twice (when the option is
		// new), the second time with the cents already worked out: an integer stays as it is.
		register_setting( 'obc', 'obc_price_cents', [ 'type' => 'integer', 'sanitize_callback' => [ self::class, 'price_in' ], 'default' => 4900 ] );
		register_setting( 'obc', 'obc_currency', [ 'type' => 'string', 'sanitize_callback' => static fn( $v ) => isset( \OBC\Domain\Billing\Subscription::CURRENCIES[ strtoupper( (string) $v ) ] ) ? strtoupper( (string) $v ) : 'EUR', 'default' => 'EUR' ] );
		register_setting( 'obc', 'obc_billing_desc', [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ] );
		register_setting( 'obc', 'obc_terms_url', [ 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ] );
		register_setting( 'obc', 'obc_privacy_url', [ 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ] );
		register_setting( 'obc', 'obc_log_months', [ 'type' => 'integer', 'sanitize_callback' => static fn( $v ) => max( 1, min( 84, (int) $v ) ), 'default' => 12 ] );
		register_setting( 'obc', 'obc_signup_page_id', [ 'type' => 'integer', 'sanitize_callback' => 'absint' ] );
		register_setting( 'obc', 'obc_anthropic_key', [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ] );
		register_setting( 'obc', 'obc_anthropic_model', [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ] );
	}

	public static function create_workspace(): void {
		if ( ! current_user_can( 'obc_platform_admin' ) ) {
			wp_die( esc_html__( 'Geen rechten.', 'online-basketball-coach' ) );
		}
		check_admin_referer( 'obc_create_workspace' );
		$name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$user  = $email ? get_user_by( 'email', $email ) : wp_get_current_user();
		$msg   = 'created';
		if ( ! $name || ! $user ) {
			$msg = 'invalid';
		} else {
			ClubService::create_club( $name, 'personal', (int) $user->ID );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=obc&obc_msg=' . $msg ) );
		exit;
	}

	/** Free access for one coach (or all current coaches), or take it away. */
	public static function exempt(): void {
		if ( ! current_user_can( 'obc_platform_admin' ) ) {
			wp_die( esc_html__( 'Geen rechten.', 'online-basketball-coach' ) );
		}
		check_admin_referer( 'obc_exempt' );
		$on = ! empty( $_POST['on'] );
		if ( ! empty( $_POST['all'] ) ) {
			global $wpdb;
			$central = ClubService::central_id( false );
			$users   = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT wp_user_id FROM ' . Db::table( 'club_memberships' ) . " WHERE club_id <> %d AND status = 'active'", $central ) ); // phpcs:ignore
			foreach ( $users as $u ) {
				\OBC\Domain\Billing\Subscription::set_exempt( (int) $u, true );
			}
		} else {
			\OBC\Domain\Billing\Subscription::set_exempt( absint( $_POST['user'] ?? 0 ), $on );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=obc&obc_msg=saved#obc-coaches' ) );
		exit;
	}

	public static function page(): void {
		global $wpdb;
		$central = ClubService::central_id();
		ClubService::ensure_central_member( get_current_user_id() );
		$clubs = $wpdb->get_results( 'SELECT c.*, (SELECT MIN(m.wp_user_id) FROM ' . Db::table( 'club_memberships' ) . " m WHERE m.club_id = c.id AND m.status = 'active') AS owner FROM " . Db::table( 'clubs' ) . ' c WHERE c.id <> ' . (int) $central . ' ORDER BY c.name', ARRAY_A ) ?: []; // phpcs:ignore
		$n_central = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'exercises' ) . ' WHERE club_id = %d', $central ) ); // phpcs:ignore
		$n_shared  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'exercises' ) . ' WHERE club_id <> %d AND shared = 1', $central ) ); // phpcs:ignore
		$n_private = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'exercises' ) . ' WHERE club_id <> %d AND shared = 0', $central ) ); // phpcs:ignore
		$msg   = sanitize_key( $_GET['obc_msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="wrap">
			<h1><?php echo esc_html( obc_brand() ); ?></h1>
			<?php if ( 'created' === $msg ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Coachomgeving aangemaakt.', 'online-basketball-coach' ); ?></p></div>
			<?php elseif ( 'invalid' === $msg ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Vul een naam in en een e-mailadres van een bestaand account.', 'online-basketball-coach' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Voor zelfstandige coaches: elke coach werkt in een eigen omgeving met opleidingsplan, vaardigheden, oefeningen, trainingen en playbooks. Clubcoaches verwijs je naar TC Portaal (tcportaal.nl). De app staat op de pagina met de shortcode [online_basketball_coach].', 'online-basketball-coach' ); ?>
				<a href="<?php echo esc_url( obc_app_url() ); ?>"><?php esc_html_e( 'App openen', 'online-basketball-coach' ); ?> →</a></p>

			<h2><?php esc_html_e( 'Centrale oefeningenbank', 'online-basketball-coach' ); ?></h2>
			<p><?php
				/* translators: 1: central, 2: shared, 3: private exercises */
				echo esc_html( sprintf( __( '%1$d oefeningen in de centrale bank (zichtbaar voor alle coaches) · %2$d gedeeld door coaches · %3$d niet gedeeld (alleen zichtbaar voor de coach en sitebeheerders).', 'online-basketball-coach' ), $n_central, $n_shared, $n_private ) );
			?></p>
			<p><a class="button button-primary" href="<?php echo esc_url( obc_app_url( [ 'club' => $central ] ) . '#/oefeningen' ); ?>"><?php esc_html_e( 'Centrale oefeningenbank beheren', 'online-basketball-coach' ); ?></a></p>
			<p class="description"><?php esc_html_e( 'In de app kies je bovenaan de werkruimte "Centrale oefeningenbank". Oefeningen die je daar maakt, ziet elke coach. Oefeningen van coaches zie je daar ook; met Kopiëren neem je er een op in de centrale bank.', 'online-basketball-coach' ); ?></p>

			<h2><?php esc_html_e( 'Instellingen', 'online-basketball-coach' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'obc' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="obc_app_page_id"><?php esc_html_e( 'App-pagina', 'online-basketball-coach' ); ?></label></th>
						<td><?php wp_dropdown_pages( [ 'name' => 'obc_app_page_id', 'id' => 'obc_app_page_id', 'selected' => (int) get_option( 'obc_app_page_id' ), 'show_option_none' => '—' ] ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Zelf aanmelden', 'online-basketball-coach' ); ?></th>
						<td><label><input type="checkbox" name="obc_allow_signup" value="1" <?php checked( (int) get_option( 'obc_allow_signup', 1 ) ); ?>> <?php esc_html_e( 'Ingelogde coaches zonder omgeving maken er zelf één aan.', 'online-basketball-coach' ); ?></label>
						<p class="description"><?php esc_html_e( 'Met een verplicht abonnement maken coaches hun account met het aanmeldformulier en betalen ze direct; de gewone WordPress-registratie staat dan dicht. Zonder abonnement zet je Instellingen → Algemeen → "Iedereen kan registreren" aan als coaches zelf een account moeten kunnen maken.', 'online-basketball-coach' ); ?></p></td></tr>
				</table>
				<h2 id="obc-billing"><?php esc_html_e( 'Betaald abonnement', 'online-basketball-coach' ); ?></h2>
				<p class="description" style="max-width:75ch"><?php esc_html_e( 'Coaches melden zich aan op de app-pagina en betalen direct via Mollie voor een jaar. Daarna verlengt Mollie elk jaar automatisch, tot de coach opzegt. Zonder betaald jaar is de eigen omgeving van een coach alleen-lezen. Sitebeheerders en coaches met gratis toegang betalen niet.', 'online-basketball-coach' ); ?></p>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Abonnement verplicht', 'online-basketball-coach' ); ?></th>
						<td><label><input type="checkbox" name="obc_billing_on" value="1" <?php checked( (int) get_option( 'obc_billing_on', 0 ) ); ?>> <?php esc_html_e( 'Coaches betalen per jaar om de app te gebruiken', 'online-basketball-coach' ); ?></label>
						<?php if ( get_option( 'obc_billing_on' ) && ! \OBC\Domain\Billing\Mollie::configured() ) : ?><p style="color:#b32d2e"><?php esc_html_e( 'Vul een Mollie API-sleutel in; zonder sleutel kan niemand betalen of zich aanmelden.', 'online-basketball-coach' ); ?></p><?php endif; ?></td></tr>
					<tr><th scope="row"><label for="obc_mollie_key"><?php esc_html_e( 'Mollie API-sleutel', 'online-basketball-coach' ); ?></label></th>
						<td><input type="password" class="regular-text" id="obc_mollie_key" name="obc_mollie_key" value="<?php echo esc_attr( (string) get_option( 'obc_mollie_key', '' ) ); ?>" autocomplete="off" placeholder="live_… of test_…">
						<p class="description"><?php esc_html_e( 'Mollie-dashboard → Ontwikkelaars → API-sleutels. Begin met de test_-sleutel; dan betaal je niet echt. Of zet OBC_MOLLIE_KEY in wp-config.php.', 'online-basketball-coach' ); ?>
						<?php if ( \OBC\Domain\Billing\Mollie::configured() && \OBC\Domain\Billing\Mollie::test_mode() ) : ?><br><strong><?php esc_html_e( 'Testmodus: er wordt niet echt betaald.', 'online-basketball-coach' ); ?></strong><?php endif; ?><br>
						<?php esc_html_e( 'Voor de automatische verlenging moeten in Mollie SEPA-incasso en (voor creditcard) terugkerende betalingen aan staan. Webhook (wordt automatisch meegegeven):', 'online-basketball-coach' ); ?> <code><?php echo esc_html( rest_url( 'obc/v1/mollie/webhook' ) ); ?></code></p></td></tr>
					<tr><th scope="row"><label for="obc_price_cents"><?php esc_html_e( 'Prijs per jaar', 'online-basketball-coach' ); ?></label></th>
						<td><select name="obc_currency" id="obc_currency" aria-label="<?php esc_attr_e( 'Valuta', 'online-basketball-coach' ); ?>"><?php foreach ( \OBC\Domain\Billing\Subscription::CURRENCIES as $code => $sym ) : ?><option value="<?php echo esc_attr( $code ); ?>" <?php selected( \OBC\Domain\Billing\Subscription::currency(), $code ); ?>><?php echo esc_html( $sym . ' ' . $code ); ?></option><?php endforeach; ?></select>
						<input type="text" inputmode="decimal" class="small-text" id="obc_price_cents" name="obc_price_cents" value="<?php echo esc_attr( number_format( (int) get_option( 'obc_price_cents', 4900 ) / 100, 2, ',', '' ) ); ?>"> <?php esc_html_e( 'inclusief btw', 'online-basketball-coach' ); ?>
						<?php if ( 'EUR' !== \OBC\Domain\Billing\Subscription::currency() ) : ?><p class="description" style="color:#996800"><?php esc_html_e( 'In dollars of ponden betalen coaches met creditcard of PayPal; iDEAL, Bancontact en SEPA-incasso werken alleen in euro’s. Zet in Mollie creditcard (met terugkerende betalingen) en PayPal aan voor deze valuta.', 'online-basketball-coach' ); ?></p><?php endif; ?>
						<p class="description"><?php esc_html_e( 'Een nieuwe prijs geldt voor nieuwe abonnementen; lopende abonnementen verlengen tegen hun oude prijs.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_billing_desc"><?php esc_html_e( 'Omschrijving', 'online-basketball-coach' ); ?></label></th>
						<td><input type="text" class="regular-text" id="obc_billing_desc" name="obc_billing_desc" value="<?php echo esc_attr( (string) get_option( 'obc_billing_desc', '' ) ); ?>" placeholder="<?php echo esc_attr__( 'Online Basketball Coach – jaarabonnement', 'online-basketball-coach' ); ?>"><p class="description"><?php esc_html_e( 'Staat op het bankafschrift en in de bevestigingsmail.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_terms_url"><?php esc_html_e( 'Algemene voorwaarden', 'online-basketball-coach' ); ?></label></th>
						<td><input type="url" class="regular-text" id="obc_terms_url" name="obc_terms_url" value="<?php echo esc_attr( (string) get_option( 'obc_terms_url', '' ) ); ?>" placeholder="https://"><p class="description"><?php esc_html_e( 'Met een link moet een nieuwe coach de voorwaarden accepteren bij het aanmelden.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_privacy_url"><?php esc_html_e( 'Privacyverklaring', 'online-basketball-coach' ); ?></label></th>
						<td><input type="url" class="regular-text" id="obc_privacy_url" name="obc_privacy_url" value="<?php echo esc_attr( (string) get_option( 'obc_privacy_url', '' ) ); ?>" placeholder="<?php echo esc_attr( \OBC\Domain\Billing\Subscription::privacy_url() ?: 'https://' ); ?>"><p class="description"><?php esc_html_e( 'Leeg = de privacypagina uit Instellingen → Privacy van WordPress.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_signup_page_id"><?php esc_html_e( 'Aanmeldpagina', 'online-basketball-coach' ); ?></label></th>
						<td><?php wp_dropdown_pages( [ 'name' => 'obc_signup_page_id', 'id' => 'obc_signup_page_id', 'selected' => (int) get_option( 'obc_signup_page_id' ), 'show_option_none' => __( '— Op de app-pagina zelf —', 'online-basketball-coach' ), 'option_none_value' => 0 ] ); ?>
						<p class="description"><?php echo wp_kses( __( 'Zet de shortcode <code>[obc_aanmelden]</code> op een eigen pagina (bijvoorbeeld met uitleg en prijs erboven) en kies die pagina hier. De app-pagina toont dan een knop Aanmelden naar die pagina. Opties: <code>title="…"</code>, <code>intro="…"</code>, <code>login="0"</code> (zonder link naar inloggen).', 'online-basketball-coach' ), [ 'code' => [] ] ); ?></p></td></tr>
				</table>
				<h2><?php esc_html_e( 'Overig', 'online-basketball-coach' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="obc_log_months"><?php esc_html_e( 'Logboek bewaren', 'online-basketball-coach' ); ?></label></th>
						<td><input type="number" min="1" max="84" class="small-text" id="obc_log_months" name="obc_log_months" value="<?php echo (int) get_option( 'obc_log_months', 12 ); ?>"> <?php esc_html_e( 'maanden', 'online-basketball-coach' ); ?><p class="description"><?php esc_html_e( 'Oudere regels uit het logboek van handelingen worden elke nacht verwijderd. Noem deze termijn in je privacyverklaring.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_brand"><?php esc_html_e( 'Naam in teksten', 'online-basketball-coach' ); ?></label></th>
						<td><input type="text" class="regular-text" id="obc_brand" name="obc_brand" maxlength="80" value="<?php echo esc_attr( (string) get_option( 'obc_brand', '' ) ); ?>" placeholder="<?php echo esc_attr( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ); ?>">
						<p class="description"><?php esc_html_e( 'Hoe de app, de e-mails, de help en het thema de dienst noemen. Leeg = het adres van deze site.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_support_email"><?php esc_html_e( 'E-mail voor vragen', 'online-basketball-coach' ); ?></label></th>
						<td><input type="email" class="regular-text" id="obc_support_email" name="obc_support_email" value="<?php echo esc_attr( (string) get_option( 'obc_support_email', '' ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Vragen die coaches via Help → Contact sturen, komen op dit adres binnen. Leeg = het beheerdersadres van de site.', 'online-basketball-coach' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=obc-help-screens' ) ); ?>"><?php esc_html_e( 'Handleidingen en schermteksten beheren', 'online-basketball-coach' ); ?></a></p></td></tr>
					<tr><th scope="row"><label for="obc_anthropic_key"><?php esc_html_e( 'Anthropic API-sleutel', 'online-basketball-coach' ); ?></label></th>
						<td><input type="password" class="regular-text" id="obc_anthropic_key" name="obc_anthropic_key" value="<?php echo esc_attr( (string) get_option( 'obc_anthropic_key', '' ) ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optioneel, aanbevolen: Claude leest pdf’s met oefeningen in elke opmaak en taal (ook gescand en met meerdere oefeningen per pdf) en zet tekeningen om naar bewerkbare diagrammen. Zonder sleutel worden alleen pdf’s met tekst en herkenbare koppen gelezen. Of zet OBC_ANTHROPIC_KEY in wp-config.php.', 'online-basketball-coach' ); ?></p></td></tr>
					<tr><th scope="row"><label for="obc_anthropic_model"><?php esc_html_e( 'Model', 'online-basketball-coach' ); ?></label></th>
						<td><input type="text" class="regular-text" id="obc_anthropic_model" name="obc_anthropic_model" value="<?php echo esc_attr( (string) get_option( 'obc_anthropic_model', '' ) ); ?>" placeholder="<?php echo esc_attr( \OBC\Domain\Plans\DiagramVision::DEFAULT_MODEL ); ?>"></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2 id="obc-coaches"><?php esc_html_e( 'Coaches', 'online-basketball-coach' ); ?></h2>
			<?php
			$billing = \OBC\Domain\Billing\Subscription::enabled();
			$sub_label = static function ( ?\WP_User $u ): string {
				if ( ! $u ) {
					return '—';
				}
				$st = \OBC\Domain\Billing\Subscription::state( (int) $u->ID );
				if ( $st['exempt'] ) {
					return user_can( $u, 'obc_platform_admin' ) ? __( 'Sitebeheerder', 'online-basketball-coach' ) : __( 'Gratis toegang', 'online-basketball-coach' );
				}
				$until = $st['paid_until'] ? wp_date( get_option( 'date_format' ), strtotime( $st['paid_until'] . ' 12:00' ) ) : '';
				$map   = [
					'active'   => $st['renews'] ? sprintf( __( 'Betaald, verlengt op %s', 'online-basketball-coach' ), $until ) : sprintf( __( 'Betaald tot %s', 'online-basketball-coach' ), $until ),
					'manual'   => sprintf( __( 'Betaald tot %s (geen automatische verlenging)', 'online-basketball-coach' ), $until ),
					'canceled' => sprintf( __( 'Opgezegd, loopt tot %s', 'online-basketball-coach' ), $until ),
					'past_due' => __( 'Verlenging mislukt', 'online-basketball-coach' ),
					'none'     => __( 'Geen abonnement', 'online-basketball-coach' ),
				];
				$txt = $map[ $st['status'] ] ?? $st['status'];
				return $st['active'] ? $txt : $txt . ' · ' . __( 'alleen-lezen', 'online-basketball-coach' );
			};
			?>
			<table class="widefat striped" style="max-width:1100px">
				<thead><tr><th><?php esc_html_e( 'Omgeving', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Coach', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Aangemaakt', 'online-basketball-coach' ); ?></th><th><?php esc_html_e( 'Abonnement', 'online-basketball-coach' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $clubs ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'Nog geen coaches.', 'online-basketball-coach' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $clubs as $c ) : $u = $c['owner'] ? get_userdata( (int) $c['owner'] ) : null; $ex = $u && ! empty( \OBC\Domain\Billing\Subscription::data( (int) $u->ID )['exempt'] ); ?>
					<tr><td><strong><?php echo esc_html( $c['name'] ); ?></strong></td><td><?php echo $u ? esc_html( $u->display_name . ' (' . $u->user_email . ')' ) : '—'; ?></td><td><?php echo esc_html( get_date_from_gmt( $c['created_at'], get_option( 'date_format' ) ) ); ?></td>
						<td><?php echo esc_html( $sub_label( $u ?: null ) ); ?></td>
						<td><?php if ( $u && ! user_can( $u, 'obc_platform_admin' ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
								<input type="hidden" name="action" value="obc_exempt"><input type="hidden" name="user" value="<?php echo (int) $u->ID; ?>"><input type="hidden" name="on" value="<?php echo $ex ? '' : '1'; ?>">
								<?php wp_nonce_field( 'obc_exempt' ); ?>
								<button class="button button-small"><?php echo $ex ? esc_html__( 'Gratis toegang intrekken', 'online-basketball-coach' ) : esc_html__( 'Gratis toegang geven', 'online-basketball-coach' ); ?></button>
							</form>
						<?php endif; ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $clubs ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px" onsubmit="return confirm('<?php echo esc_js( __( 'Alle huidige coaches gratis toegang geven? Nieuwe coaches betalen gewoon.', 'online-basketball-coach' ) ); ?>')">
				<input type="hidden" name="action" value="obc_exempt"><input type="hidden" name="all" value="1">
				<?php wp_nonce_field( 'obc_exempt' ); ?>
				<button class="button"><?php esc_html_e( 'Alle huidige coaches gratis toegang geven', 'online-basketball-coach' ); ?></button>
				<span class="description"><?php esc_html_e( 'Handig voordat je het abonnement verplicht maakt, zodat bestaande coaches niet ineens alleen-lezen zijn.', 'online-basketball-coach' ); ?></span>
			</form>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Omgeving aanmaken voor een coach', 'online-basketball-coach' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="obc_create_workspace">
				<?php wp_nonce_field( 'obc_create_workspace' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="obc-ws-name"><?php esc_html_e( 'Naam', 'online-basketball-coach' ); ?></label></th><td><input id="obc-ws-name" name="name" class="regular-text" required></td></tr>
					<tr><th scope="row"><label for="obc-ws-email"><?php esc_html_e( 'Coach (e-mail)', 'online-basketball-coach' ); ?></label></th><td><input id="obc-ws-email" name="email" type="email" class="regular-text" placeholder="<?php esc_attr_e( 'Leeg = jij', 'online-basketball-coach' ); ?>"><p class="description"><?php esc_html_e( 'Een bestaand WordPress-account. Elke coach heeft één omgeving.', 'online-basketball-coach' ); ?></p></td></tr>
				</table>
				<?php submit_button( __( 'Aanmaken', 'online-basketball-coach' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}
}
