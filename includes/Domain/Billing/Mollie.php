<?php
namespace OBC\Domain\Billing;

use OBC\Infrastructure\ApiException;

defined( 'ABSPATH' ) || exit;

/** Minimal client for the Mollie API v2 (payments, customers, mandates, subscriptions). No SDK. */
final class Mollie {

	private const BASE = 'https://api.mollie.com/v2';

	public static function key(): string {
		return defined( 'OBC_MOLLIE_KEY' ) ? (string) OBC_MOLLIE_KEY : trim( (string) get_option( 'obc_mollie_key', '' ) );
	}

	public static function configured(): bool {
		return (bool) preg_match( '/^(live|test)_[A-Za-z0-9]{20,}$/', self::key() );
	}

	public static function test_mode(): bool {
		return 0 === strpos( self::key(), 'test_' );
	}

	/** @return array decoded JSON; throws ApiException on errors. */
	public static function request( string $method, string $path, ?array $body = null ): array {
		if ( ! self::configured() ) {
			throw ApiException::conflict( 'mollie_not_configured', __( 'Betalen is nog niet ingesteld. Neem contact op met de beheerder van de site.', 'online-basketball-coach' ) );
		}
		$args = [
			'method'  => $method,
			'timeout' => 20,
			'headers' => [ 'Authorization' => 'Bearer ' . self::key(), 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
		];
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $res ) ) {
			error_log( '[online-basketball-coach] Mollie ' . $method . ' ' . $path . ': ' . $res->get_error_message() ); // phpcs:ignore
			throw ApiException::conflict( 'mollie_unreachable', __( 'De betaalprovider is even niet bereikbaar. Probeer het over een paar minuten opnieuw.', 'online-basketball-coach' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 204 === $code ) {
			return [];
		}
		if ( $code >= 400 ) {
			error_log( '[online-basketball-coach] Mollie ' . $method . ' ' . $path . ' ' . $code . ': ' . wp_remote_retrieve_body( $res ) ); // phpcs:ignore
			throw ApiException::conflict( 'mollie_error', __( 'De betaling kon niet worden gestart. Probeer het later opnieuw of neem contact op met de beheerder.', 'online-basketball-coach' ), [ 'status' => $code ] );
		}
		return is_array( $data ) ? $data : [];
	}

	public static function amount( int $cents, ?string $currency = null ): array {
		return [ 'currency' => $currency ?: Subscription::currency(), 'value' => number_format( $cents / 100, 2, '.', '' ) ];
	}
}
