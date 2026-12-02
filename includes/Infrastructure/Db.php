<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

final class Db {

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'obc_' . $name;
	}

	/** All timestamps are stored in UTC (N-12). */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static int $depth = 0;

	/**
	 * Run a multi-step mutation atomically (InnoDB). Nested calls use savepoints, because START TRANSACTION inside a
	 * transaction would silently commit the outer one. Filter obc_db_inside_transaction (true in the test suite) when
	 * the caller already holds a transaction.
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public static function transaction( callable $fn ) {
		global $wpdb;
		$outer = 0 === self::$depth && ! apply_filters( 'obc_db_inside_transaction', false );
		$point = 'obc_sp_' . self::$depth;
		$wpdb->query( $outer ? 'START TRANSACTION' : "SAVEPOINT {$point}" );
		++self::$depth;
		try {
			$result = $fn();
			--self::$depth;
			$wpdb->query( $outer ? 'COMMIT' : "RELEASE SAVEPOINT {$point}" );
			return $result;
		} catch ( \Throwable $e ) {
			--self::$depth;
			$wpdb->query( $outer ? 'ROLLBACK' : "ROLLBACK TO SAVEPOINT {$point}" );
			throw $e;
		}
	}
}
