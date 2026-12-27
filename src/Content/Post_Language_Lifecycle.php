<?php
/**
 * Post insertion language lifecycle.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use DomainException;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
use PressWOW\MultiLanguage\Content\Reference\Reference_Outcome;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use WP_Post;
use wpdb;

/**
 * Writes core post language columns after insertion without classic UI.
 */
final class Post_Language_Lifecycle implements Hookable {

	private Language_Mutation_Barrier $barrier;

	private bool $barrier_active = false;

	/**
	 * Nested explicit write scopes in call order.
	 *
	 * @var array<int, array{id: string, language: string, claimed: bool, post_id: int}>
	 */
	private array $write_scopes = array();

	/**
	 * Re-entrant wp_insert_post_data invocations between the first and last priority.
	 *
	 * @var array<int, array{scope_id: string|null}>
	 */
	private array $data_frames = array();

	/**
	 * Completed data invocations awaiting their matching core transition.
	 *
	 * @var array<int, array{scope_id: string|null}>
	 */
	private array $pending_transitions = array();

	/**
	 * Completed attachment data invocations awaiting add_attachment.
	 *
	 * @var array<int, array{scope_id: string|null}>
	 */
	private array $pending_attachments = array();

	private Reference_Resolution_Policy $references;

	public function __construct(
		private Content_Mode_Registry $types,
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private wpdb $wpdb,
		Language_Mutation_Barrier $barrier,
		private ?Post_Language_Reader $post_languages = null,
		private ?Scoped_Context $context = null,
		private ?Post_Translations $translations = null,
		?Reference_Resolution_Policy $references = null
	) {
		$this->barrier    = $barrier;
		$this->references = $references ?? new Reference_Resolution_Policy(
			array( $this->availability, 'canonical_code' ),
			array( $this->availability, 'is_registered_storage_readable' )
		);
	}

	public function register_hooks(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'begin_post_data' ), PHP_INT_MIN, 4 );
		add_filter( 'wp_insert_post_data', array( $this, 'finish_post_data' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_insert_attachment_data', array( $this, 'begin_post_data' ), PHP_INT_MIN, 4 );
		add_filter( 'wp_insert_attachment_data', array( $this, 'finish_attachment_data' ), PHP_INT_MAX, 4 );
		add_action( 'transition_post_status', array( $this, 'assign_during_transition' ), 0, 3 );
		add_action( 'add_attachment', array( $this, 'assign_attachment_after_insert' ), 10 );
		add_action( 'wp_after_insert_post', array( $this, 'assign_after_insert' ), 10, 4 );
	}

	/**
	 * Run one core insert/update with an explicit direct language.
	 *
	 * @template T
	 * @param callable(): T $operation Core post operation.
	 * @return T
	 */
	public function with_language( string $language, callable $operation ): mixed {
		if ( ! $this->barrier_active ) {
			return $this->barrier->run(
				function () use ( $language, $operation ): mixed {
					$this->barrier_active = true;
					try {
						return $this->with_language( $language, $operation );
					} finally {
						$this->barrier_active = false;
					}
				}
			);
		}
		$record = null;
		if ( 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
			$record = $this->languages->get( $language );
		}
		if ( null === $record || ! $this->availability->accepts_content_writes( $language ) ) {
			throw new DomainException( 'The requested post language is unavailable.' );
		}

		$scope_id             = wp_generate_uuid4();
		$this->write_scopes[] = array(
			'id'       => $scope_id,
			'language' => $language,
			'claimed'  => false,
			'post_id'  => 0,
		);

		try {
			$result = $operation();
			$scope  = $this->find_scope( $scope_id );
			if (
				is_int( $result )
				&& 0 < $result
				&& null !== $scope
				&& 0 === $scope['post_id']
			) {
				$post = get_post( $result );
				if (
					$post instanceof WP_Post
					&& false === wp_is_post_revision( $result )
					&& false === wp_is_post_autosave( $result )
					&& $this->types->is_linked_post_type( $post->post_type )
				) {
					$this->set_scope_post_id( $scope_id, $result );
					$this->write_language( $result, $language );
				}
			}
		} finally {
			$this->remove_scope( $scope_id );
		}

		return $result;
	}

	/** Claim the earliest data frame for the innermost unclaimed explicit scope. */
	public function begin_post_data(
		mixed $data,
		mixed $_postarr = array(),
		mixed $_unsanitized_postarr = array(),
		mixed $_update = false
	): mixed {
		unset( $_postarr, $_unsanitized_postarr, $_update );

		$scope_id = null;
		for ( $index = count( $this->write_scopes ) - 1; 0 <= $index; --$index ) {
			if ( ! $this->write_scopes[ $index ]['claimed'] ) {
				$this->write_scopes[ $index ]['claimed'] = true;
				$scope_id                                = $this->write_scopes[ $index ]['id'];
				break;
			}
		}
		$this->data_frames[] = array( 'scope_id' => $scope_id );

		return $data;
	}

	/** Close the matching re-entrant data frame without changing public post data. */
	public function finish_post_data(
		mixed $data,
		mixed $postarr = array(),
		mixed $_unsanitized_postarr = array(),
		mixed $_update = false
	): mixed {
		unset( $_unsanitized_postarr, $_update );

		$frame = array_pop( $this->data_frames );
		if ( is_array( $data ) && is_array( $postarr ) ) {
			$scope    = is_array( $frame ) && is_string( $frame['scope_id'] ) ? $this->find_scope( $frame['scope_id'] ) : null;
			$language = null === $scope ? null : $scope['language'];
			$data     = $this->enforce_post_parent( $data, $postarr, $language );
		}
		if ( is_array( $frame ) ) {
			$this->pending_transitions[] = $frame;
		}

		return $data;
	}

	/** Close an attachment data frame for the matching add_attachment action. */
	public function finish_attachment_data(
		mixed $data,
		mixed $postarr = array(),
		mixed $_unsanitized_postarr = array(),
		mixed $_update = false
	): mixed {
		unset( $_unsanitized_postarr );

		$frame = array_pop( $this->data_frames );
		if ( is_array( $data ) && is_array( $postarr ) ) {
			$scope    = is_array( $frame ) && is_string( $frame['scope_id'] ) ? $this->find_scope( $frame['scope_id'] ) : null;
			$language = null === $scope ? null : $scope['language'];
			$data     = $this->enforce_attachment_parent( $data, $postarr, $language );
		}
		if ( ! $_update && is_array( $frame ) ) {
			$this->pending_attachments[] = $frame;
		}

		return $data;
	}

	/**
	 * Persist the scoped language before save_post and wp_after_insert_post run.
	 */
	public function assign_during_transition( mixed $new_status, mixed $old_status = '', mixed $post = null ): void {
		unset( $new_status, $old_status );

		$frame                     = array_pop( $this->pending_transitions );
		$scope_id                  = is_array( $frame ) ? $frame['scope_id'] : null;
		$scope                     = is_string( $scope_id ) ? $this->find_scope( $scope_id ) : null;
		$this->pending_transitions = array_values(
			array_filter(
				$this->pending_transitions,
				static fn( array $pending ): bool => null !== $pending['scope_id']
			)
		);
		if (
			null === $scope
			|| ! $post instanceof WP_Post
			|| ! $this->types->is_linked_post_type( $post->post_type )
			|| false !== wp_is_post_revision( $post->ID )
			|| false !== wp_is_post_autosave( $post->ID )
		) {
			return;
		}

		$this->set_scope_post_id( $scope['id'], $post->ID );
		$this->write_language( $post->ID, $scope['language'] );
	}

	/**
	 * Assign a new attachment before attachment translation fan-out runs.
	 *
	 * WordPress returns from the attachment branch of wp_insert_post() after
	 * add_attachment, before the generic wp_after_insert_post action.
	 */
	public function assign_attachment_after_insert( mixed $attachment_id ): void {
		if ( ! is_numeric( $attachment_id ) ) {
			return;
		}
		$attachment_id = (int) $attachment_id;
		$post          = get_post( $attachment_id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}

		$frame                     = array_pop( $this->pending_attachments );
		$scope_id                  = is_array( $frame ) ? $frame['scope_id'] : null;
		$scope                     = is_string( $scope_id ) ? $this->find_scope( $scope_id ) : null;
		$this->pending_attachments = array_values(
			array_filter(
				$this->pending_attachments,
				static fn( array $pending ): bool => null !== $pending['scope_id']
			)
		);
		if ( null !== $scope && $this->types->is_linked_post_type( 'attachment' ) ) {
			$this->set_scope_post_id( $scope['id'], $attachment_id );
			$this->write_language( $attachment_id, $scope['language'] );
			return;
		}

		$this->assign_new_post_language( $attachment_id, $post );
	}

	/**
	 * Assign default/context language or inherit revision/autosave parent language.
	 */
	public function assign_after_insert( mixed $post_id, mixed $post = null, mixed $update = false, mixed $post_before = null ): void {
		unset( $post_before );
		if ( ! is_numeric( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}
		$post_id = (int) $post_id;
		$wpdb    = $this->wpdb;

		$parent_id = wp_is_post_revision( $post_id );
		if ( false === $parent_id ) {
			$parent_id = wp_is_post_autosave( $post_id );
		}

		if ( false !== $parent_id ) {
			$language = $wpdb->get_var(
				$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $parent_id )
			);
			if ( is_string( $language ) && 1 === preg_match( '/^[a-z]{2}$/D', $language ) ) {
				$this->write_if_null( $post_id, $language );
			}
			return;
		}

		if ( $update ) {
			return;
		}

		$this->assign_new_post_language( $post_id, $post );
	}

	/**
	 * Remove a hierarchical post parent that cannot belong to the post's target-language tree.
	 *
	 * @param array<string, mixed> $data              Prepared post data.
	 * @param array<string, mixed> $postarr           Sanitized post input.
	 * @param string|null          $explicit_language Explicit lifecycle scope, when present.
	 * @return array<string, mixed>
	 */
	private function enforce_post_parent( array $data, array $postarr, ?string $explicit_language = null ): array {
		if ( null === $this->post_languages || null === $this->context ) {
			return $data;
		}
		$post_type = (string) ( $data['post_type'] ?? '' );
		$parent_id = absint( $data['post_parent'] ?? 0 );
		if (
			0 === $parent_id
			|| ! $this->types->is_linked_post_type( $post_type )
			|| ! is_post_type_hierarchical( $post_type )
		) {
			return $data;
		}

		$parent = get_post( $parent_id );
		if ( ! $parent instanceof WP_Post || $post_type !== $parent->post_type ) {
			$data['post_parent'] = 0;

			return $data;
		}

		$resolution = $this->references->resolve(
			Reference_Kind::POST_PARENT,
			$this->target_parent_language( $postarr, $explicit_language ),
			new Reference_Candidate(
				$parent_id,
				$this->post_languages->language( $parent_id ),
				'trash' !== $parent->post_status
			),
			null,
			Reference_Failure_Mode::CLEAR
		);
		if ( Reference_Outcome::CLEARED === $resolution->outcome() ) {
			$data['post_parent'] = 0;
		}

		return $data;
	}

	/**
	 * Map a requested attachment parent to the attachment language or clear it.
	 *
	 * @param array<string, mixed> $data              Prepared attachment data.
	 * @param array<string, mixed> $postarr           Sanitized attachment input.
	 * @param string|null          $explicit_language Explicit lifecycle scope, when present.
	 * @return array<string, mixed>
	 */
	private function enforce_attachment_parent( array $data, array $postarr, ?string $explicit_language = null ): array {
		if ( null === $this->post_languages || null === $this->context || null === $this->translations ) {
			return $data;
		}
		$parent_id = absint( $data['post_parent'] ?? 0 );
		if ( 0 === $parent_id || ! $this->types->is_linked_post_type( 'attachment' ) ) {
			return $data;
		}

		$parent = get_post( $parent_id );
		if ( ! $parent instanceof WP_Post ) {
			$data['post_parent'] = 0;

			return $data;
		}

		$language = $this->target_parent_language( $postarr, $explicit_language );
		$mapped   = null;
		if ( $this->types->is_linked_post_type( $parent->post_type ) ) {
			$mapped = $this->translations->get_translation( $parent_id, $language );
		}
		$mapped_post         = null === $mapped ? null : get_post( $mapped );
		$resolution          = $this->references->resolve(
			Reference_Kind::ATTACHMENT_PARENT,
			$language,
			new Reference_Candidate( $parent_id, $this->post_languages->language( $parent_id ), 'trash' !== $parent->post_status ),
			$mapped_post instanceof WP_Post && $parent->post_type === $mapped_post->post_type
			? new Reference_Candidate( $mapped, $this->post_languages->language( $mapped ), 'trash' !== $mapped_post->post_status )
			: null,
			Reference_Failure_Mode::CLEAR
		);
		$data['post_parent'] = in_array( $resolution->outcome(), array( Reference_Outcome::ACCEPTED, Reference_Outcome::MAPPED ), true )
		? $resolution->object_id()
		: 0;

		return $data;
	}

	/** @param array<string, mixed> $postarr Sanitized post input. */
	private function target_parent_language( array $postarr, ?string $explicit_language ): string {
		if ( is_string( $explicit_language ) && '' !== $explicit_language ) {
			return $explicit_language;
		}
		$post_id = absint( $postarr['ID'] ?? 0 );
		if ( 0 < $post_id && null !== $this->post_languages ) {
			return $this->post_languages->language( $post_id );
		}
		if ( null !== $this->context ) {
			$current = $this->context->current();
			if ( ! $current->all_languages && is_string( $current->code ) ) {
				return $current->code;
			}
		}
		$default = $this->languages->default();

		return null === $default ? '' : $default->code;
	}

	/** Assign the filtered default language to one new linked object. */
	private function assign_new_post_language( int $post_id, WP_Post $post ): void {
		if ( ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return;
		}

		$default = $this->languages->default();
		if ( null === $default ) {
			return;
		}

		/**
		 * Filters the language assigned to a newly inserted post.
		 *
		 * @param string  $language Default candidate language.
		 * @param int     $post_id  New post ID.
		 * @param WP_Post $post     New post object.
		 */
		$language = (string) apply_filters( 'pwmlang_new_post_language', $default->code, $post_id, $post );
		$record   = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		if ( null === $record || ! $this->availability->accepts_content_writes( $language ) ) {
			$language = $default->code;
		}

		$this->write_if_null( $post_id, $language );
	}

	private function write_if_null( int $post_id, string $language ): void {
		if ( ! $this->barrier_active ) {
			$this->barrier->run(
				function () use ( $post_id, $language ): void {
					if ( $this->availability->accepts_content_writes( $language ) ) {
						$this->barrier_active = true;
						try {
							$this->write_if_null( $post_id, $language );
						} finally {
							$this->barrier_active = false;
						}
					}
				}
			);
			return;
		}

		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare(
			'UPDATE %i SET language = %s WHERE ID = %d AND language IS NULL',
			$wpdb->posts,
			$language,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$wpdb->query( $query );
		clean_post_cache( $post_id );
	}

	/**
	 * Write an explicit language and fail the scoped operation if persistence fails.
	 */
	private function write_language( int $post_id, string $language ): void {
		if ( ! $this->barrier_active ) {
			$this->barrier->run(
				function () use ( $post_id, $language ): void {
					if ( ! $this->availability->accepts_content_writes( $language ) ) {
						throw new RuntimeException( 'The post language became unavailable.' );
					}
					$this->barrier_active = true;
					try {
						$this->write_language( $post_id, $language );
					} finally {
						$this->barrier_active = false;
					}
				}
			);
			return;
		}

		$wpdb  = $this->wpdb;
		$query = $wpdb->prepare(
			'UPDATE %i SET language = %s WHERE ID = %d',
			$wpdb->posts,
			$language,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $wpdb->query( $query );
		if ( false === $result ) {
			throw new RuntimeException( 'The post language could not be persisted.' );
		}
		clean_post_cache( $post_id );
	}

	/**
	 * @return array{id: string, language: string, claimed: bool, post_id: int}|null
	 */
	private function find_scope( string $scope_id ): ?array {
		foreach ( $this->write_scopes as $scope ) {
			if ( $scope_id === $scope['id'] ) {
				return $scope;
			}
		}

		return null;
	}

	private function set_scope_post_id( string $scope_id, int $post_id ): void {
		foreach ( $this->write_scopes as $index => $scope ) {
			if ( $scope_id === $scope['id'] ) {
				$this->write_scopes[ $index ]['post_id'] = $post_id;
				return;
			}
		}
	}

	private function remove_scope( string $scope_id ): void {
		$this->write_scopes        = array_values(
			array_filter(
				$this->write_scopes,
				static fn( array $scope ): bool => $scope_id !== $scope['id']
			)
		);
		$this->data_frames         = array_values(
			array_filter(
				$this->data_frames,
				static fn( array $frame ): bool => $scope_id !== $frame['scope_id']
			)
		);
		$this->pending_transitions = array_values(
			array_filter(
				$this->pending_transitions,
				static fn( array $frame ): bool => $scope_id !== $frame['scope_id']
			)
		);
		$this->pending_attachments = array_values(
			array_filter(
				$this->pending_attachments,
				static fn( array $frame ): bool => $scope_id !== $frame['scope_id']
			)
		);
	}
}
