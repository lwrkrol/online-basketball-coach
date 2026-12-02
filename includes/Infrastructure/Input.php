<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Server-side input sanitizing and validation helpers.
 */
final class Input {

	public static function str( array $in, string $key, int $max = 190 ): string {
		$v = isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? sanitize_text_field( (string) $in[ $key ] ) : '';
		return mb_substr( $v, 0, $max );
	}

	public static function text( array $in, string $key, int $max = 2000 ): string {
		$v = isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? sanitize_textarea_field( (string) $in[ $key ] ) : '';
		return mb_substr( $v, 0, $max );
	}

	public static function int( array $in, string $key ): int {
		return isset( $in[ $key ] ) && is_numeric( $in[ $key ] ) ? (int) $in[ $key ] : 0;
	}

	public static function nullable_int( array $in, string $key ): ?int {
		if ( ! array_key_exists( $key, $in ) || null === $in[ $key ] || '' === $in[ $key ] ) {
			return null;
		}
		return is_numeric( $in[ $key ] ) ? (int) $in[ $key ] : null;
	}

	public static function date( array $in, string $key ): ?string {
		$v = self::str( $in, $key, 10 );
		if ( '' === $v ) {
			return null;
		}
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $v );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $v ) {
			/* translators: %s: field name */
			throw ApiException::invalid( 'invalid_date', sprintf( __( 'Ongeldige datum voor %s.', 'online-basketball-coach' ), $key ), [ 'field' => $key ] );
		}
		return $v;
	}

	public static function enum( array $in, string $key, array $allowed, ?string $default = null ): ?string {
		$v = self::str( $in, $key, 40 );
		if ( '' === $v ) {
			return $default;
		}
		if ( ! in_array( $v, $allowed, true ) ) {
			/* translators: %s: field name */
			throw ApiException::invalid( 'invalid_value', sprintf( __( 'Ongeldige waarde voor %s.', 'online-basketball-coach' ), $key ), [ 'field' => $key, 'allowed' => $allowed ] );
		}
		return $v;
	}

	public static function required( string $value, string $field ): string {
		if ( '' === $value ) {
			/* translators: %s: field name */
			throw ApiException::invalid( 'required', sprintf( __( 'Veld "%s" is verplicht.', 'online-basketball-coach' ), $field ), [ 'field' => $field ] );
		}
		return $value;
	}

	public static function paging( array $q ): array {
		return [
			'page'     => max( 1, self::int( $q, 'page' ) ),
			'per_page' => min( 1000, max( 1, self::int( $q, 'per_page' ) ?: 25 ) ),
		];
	}
}
