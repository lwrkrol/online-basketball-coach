<?php
namespace OBC\Infrastructure;

defined( 'ABSPATH' ) || exit;

final class RequestContext {

	private static ?string $id = null;

	public static function id(): string {
		return self::$id ??= wp_generate_uuid4();
	}
}
