<?php
namespace OBC\Domain\Billing;

use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Paid yearly subscription per coach (WordPress user), paid with Mollie.
 *
 * - The first payment (sequenceType "first") is paid at once (iDEAL, card, …) and gives Mollie a mandate.
 * - When it is paid, the coach gets a year and Mollie starts a subscription of 12 months that charges the next year
 *   automatically on the day the year ends. The coach can cancel (the paid year stays) and resume.
 * - Without a paid year the coach's own workspace is read-only; a new coach first pays, then creates his workspace.
 * - Site administrators and coaches with free access (set in wp-admin) never pay.
 * State lives in user meta obc_sub; payments in obc_payments (last 50). Mollie's webhook and the return page both
 * fetch the payment from Mollie before anything changes.
 */
final class Subscription {

	private const META     = 'obc_sub';
	private const PAYMENTS = 'obc_payments';
	public const GRACE     = 14;

	public static function init(): void {
		add_action( 'obc_daily', [ self::class, 'daily' ] );
		if ( ! wp_next_scheduled( 'obc_daily' ) ) {
			wp_schedule_event( strtotime( 'tomorrow 04:17' ), 'daily', 'obc_daily' );
		}
		add_filter( 'obc_can', [ self::class, 'filter_can' ], 10, 5 );
		add_action( 'admin_post_nopriv_obc_signup', [ self::class, 'signup' ] );
		add_action( 'admin_post_obc_signup', [ self::class, 'signup' ] );
		// With a paid subscription, accounts are only made by the sign-up form (which goes straight to the payment):
		// WordPress's own registration (wp-login.php?action=register, also when posted to directly) is closed.
		add_filter( 'option_users_can_register', static fn( $v ) => self::enabled() ? 0 : $v );
	}

	/* ---------- settings ---------- */

	public static function enabled(): bool {
		return (bool) get_option( 'obc_billing_on', 0 );
	}

	public static function price_cents(): int {
		return max( 100, (int) get_option( 'obc_price_cents', 4900 ) );
	}

	public static function price_label(): string {
		return self::euro( self::price_cents() );
	}

	/** Currencies the yearly price can be in (Mollie supports them for credit card and PayPal). */
	public const CURRENCIES = [ 'EUR' => '€', 'USD' => '$', 'GBP' => '£' ];

	public static function currency(): string {
		$c = strtoupper( (string) get_option( 'obc_currency', 'EUR' ) );
		return isset( self::CURRENCIES[ $c ] ) ? $c : 'EUR';
	}

	/** Mollie's checkout in the language of the site. */
	private static function mollie_locale(): string {
		$l = determine_locale();
		$ok = [ 'en_US', 'en_GB', 'nl_NL', 'nl_BE', 'fr_FR', 'fr_BE', 'de_DE', 'de_AT', 'de_CH', 'es_ES', 'ca_ES', 'pt_PT', 'it_IT', 'nb_NO', 'sv_SE', 'fi_FI', 'da_DK', 'is_IS', 'hu_HU', 'pl_PL', 'lv_LV', 'lt_LT' ];
		return in_array( $l, $ok, true ) ? $l : ( 0 === strpos( $l, 'nl' ) ? 'nl_NL' : 'en_US' );
	}

	/** An amount in the site's currency (or the given one): "€ 89,00" in euros, "$89.00" in dollars. */
	public static function euro( int $cents, ?string $currency = null ): string {
		$c   = $currency && isset( self::CURRENCIES[ strtoupper( $currency ) ] ) ? strtoupper( $currency ) : self::currency();
		$sym = self::CURRENCIES[ $c ];
		$num = number_format_i18n( abs( $cents ) / 100, 2 );
		return ( $cents < 0 ? '-' : '' ) . ( 'EUR' === $c ? $sym . ' ' : $sym ) . $num;
	}

	public static function description(): string {
		return (string) get_option( 'obc_billing_desc', '' ) ?: __( 'Online Basketball Coach – jaarabonnement', 'online-basketball-coach' );
	}

	public static function privacy_url(): string {
		$u = esc_url_raw( (string) get_option( 'obc_privacy_url', '' ) );
		return $u ?: ( (int) get_option( 'wp_page_for_privacy_policy' ) && 'publish' === get_post_status( (int) get_option( 'wp_page_for_privacy_policy' ) ) ? (string) get_permalink( (int) get_option( 'wp_page_for_privacy_policy' ) ) : '' );
	}

	public static function terms_url(): string {
		return esc_url_raw( (string) get_option( 'obc_terms_url', '' ) );
	}

	/* ---------- state ---------- */

	public static function data( int $uid ): array {
		$d = get_user_meta( $uid, self::META, true );
		return ( is_array( $d ) ? $d : [] ) + [ 'status' => 'none', 'paid_until' => null, 'customer' => null, 'subscription' => null, 'since' => null, 'exempt' => false ];
	}

	private static function put( int $uid, array $patch ): array {
		$d = array_merge( self::data( $uid ), $patch );
		update_user_meta( $uid, self::META, $d );
		Policy::flush();
		return $d;
	}

	public static function exempt( int $uid ): bool {
		return Policy::is_platform_admin( $uid ) || ! empty( self::data( $uid )['exempt'] );
	}

	public static function set_exempt( int $uid, bool $on ): void {
		self::put( $uid, [ 'exempt' => $on ] );
	}

	/** Does this coach have to pay to work? */
	public static function required( int $uid ): bool {
		return self::enabled() && $uid > 0 && ! self::exempt( $uid );
	}

	private static function today(): string {
		return current_time( 'Y-m-d' );
	}

	/** Paid up (or a renewal being collected: a few days of grace while Mollie collects the direct debit). */
	public static function active( int $uid ): bool {
		if ( ! self::required( $uid ) ) {
			return true;
		}
		$d = self::data( $uid );
		if ( ! $d['paid_until'] ) {
			return false;
		}
		if ( $d['paid_until'] >= self::today() ) {
			return true;
		}
		return 'active' === $d['status'] && $d['subscription'] && gmdate( 'Y-m-d', strtotime( $d['paid_until'] . ' +' . self::GRACE . ' days' ) ) >= self::today();
	}

	/** The coach's own workspaces are read-only without a paid year (the central bank is never). */
	public static function locked( int $uid, int $club ): bool {
		return $club !== ClubService::central_id( false ) && self::required( $uid ) && ! self::active( $uid );
	}

	public static function filter_can( $allowed, $uid, $club, $cap, $role ) {
		if ( $allowed && ! in_array( $cap, [ 'team.read', 'audit.read' ], true ) && self::locked( (int) $uid, (int) $club ) ) {
			return false;
		}
		return $allowed;
	}

	/** For the app (GET /subscription and /me). */
	public static function state( int $uid ): array {
		$d = self::data( $uid );
		return [
			'required'    => self::required( $uid ),
			'enabled'     => self::enabled(),
			'exempt'      => self::exempt( $uid ),
			'active'      => self::active( $uid ),
			'status'      => $d['status'],
			'paid_until'  => $d['paid_until'],
			'renews'      => 'active' === $d['status'] && (bool) $d['subscription'],
			'since'       => $d['since'],
			'price'       => self::price_label(),
			'price_cents' => self::price_cents(),
			'description' => self::description(),
			'terms_url'   => self::terms_url(),
			'ready'       => Mollie::configured(),
			'test'        => Mollie::configured() && Mollie::test_mode(),
			'withdraw'    => ( $w = self::withdraw_info( $uid ) ) ? array_diff_key( $w, [ 'payment' => 1 ] ) : null,
			'cancel'      => 'active' === $d['status'] && self::active( $uid ) ? array_diff_key( self::cancel_plan( $uid ), [ 'payment' => 1 ] ) : null,
			'payments'    => array_map( static fn( $p ) => array_intersect_key( $p, array_flip( [ 'id', 'amount', 'currency', 'status', 'kind', 'created', 'paid_at', 'period' ] ) ), array_reverse( self::payments( $uid ) ) ),
		];
	}

	private static function payments( int $uid ): array {
		$p = get_user_meta( $uid, self::PAYMENTS, true );
		return is_array( $p ) ? $p : [];
	}

	private static function payment_put( int $uid, string $id, array $patch ): array {
		$list = self::payments( $uid );
		$i    = array_search( $id, array_column( $list, 'id' ), true );
		if ( false === $i ) {
			$list[] = array_merge( [ 'id' => $id, 'created' => current_time( 'mysql' ), 'currency' => self::currency() ], $patch );
		} else {
			$list[ $i ] = array_merge( $list[ $i ], $patch );
		}
		update_user_meta( $uid, self::PAYMENTS, array_slice( $list, -50 ) );
		return $list;
	}

	/* ---------- paying ---------- */

	private static function webhook_url(): string {
		return rest_url( \OBC\Api\V1\Router::NS . '/mollie/webhook' );
	}

	private static function return_url(): string {
		return obc_app_url() . '#/abonnement/terug';
	}

	private static function customer( int $uid ): string {
		$d = self::data( $uid );
		if ( $d['customer'] ) {
			return $d['customer'];
		}
		$u = get_userdata( $uid );
		$c = Mollie::request( 'POST', '/customers', [ 'name' => $u ? $u->display_name : 'Coach ' . $uid, 'email' => $u ? $u->user_email : null, 'metadata' => [ 'user_id' => $uid ] ] );
		self::put( $uid, [ 'customer' => $c['id'] ] );
		return $c['id'];
	}

	/** POST /subscription/pay: a first payment for a year; returns the Mollie checkout url. */
	public static function pay( int $uid ): array {
		if ( ! self::enabled() ) {
			throw ApiException::conflict( 'billing_off', __( 'Er is geen abonnement nodig.', 'online-basketball-coach' ) );
		}
		$key = 'obc_pay_rl_' . $uid;
		$n   = (int) get_transient( $key );
		if ( $n >= 10 ) {
			throw ApiException::conflict( 'too_many', __( 'Je hebt al een paar keer een betaling gestart. Probeer het over een uur opnieuw.', 'online-basketball-coach' ) );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		$cid = self::customer( $uid );
		$p   = Mollie::request(
			'POST',
			'/payments',
			[
				'amount'       => Mollie::amount( self::price_cents() ),
				'description'  => self::description(),
				'redirectUrl'  => self::return_url(),
				'webhookUrl'   => self::webhook_url(),
				'customerId'   => $cid,
				'sequenceType' => 'first',
				'locale'       => self::mollie_locale(),
				'metadata'     => [ 'user_id' => $uid, 'kind' => 'first' ],
			]
		);
		self::payment_put( $uid, $p['id'], [ 'amount' => self::price_cents(), 'status' => $p['status'] ?? 'open', 'kind' => 'first' ] );
		return [ 'checkout' => $p['_links']['checkout']['href'] ?? null, 'payment' => $p['id'] ];
	}

	/** Webhook (and the return page): fetch the payment from Mollie and act on its status. Idempotent. */
	public static function handle( string $id ): void {
		if ( ! preg_match( '/^tr_[A-Za-z0-9]+$/', $id ) ) {
			return;
		}
		$p   = Mollie::request( 'GET', '/payments/' . rawurlencode( $id ) );
		$uid = (int) ( $p['metadata']['user_id'] ?? 0 );
		if ( ! $uid && ! empty( $p['customerId'] ) ) {
			$users = get_users( [ 'meta_key' => self::META, 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => 2000 ] );
			foreach ( $users as $u ) {
				if ( ( self::data( (int) $u )['customer'] ?? '' ) === $p['customerId'] ) {
					$uid = (int) $u;
					break;
				}
			}
		}
		if ( ! $uid || ! get_userdata( $uid ) ) {
			return;
		}
		$kind  = ! empty( $p['subscriptionId'] ) || 'recurring' === ( $p['sequenceType'] ?? '' ) ? 'renewal' : 'first';
		$known = array_column( self::payments( $uid ), null, 'id' )[ $id ] ?? null;
		if ( $known && 'paid' === ( $known['status'] ?? '' ) ) {
			return; // already handled
		}
		$status = (string) ( $p['status'] ?? 'open' );
		$amount = (int) round( (float) ( $p['amount']['value'] ?? 0 ) * 100 );
		$cur    = strtoupper( (string) ( $p['amount']['currency'] ?? self::currency() ) );
		if ( 'paid' === $status ) {
			$d    = self::data( $uid );
			$base = 'renewal' === $kind
				? ( $d['paid_until'] ?: self::today() )
				: max( self::today(), (string) ( $d['paid_until'] ?: self::today() ) );
			$until = gmdate( 'Y-m-d', strtotime( $base . ' +1 year' ) );
			self::put( $uid, [ 'paid_until' => $until, 'status' => 'active', 'since' => $d['since'] ?: self::today() ] );
			self::payment_put( $uid, $id, [ 'amount' => $amount, 'currency' => $cur, 'status' => 'paid', 'kind' => $kind, 'paid_at' => current_time( 'mysql' ), 'period' => $base . '/' . $until ] );
			if ( 'first' === $kind ) {
				self::start_subscription( $uid, $until );
			}
			\OBC\Infrastructure\Audit\AuditLogger::log( null, 'subscription.paid', 'user', $uid, [ 'payment' => $id, 'until' => $until, 'kind' => $kind ] );
			self::mail_paid( $uid, $amount, $base, $until, $kind );
			return;
		}
		self::payment_put( $uid, $id, [ 'amount' => $amount, 'currency' => $cur, 'status' => $status, 'kind' => $kind ] );
		if ( 'renewal' === $kind && in_array( $status, [ 'failed', 'expired', 'canceled' ], true ) ) {
			self::put( $uid, [ 'status' => 'past_due' ] );
			self::mail_failed( $uid );
		}
	}

	/** After a paid first payment: Mollie charges the next year automatically from the end of this one. */
	private static function start_subscription( int $uid, string $start ): void {
		$d = self::data( $uid );
		try {
			if ( $d['subscription'] ) {
				try {
					Mollie::request( 'DELETE', '/customers/' . $d['customer'] . '/subscriptions/' . $d['subscription'] );
				} catch ( \Throwable $e ) {
					// already ended
				}
			}
			$s = Mollie::request(
				'POST',
				'/customers/' . $d['customer'] . '/subscriptions',
				[
					'amount'      => Mollie::amount( self::price_cents() ),
					'interval'    => '12 months',
					'startDate'   => $start,
					'description' => self::description() . ' (' . $uid . ')',
					'webhookUrl'  => self::webhook_url(),
					'metadata'    => [ 'user_id' => $uid ],
				]
			);
			self::put( $uid, [ 'subscription' => $s['id'] ?? null, 'status' => 'active' ] );
		} catch ( \Throwable $e ) {
			// No mandate (e.g. a method without one): the year is paid, renewal is by hand.
			self::put( $uid, [ 'subscription' => null, 'status' => 'manual' ] );
		}
	}

	/** POST /subscription/check: on return from Mollie, look at the open payments of this coach. */
	public static function check( int $uid ): array {
		foreach ( array_reverse( self::payments( $uid ) ) as $p ) {
			if ( in_array( $p['status'] ?? '', [ 'open', 'pending', 'authorized' ], true ) ) {
				try {
					self::handle( (string) $p['id'] );
				} catch ( ApiException $e ) {
					break;
				}
			}
		}
		return self::state( $uid );
	}

	/** First year: the paid year runs out. After that: one month's notice, the whole months after it are paid back. */
	public static function cancel_plan( int $uid ): array {
		$d     = self::data( $uid );
		$until = (string) $d['paid_until'];
		$today = self::today();
		if ( ! $until || $until <= $today ) {
			return [ 'end' => $until ?: $today, 'refund' => 0, 'months' => 0, 'payment' => null ];
		}
		$first_year = ! $d['since'] || gmdate( 'Y-m-d', strtotime( $d['since'] . ' +1 year' ) ) >= $until;
		if ( $first_year ) {
			return [ 'end' => $until, 'refund' => 0, 'months' => 0, 'payment' => null ];
		}
		$notice = gmdate( 'Y-m-d', strtotime( $today . ' +1 month' ) );
		$months = 0;
		$end    = $until;
		while ( gmdate( 'Y-m-d', strtotime( $end . ' -1 month' ) ) >= $notice && $months < 12 ) {
			$end = gmdate( 'Y-m-d', strtotime( $end . ' -1 month' ) );
			++$months;
		}
		$pay = self::last_paid( $uid );
		$amt = $pay ? (int) $pay['amount'] : self::price_cents();
		return [ 'end' => $end, 'refund' => $months ? (int) round( $amt * $months / 12 ) : 0, 'months' => $months, 'payment' => $pay['id'] ?? null ];
	}

	private static function last_paid( int $uid ): ?array {
		foreach ( array_reverse( self::payments( $uid ) ) as $p ) {
			if ( 'paid' === ( $p['status'] ?? '' ) ) {
				return $p;
			}
		}
		return null;
	}

	/** Pays money back through Mollie; a failure is recorded and mailed to the site so it can be done by hand. */
	private static function refund( int $uid, ?string $payment, int $cents, string $why ): bool {
		if ( ! $payment || $cents <= 0 ) {
			return true;
		}
		// A refund is in the currency of the payment it belongs to (payments from before the currency setting: euros).
		$cur = 'EUR';
		foreach ( self::payments( $uid ) as $p ) {
			if ( ( $p['id'] ?? '' ) === $payment ) {
				$cur = (string) ( $p['currency'] ?? 'EUR' );
			}
		}
		try {
			$r = Mollie::request( 'POST', '/payments/' . rawurlencode( $payment ) . '/refunds', [ 'amount' => Mollie::amount( $cents, $cur ), 'description' => $why ] );
			self::payment_put( $uid, (string) ( $r['id'] ?? 're_' . time() ), [ 'amount' => -$cents, 'currency' => $cur, 'status' => 'refunded', 'kind' => 'refund', 'paid_at' => current_time( 'mysql' ) ] );
			return true;
		} catch ( \Throwable $e ) {
			self::payment_put( $uid, 're_failed_' . time(), [ 'amount' => -$cents, 'status' => 'refund_pending', 'kind' => 'refund' ] );
			$u = get_userdata( $uid );
			wp_mail( (string) get_option( 'admin_email' ), '[' . obc_brand() . '] ' . __( 'Terugbetaling handmatig doen', 'online-basketball-coach' ), sprintf( __( "De terugbetaling van %1\$s aan %2\$s <%3\$s> (%4\$s) is niet gelukt via de API.\nBetaling: %5\$s\nDoe de terugbetaling in het Mollie-dashboard.\n\nFout: %6\$s", 'online-basketball-coach' ), self::euro( $cents ), $u ? $u->display_name : $uid, $u ? $u->user_email : '', $why, $payment, $e->getMessage() ) );
			return false;
		}
	}

	private static function stop_mollie( array $d ): void {
		if ( $d['subscription'] && $d['customer'] ) {
			try {
				Mollie::request( 'DELETE', '/customers/' . $d['customer'] . '/subscriptions/' . $d['subscription'] );
			} catch ( ApiException $e ) {
				if ( 'mollie_error' !== $e->error_code ) {
					throw $e;
				}
			}
		}
	}

	/** POST /subscription/cancel: no automatic renewal; see cancel_plan for when it ends and what is paid back. */
	public static function cancel( int $uid ): array {
		$d    = self::data( $uid );
		$plan = self::cancel_plan( $uid );
		self::stop_mollie( $d );
		self::put( $uid, [ 'subscription' => null, 'status' => 'canceled', 'paid_until' => $plan['end'] ?: $d['paid_until'] ] );
		$ok = self::refund( $uid, $plan['payment'], $plan['refund'], sprintf( __( 'Opzegging Online Basketball Coach: %d maanden terug', 'online-basketball-coach' ), $plan['months'] ) );
		\OBC\Infrastructure\Audit\AuditLogger::log( null, 'subscription.canceled', 'user', $uid, [ 'end' => $plan['end'], 'refund' => $plan['refund'] ] );
		$end    = self::date( (string) $plan['end'] );
		$refund = $plan['refund'] ? sprintf( __( 'Je krijgt %1$s terug voor %2$d maanden. Dat staat binnen een paar werkdagen op je rekening.', 'online-basketball-coach' ), self::euro( $plan['refund'] ), $plan['months'] ) . ( $ok ? '' : ' ' . __( 'We regelen de terugbetaling met de hand; je hoort van ons als het gedaan is.', 'online-basketball-coach' ) ) : '';
		self::mail( $uid, __( 'Je abonnement is opgezegd', 'online-basketball-coach' ), trim( sprintf( __( "Je hebt je abonnement op Online Basketball Coach opgezegd. Je kunt de app gewoon gebruiken tot %s; daarna kun je alles nog bekijken, maar niet meer wijzigen.\n\n%s\n\nBedenk je je? In Mijn account zet je de verlenging weer aan.", 'online-basketball-coach' ), $end, $refund ) ) );
		return self::state( $uid ) + [ 'notice' => trim( sprintf( __( 'Opgezegd. Je kunt de app gebruiken tot %s.', 'online-basketball-coach' ), $end ) . ' ' . $refund ) ];
	}

	/** Can this coach still withdraw (herroepen): within 14 days of the first paid year? */
	public static function withdraw_info( int $uid ): ?array {
		if ( ! self::enabled() || in_array( self::data( $uid )['status'], [ 'withdrawn', 'none' ], true ) ) {
			return null;
		}
		$first = null;
		foreach ( self::payments( $uid ) as $p ) {
			if ( 'paid' === ( $p['status'] ?? '' ) && 'first' === ( $p['kind'] ?? '' ) ) {
				$first = $p;
			}
		}
		if ( ! $first || empty( $first['paid_at'] ) ) {
			return null;
		}
		$paid  = substr( (string) $first['paid_at'], 0, 10 );
		$until = gmdate( 'Y-m-d', strtotime( $paid . ' +14 days' ) );
		if ( self::today() > $until ) {
			return null;
		}
		$days = max( 1, (int) floor( ( strtotime( self::today() ) - strtotime( $paid ) ) / DAY_IN_SECONDS ) + 1 );
		$amt  = (int) $first['amount'];
		$keep = min( $amt, (int) ceil( $amt * $days / 365 ) );
		return [ 'until' => $until, 'days' => $days, 'refund' => $amt - $keep, 'keep' => $keep, 'payment' => $first['id'] ];
	}

	/** POST /subscription/withdraw {confirm: true}: the legal withdrawal (herroeping) within 14 days. */
	public static function withdraw( int $uid, array $in ): array {
		$w = self::withdraw_info( $uid );
		if ( 'withdrawn' === self::data( $uid )['status'] ) {
			throw ApiException::conflict( 'withdrawn', __( 'Je abonnement is al herroepen.', 'online-basketball-coach' ) );
		}
		if ( ! $w ) {
			throw ApiException::conflict( 'withdraw_closed', __( 'De bedenktijd van 14 dagen is voorbij. Je kunt het abonnement wel opzeggen.', 'online-basketball-coach' ) );
		}
		if ( empty( $in['confirm'] ) ) {
			throw ApiException::invalid( 'confirm', __( 'Bevestig de herroeping.', 'online-basketball-coach' ) );
		}
		self::stop_mollie( self::data( $uid ) );
		self::put( $uid, [ 'subscription' => null, 'status' => 'withdrawn', 'paid_until' => gmdate( 'Y-m-d', strtotime( self::today() . ' -1 day' ) ) ] );
		$ok = self::refund( $uid, $w['payment'], $w['refund'], __( 'Herroeping Online Basketball Coach', 'online-basketball-coach' ) );
		\OBC\Infrastructure\Audit\AuditLogger::log( null, 'subscription.withdrawn', 'user', $uid, [ 'refund' => $w['refund'], 'days' => $w['days'] ] );
		$msg = sprintf( __( "Je hebt je abonnement op Online Basketball Coach herroepen op %1\$s.\n\nJe hebt de app %2\$d dagen kunnen gebruiken; daarvoor betaal je %3\$s. Je krijgt %4\$s terug op de rekening of kaart waarmee je betaalde, binnen 14 dagen.\n\nJe coachomgeving is nu alleen-lezen. Wil je alles laten verwijderen, verwijder dan je account in Mijn account.", 'online-basketball-coach' ), self::date( self::today() ), $w['days'], self::euro( $w['keep'] ), self::euro( $w['refund'] ) )
			. ( $ok ? '' : "\n\n" . __( 'We regelen de terugbetaling met de hand; je hoort van ons als het gedaan is.', 'online-basketball-coach' ) );
		self::mail( $uid, __( 'Bevestiging van je herroeping', 'online-basketball-coach' ), $msg );
		$u = get_userdata( $uid );
		wp_mail( (string) get_option( 'admin_email' ), '[' . obc_brand() . '] ' . __( 'Herroeping', 'online-basketball-coach' ), sprintf( __( '%1$s <%2$s> heeft het abonnement herroepen. Terug: %3$s%4$s.', 'online-basketball-coach' ), $u ? $u->display_name : $uid, $u ? $u->user_email : '', self::euro( $w['refund'] ), $ok ? '' : ' ' . __( '(NIET gelukt via de API: doe het in het Mollie-dashboard)', 'online-basketball-coach' ) ) );
		return self::state( $uid ) + [ 'notice' => sprintf( __( 'Je abonnement is herroepen. Je krijgt %s terug; de bevestiging staat in je e-mail.', 'online-basketball-coach' ), self::euro( $w['refund'] ) ) ];
	}

	/* ---------- daily: renewal reminders and log retention ---------- */

	public static function daily(): void {
		$soon = gmdate( 'Y-m-d', strtotime( self::today() . ' +30 days' ) );
		foreach ( get_users( [ 'meta_key' => self::META, 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => 5000 ] ) as $uid ) {
			$uid = (int) $uid;
			$d   = self::data( $uid );
			if ( 'active' !== $d['status'] || ! $d['subscription'] || ! $d['paid_until'] || $d['paid_until'] > $soon || $d['paid_until'] < self::today() || ( $d['reminded'] ?? '' ) === $d['paid_until'] ) {
				continue;
			}
			self::mail(
				$uid,
				__( 'Je abonnement wordt binnenkort verlengd', 'online-basketball-coach' ),
				sprintf( __( "Op %1\$s wordt je abonnement op Online Basketball Coach automatisch verlengd. We schrijven dan %2\$s af.\n\nWil je niet verlengen? Zeg dan vóór die datum op in de app onder Mijn account → Abonnement. Ook na de verlenging kun je altijd opzeggen met een maand opzegtermijn; de volle maanden daarna krijg je terug.", 'online-basketball-coach' ), self::date( $d['paid_until'] ), self::price_label() )
			);
			self::put( $uid, [ 'reminded' => $d['paid_until'] ] );
		}
		$months = max( 1, (int) get_option( 'obc_log_months', 12 ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . \OBC\Infrastructure\Db::table( 'audit_events' ) . ' WHERE created_at < %s LIMIT 5000', gmdate( 'Y-m-d H:i:s', strtotime( "-{$months} months" ) ) ) ); // phpcs:ignore
	}

	/** The account is deleted: stop the automatic renewal at Mollie, quietly. */
	public static function stop( int $uid ): void {
		$d = self::data( $uid );
		if ( $d['subscription'] && $d['customer'] && Mollie::configured() ) {
			try {
				Mollie::request( 'DELETE', '/customers/' . $d['customer'] . '/subscriptions/' . $d['subscription'] );
			} catch ( \Throwable $e ) {
				error_log( '[online-basketball-coach] stop subscription ' . $uid . ': ' . $e->getMessage() ); // phpcs:ignore
			}
		}
	}

	/** POST /subscription/resume: renewal on again (needs a valid mandate), or a new payment when the year is over. */
	public static function resume( int $uid ): array {
		$d = self::data( $uid );
		if ( ! $d['paid_until'] || $d['paid_until'] < self::today() || ! $d['customer'] ) {
			return self::pay( $uid );
		}
		$m     = Mollie::request( 'GET', '/customers/' . $d['customer'] . '/mandates' );
		$valid = array_filter( (array) ( $m['_embedded']['mandates'] ?? [] ), static fn( $x ) => 'valid' === ( $x['status'] ?? '' ) );
		if ( ! $valid ) {
			throw ApiException::conflict( 'no_mandate', __( 'Er is geen machtiging meer voor automatische verlenging. Je kunt opnieuw betalen zodra je jaar afloopt.', 'online-basketball-coach' ) );
		}
		self::start_subscription( $uid, (string) $d['paid_until'] );
		return self::state( $uid ) + [ 'notice' => sprintf( __( 'Je abonnement wordt op %s weer automatisch verlengd.', 'online-basketball-coach' ), self::date( (string) $d['paid_until'] ) ) ];
	}

	/* ---------- signing up (not logged in) ---------- */

	/** admin-post obc_signup: make the account, log in, and go to Mollie (or into the app when paying is off). */
	public static function signup(): void {
		$to   = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['back'] ?? '' ) ), obc_app_url() ); // phpcs:ignore
		$to   = remove_query_arg( [ 'obc_signup', 'n', 'e' ], $to );
		$back = static function ( string $err, array $keep = [] ) use ( $to ): void {
			wp_safe_redirect( add_query_arg( array_merge( [ 'obc_signup' => $err ], array_map( 'rawurlencode', $keep ) ), $to ) . '#aanmelden' );
			exit;
		};
		if ( is_user_logged_in() ) {
			wp_safe_redirect( obc_app_url() );
			exit;
		}
		if ( ! self::signup_open() ) {
			$back( 'closed' );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'obc_signup' ) ) { // phpcs:ignore
			$back( 'expired' );
		}
		$name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ); // phpcs:ignore
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ); // phpcs:ignore
		$pass  = (string) wp_unslash( $_POST['password'] ?? '' ); // phpcs:ignore
		$keep  = [ 'n' => $name, 'e' => $email ];
		if ( ! empty( $_POST['website'] ) ) { // phpcs:ignore honeypot
			$back( 'invalid', $keep );
		}
		$ip  = 'obc_signup_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
		$cnt = (int) get_transient( $ip );
		if ( $cnt >= 5 ) {
			$back( 'too_many', $keep );
		}
		set_transient( $ip, $cnt + 1, HOUR_IN_SECONDS );
		if ( '' === $name || ! is_email( $email ) ) {
			$back( 'invalid', $keep );
		}
		if ( mb_strlen( $pass ) < 10 ) {
			$back( 'weak', $keep );
		}
		if ( self::terms_url() && empty( $_POST['terms'] ) ) { // phpcs:ignore
			$back( 'terms', $keep );
		}
		if ( self::enabled() && empty( $_POST['start'] ) ) { // phpcs:ignore
			$back( 'start', $keep );
		}
		if ( email_exists( $email ) ) {
			$back( 'exists', $keep );
		}
		$login = sanitize_user( strtolower( strtok( $email, '@' ) ), true ) ?: 'coach';
		$base  = $login;
		for ( $i = 2; username_exists( $login ); $i++ ) {
			$login = $base . $i;
		}
		$uid = wp_insert_user( [ 'user_login' => $login, 'user_email' => $email, 'user_pass' => $pass, 'display_name' => $name, 'first_name' => strtok( $name, ' ' ), 'role' => get_option( 'default_role', 'subscriber' ) ] );
		if ( is_wp_error( $uid ) ) {
			$back( 'invalid', $keep );
		}
		update_user_meta( $uid, 'obc_signup_consent', [ 'at' => current_time( 'mysql' ), 'terms' => self::terms_url(), 'start_now' => self::enabled(), 'price' => self::enabled() ? self::price_cents() : 0 ] );
		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, true, is_ssl() );
		\OBC\Infrastructure\Audit\AuditLogger::log( null, 'user.signed_up', 'user', $uid, [] );
		if ( self::required( $uid ) ) {
			try {
				$r = self::pay( $uid );
				if ( $r['checkout'] ) {
					wp_redirect( $r['checkout'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- Mollie checkout
					exit;
				}
			} catch ( \Throwable $e ) {
				wp_safe_redirect( obc_app_url() . '#/abonnement' );
				exit;
			}
		}
		wp_safe_redirect( obc_app_url() );
		exit;
	}

	public static function signup_open(): bool {
		return self::enabled() ? Mollie::configured() : (bool) get_option( 'users_can_register' );
	}

	/* ---------- mail ---------- */

	private static function date( string $ymd ): string {
		return $ymd ? wp_date( 'j F Y', strtotime( $ymd . ' 12:00:00' ) ) : '';
	}

	private static function mail( int $uid, string $subject, string $body ): void {
		$u = get_userdata( $uid );
		if ( $u && is_email( $u->user_email ) ) {
			wp_mail( $u->user_email, '[' . obc_brand() . '] ' . $subject, sprintf( __( 'Hallo %s,', 'online-basketball-coach' ), $u->first_name ?: $u->display_name ) . "\n\n" . $body . "\n\n" . obc_app_url() );
		}
	}

	private static function mail_paid( int $uid, int $cents, string $from, string $until, string $kind ): void {
		$renews = 'active' === self::data( $uid )['status'] && self::data( $uid )['subscription'];
		self::mail(
			$uid,
			'renewal' === $kind ? __( 'Je abonnement is verlengd', 'online-basketball-coach' ) : __( 'Bedankt voor je betaling', 'online-basketball-coach' ),
			sprintf( __( "We hebben je betaling van %1\$s ontvangen voor %2\$s.\nJe abonnement loopt tot en met %3\$s.", 'online-basketball-coach' ), self::euro( $cents ), self::description(), self::date( gmdate( 'Y-m-d', strtotime( $until . ' -1 day' ) ) ) )
			. ( 'first' === $kind && self::enabled() ? "\n\n" . __( 'Je hebt gevraagd om direct te beginnen. Je kunt het abonnement binnen 14 dagen na deze bevestiging herroepen; je betaalt dan alleen voor de dagen dat je de app kon gebruiken.', 'online-basketball-coach' ) : '' )
			. ( self::terms_url() ? "\n" . sprintf( __( 'Algemene voorwaarden: %s', 'online-basketball-coach' ), self::terms_url() ) : '' )
			. "\n\n" . ( $renews ? sprintf( __( 'Op %s wordt het abonnement automatisch met een jaar verlengd. Opzeggen kan in de app onder Mijn account.', 'online-basketball-coach' ), self::date( $until ) ) : __( 'Je abonnement wordt niet automatisch verlengd.', 'online-basketball-coach' ) )
		);
	}

	private static function mail_failed( int $uid ): void {
		self::mail( $uid, __( 'Verlenging niet gelukt', 'online-basketball-coach' ), sprintf( __( "De automatische verlenging van je abonnement is niet gelukt. Je kunt de app nog %d dagen gewoon gebruiken.\n\nBetaal in de app onder Mijn account → Abonnement om door te gaan.", 'online-basketball-coach' ), self::GRACE ) );
	}

	/* ---------- REST ---------- */

	public static function webhook( \WP_REST_Request $r ): \WP_REST_Response {
		$id = sanitize_text_field( (string) $r->get_param( 'id' ) );
		try {
			self::handle( $id );
		} catch ( \Throwable $e ) {
			error_log( '[online-basketball-coach] webhook ' . $id . ': ' . $e->getMessage() ); // phpcs:ignore
			return new \WP_REST_Response( [ 'ok' => false ], 500 ); // Mollie retries
		}
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}
}
