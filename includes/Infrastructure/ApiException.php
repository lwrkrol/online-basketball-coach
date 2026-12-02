<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Domain error that maps onto the API error structure {code, message, details, request_id}.
 */
final class ApiException extends \RuntimeException {

	public function __construct(
		public readonly string $error_code,
		string $message,
		public readonly int $status = 400,
		public readonly array $details = []
	) {
		parent::__construct( $message );
	}

	public static function forbidden(): self {
		return new self( 'forbidden', __( 'Je hebt geen rechten voor deze handeling.', 'online-basketball-coach' ), 403 );
	}

	public static function not_found(): self {
		return new self( 'not_found', __( 'Niet gevonden.', 'online-basketball-coach' ), 404 );
	}

	public static function conflict( string $code, string $message, array $details = [] ): self {
		return new self( $code, $message, 409, $details );
	}

	public static function invalid( string $code, string $message, array $details = [] ): self {
		return new self( $code, $message, 422, $details );
	}
}
