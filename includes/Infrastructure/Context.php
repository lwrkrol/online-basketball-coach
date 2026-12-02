<?php
namespace OBC\Infrastructure;

use OBC\Infrastructure\Authorization\Policy;
use OBC\Infrastructure\Repositories\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * The acting user within one club. Every domain service receives this; there is no unscoped access.
 */
final class Context {

	public function __construct(
		public readonly int $user,
		public readonly int $club,
		public readonly bool $system = false
	) {}

	/** Background jobs (daily reminders): all rights within one club, no user. Never built from a request. */
	public static function system( int $club ): self {
		return new self( 0, $club, true );
	}

	public function can( string $cap ): bool {
		return $this->system || Policy::can( $this->user, $this->club, $cap );
	}

	public function need( string $cap ): void {
		if ( ! $this->can( $cap ) ) {
			throw ApiException::forbidden();
		}
	}

	public function repo( string $table ): Repository {
		return Repository::for( $table, $this->club );
	}

	/** Null = all teams; array = explicitly assigned team IDs (trainer role). */
	public function team_scope(): ?array {
		if ( $this->system ) {
			return null;
		}
		return Policy::team_scope( $this->user, $this->club );
	}
}
