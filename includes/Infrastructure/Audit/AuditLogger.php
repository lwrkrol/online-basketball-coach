<?php
namespace OBC\Infrastructure\Audit;

use OBC\Infrastructure\Db;
use OBC\Infrastructure\RequestContext;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only audit trail (F-008). Metadata must hold IDs and states only — no free text or full personal data.
 */
final class AuditLogger {

	public static function log( ?int $club_id, string $action, string $target_type, ?int $target_id = null, array $meta = [] ): void {
		global $wpdb;
		$wpdb->insert(
			Db::table( 'audit_events' ),
			[
				'club_id'     => $club_id,
				'actor_id'    => get_current_user_id(),
				'action'      => $action,
				'target_type' => $target_type,
				'target_id'   => $target_id,
				'metadata'    => $meta ? wp_json_encode( $meta ) : null,
				'request_id'  => RequestContext::id(),
				'ip_hash'     => self::ip_hash(),
				'created_at'  => Db::now(),
			]
		);
	}

	private static function ip_hash(): ?string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return $ip ? hash( 'sha256', wp_salt( 'auth' ) . $ip ) : null;
	}
}
