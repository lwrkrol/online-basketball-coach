<?php
namespace OBC\Domain\Plans;

use OBC\Domain\Core\ClubService;
use OBC\Infrastructure\ApiException;
use OBC\Infrastructure\Context;
use OBC\Infrastructure\Input;
use OBC\Infrastructure\Repositories\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Diagram templates: a drawn court (players, lines, cones) saved under a name, to start a new diagram from in an exercise
 * or a play step. A coach keeps his own; templates the site administrator saves in the central workspace are offered to
 * every coach. The underlay picture is not part of a template.
 */
final class DiagramTemplates {

	public const MAX = 200;

	public function __construct( private Context $ctx ) {}

	private function central(): int {
		return ClubService::central_id( false );
	}

	private function present( array $r, bool $mine ): array {
		$d = json_decode( (string) $r['diagram'], true );
		$u = $r['created_by'] ? get_userdata( (int) $r['created_by'] ) : null;
		return [
			'id'      => (int) $r['id'],
			'title'   => $r['title'],
			'diagram' => is_array( $d ) ? $d : [],
			'mine'    => $mine,
			'central' => ! $mine || (int) $this->ctx->club === $this->central(),
			'by'      => $u ? $u->display_name : null,
		];
	}

	/** GET diagram-templates: own templates first, then those for all coaches. */
	public function list(): array {
		$own     = array_map( fn( $r ) => $this->present( $r, true ), $this->ctx->repo( 'diagram_templates' )->all( [], [ 'orderby' => 'title' ] ) );
		$central = $this->central();
		$shared  = $central && $central !== (int) $this->ctx->club ? array_map( fn( $r ) => $this->present( $r, false ), Repository::for( 'diagram_templates', $central )->all( [], [ 'orderby' => 'title' ] ) ) : [];
		return [ 'items' => array_merge( $own, $shared ), 'can_edit' => $this->may_edit() ];
	}

	private function may_edit(): bool {
		return $this->ctx->can( 'document.write' ) || ExerciseService::site_admin( $this->ctx );
	}

	/** POST diagram-templates {title, diagram}. */
	public function create( array $in ): array {
		if ( ! $this->may_edit() ) {
			throw ApiException::forbidden();
		}
		$title = Input::required( Input::str( $in, 'title', 120 ), 'title' );
		$d     = ExerciseService::diagram( is_array( $in['diagram'] ?? null ) ? $in['diagram'] : [] );
		unset( $d['underlay'] );
		$d['caption'] = '';
		if ( ! $d['objects'] ) {
			throw ApiException::invalid( 'empty', __( 'Het veld is nog leeg. Teken eerst iets.', 'online-basketball-coach' ) );
		}
		$repo = $this->ctx->repo( 'diagram_templates' );
		if ( $repo->count() >= self::MAX ) {
			/* translators: %d: maximum */
			throw ApiException::conflict( 'too_many', sprintf( __( 'Je hebt al %d sjablonen. Verwijder er eerst een paar.', 'online-basketball-coach' ), self::MAX ) );
		}
		$id = $repo->insert( [ 'title' => $title, 'diagram' => wp_json_encode( $d ), 'created_by' => $this->ctx->user ?: null ] );
		return $this->list() + [ 'item_id' => $id, 'notice' => sprintf( __( 'Sjabloon "%s" opgeslagen.', 'online-basketball-coach' ), $title ) ];
	}

	/** PATCH diagram-templates/{id} {title}. */
	public function rename( int $id, array $in ): array {
		if ( ! $this->may_edit() ) {
			throw ApiException::forbidden();
		}
		$this->ctx->repo( 'diagram_templates' )->get( $id );
		$this->ctx->repo( 'diagram_templates' )->update( $id, [ 'title' => Input::required( Input::str( $in, 'title', 120 ), 'title' ) ] );
		return $this->list();
	}

	public function delete( int $id ): array {
		if ( ! $this->may_edit() ) {
			throw ApiException::forbidden();
		}
		$this->ctx->repo( 'diagram_templates' )->get( $id );
		$this->ctx->repo( 'diagram_templates' )->delete( $id );
		return $this->list();
	}
}
