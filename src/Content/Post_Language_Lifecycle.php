<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use DomainException;
use PressWOW\MultiLanguage\Content\Reference\Reference_Candidate;
use PressWOW\MultiLanguage\Content\Reference\Reference_Failure_Mode;
use PressWOW\MultiLanguage\Content\Reference\Reference_Kind;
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

final class Post_Language_Lifecycle implements Hookable {

	private bool $barrier_active = false;
	/** @var array<string, string> */
	private array $scope_languages = array();
	/** @var array<string, bool> */
	private array $scope_claimed = array();
	/** @var array<string, int> */
	private array $scope_posts = array();
	/** @var array<string, array<int, string|null>> */
	private array $queues = array();
	private Reference_Resolution_Policy $references;

	public function __construct( private Content_Mode_Registry $types, private Language_Catalog $languages, private Language_Availability $availability, private wpdb $wpdb, private Language_Mutation_Barrier $barrier, private ?Post_Language_Reader $post_languages = null, private ?Scoped_Context $context = null, private ?Post_Translations $translations = null, ?Reference_Resolution_Policy $references = null ) {
		$this->references = $references ?? new Reference_Resolution_Policy( array( $this->availability, 'canonical_code' ), array( $this->availability, 'is_registered_storage_readable' ) );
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
	 * @template T
	 * @param callable(): T $operation Core post operation.
	 * @return T
	 */
	public function with_language( string $language, callable $operation ): mixed {
		return $this->in_barrier(
			function () use ( $language, $operation ): mixed {
				if ( ! $this->is_writable_language( $language ) ) {
					throw new DomainException( 'The requested post language is unavailable.' );
				}
				$scope_id                           = wp_generate_uuid4();
				$this->scope_languages[ $scope_id ] = $language;
				$this->scope_claimed[ $scope_id ]   = false;
				$this->scope_posts[ $scope_id ]     = 0;
				try {
					$result = $operation();
					$post   = is_int( $result ) && 0 < $result && 0 === ( $this->scope_posts[ $scope_id ] ?? -1 ) ? get_post( $result ) : null;
					if ( $post instanceof WP_Post && $this->is_primary_linked_post( $post ) ) {
						$this->apply_scope( $scope_id, $post->ID );
					}
					return $result;
				} finally {
					unset( $this->scope_languages[ $scope_id ], $this->scope_claimed[ $scope_id ], $this->scope_posts[ $scope_id ] );
					foreach ( $this->queues as $name => $frames ) {
						$this->queues[ $name ] = array_values( array_filter( $frames, static fn( ?string $id ): bool => $scope_id !== $id ) );
					}
				}
			}
		);
	}

	public function begin_post_data( mixed $data, mixed $_postarr = array(), mixed $_unsanitized_postarr = array(), mixed $_update = false ): mixed {
		unset( $_postarr, $_unsanitized_postarr, $_update );
		$scope_id = array_find_key( array_reverse( $this->scope_claimed, true ), static fn( bool $claimed ): bool => ! $claimed );
		if ( null !== $scope_id ) {
			$this->scope_claimed[ $scope_id ] = true;
		}
		$this->queues['data'][] = $scope_id;
		return $data;
	}

	public function finish_post_data( mixed $data, mixed $postarr = array(), mixed $_unsanitized_postarr = array(), mixed $_update = false ): mixed {
		unset( $_unsanitized_postarr, $_update );
		return $this->finish_data( $data, $postarr, false, false );
	}

	public function finish_attachment_data( mixed $data, mixed $postarr = array(), mixed $_unsanitized_postarr = array(), mixed $_update = false ): mixed {
		unset( $_unsanitized_postarr );
		return $this->finish_data( $data, $postarr, true, (bool) $_update );
	}

	public function assign_during_transition( mixed $new_status, mixed $old_status = '', mixed $post = null ): void {
		unset( $new_status, $old_status );
		$scope_id = $this->pop_scope( 'transitions' );
		if ( null !== $scope_id && $post instanceof WP_Post && $this->is_primary_linked_post( $post ) ) {
			$this->apply_scope( $scope_id, $post->ID );
		}
	}

	public function assign_attachment_after_insert( mixed $attachment_id ): void {
		$post = is_numeric( $attachment_id ) ? get_post( (int) $attachment_id ) : null;
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}
		$scope_id = $this->pop_scope( 'attachments' );
		if ( null !== $scope_id && $this->types->is_linked_post_type( 'attachment' ) ) {
			$this->apply_scope( $scope_id, $post->ID );
		} else {
			$this->assign_new_post_language( $post->ID, $post );
		}
	}

	public function assign_after_insert( mixed $post_id, mixed $post = null, mixed $update = false, mixed $post_before = null ): void {
		unset( $post_before );
		if ( ! is_numeric( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}
		$post_id   = (int) $post_id;
		$revision  = wp_is_post_revision( $post_id );
		$parent_id = false !== $revision ? $revision : wp_is_post_autosave( $post_id );
		if ( false !== $parent_id ) {
			$parent_type = get_post_type( $parent_id );
			$language    = is_string( $parent_type ) && $this->types->is_linked_post_type( $parent_type ) ? ( $this->post_languages ?? new Post_Language_Reader( $this->wpdb ) )->language( $parent_id ) : '';
			if ( '' !== $language ) {
				$this->write_language( $post_id, $language, true );
			}
		} elseif ( ! $update ) {
			$this->assign_new_post_language( $post_id, $post );
		}
	}

	private function finish_data( mixed $data, mixed $postarr, bool $attachment, bool $update ): mixed {
		$has_frame = isset( $this->queues['data'] ) && array() !== $this->queues['data'];
		$scope_id  = $has_frame ? array_pop( $this->queues['data'] ) : null;
		if ( is_array( $data ) && is_array( $postarr ) ) {
			$data = $this->enforce_parent( $data, $postarr, null !== $scope_id ? ( $this->scope_languages[ $scope_id ] ?? null ) : null, $attachment );
		}
		if ( $has_frame && ( ! $attachment || ! $update ) ) {
			$this->queues[ $attachment ? 'attachments' : 'transitions' ][] = $scope_id;
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $data    Prepared post data.
	 * @param array<string, mixed> $postarr Sanitized post input.
	 * @return array<string, mixed>
	 */
	private function enforce_parent( array $data, array $postarr, ?string $explicit_language, bool $attachment ): array {
		$parent_id = absint( $data['post_parent'] ?? 0 );
		$post_type = $attachment ? 'attachment' : (string) ( $data['post_type'] ?? '' );
		if ( 0 === $parent_id || null === $this->post_languages || null === $this->context || ( $attachment && null === $this->translations ) || ! $this->types->is_linked_post_type( $post_type ) || ( ! $attachment && ! is_post_type_hierarchical( $post_type ) ) ) {
			return $data;
		}
		$parent = get_post( $parent_id );
		if ( ! $parent instanceof WP_Post || ( ! $attachment && $post_type !== $parent->post_type ) ) {
			$data['post_parent'] = 0;
			return $data;
		}

		$post_id  = absint( $postarr['ID'] ?? 0 );
		$current  = $this->context->current();
		$language = match ( true ) {
			is_string( $explicit_language ) && '' !== $explicit_language => $explicit_language,
			0 < $post_id                                                 => $this->post_languages->language( $post_id ),
			! $current->all_languages && is_string( $current->code )     => $current->code,
			default                                                      => $this->languages->default()->code ?? '',
		};
		$mapped_id   = $attachment && '' !== $language && null !== $this->translations && $this->types->is_linked_post_type( $parent->post_type ) ? $this->translations->get_translation( $parent_id, $language ) : null;
		$mapped_post = null !== $mapped_id ? get_post( $mapped_id ) : null;
		$mapped      = $mapped_post instanceof WP_Post && $parent->post_type === $mapped_post->post_type
		? new Reference_Candidate( $mapped_post->ID, $this->post_languages->language( $mapped_post->ID ), 'trash' !== $mapped_post->post_status )
		: null;

		$data['post_parent'] = $this->references->resolve( $attachment ? Reference_Kind::ATTACHMENT_PARENT : Reference_Kind::POST_PARENT, $language, new Reference_Candidate( $parent_id, $this->post_languages->language( $parent_id ), 'trash' !== $parent->post_status ), $mapped, Reference_Failure_Mode::CLEAR )->object_id;
		return $data;
	}

	private function assign_new_post_language( int $post_id, WP_Post $post ): void {
		$default = $this->languages->default();
		if ( null === $default || ! $this->types->is_linked_post_type( $post->post_type ) ) {
			return;
		}
		$language = (string) apply_filters( 'pwmlang_new_post_language', $default->code, $post_id, $post );
		$this->write_language( $post_id, $this->is_writable_language( $language ) ? $language : $default->code, true );
	}

	private function write_language( int $post_id, string $language, bool $only_if_null = false ): void {
		$this->in_barrier(
			function () use ( $post_id, $language, $only_if_null ): void {
				if ( ! $this->availability->accepts_content_writes( $language ) ) {
					if ( ! $only_if_null ) {
						throw new RuntimeException( 'The post language became unavailable.' );
					}
					return;
				}
				$wpdb   = $this->wpdb;
				$result = $only_if_null
					? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d AND language IS NULL', $wpdb->posts, $language, $post_id ) )
					: $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE ID = %d', $wpdb->posts, $language, $post_id ) );
				if ( false === $result && ! $only_if_null ) {
					throw new RuntimeException( 'The post language could not be persisted.' );
				}
				clean_post_cache( $post_id );
			}
		);
	}

	/**
	 * @template T
	 * @param callable(): T $operation Barrier-guarded operation.
	 * @return T
	 */
	private function in_barrier( callable $operation ): mixed {
		if ( $this->barrier_active ) {
			return $operation();
		}
		return $this->barrier->run(
			function () use ( $operation ): mixed {
				$this->barrier_active = true;
				try {
					return $operation();
				} finally {
					$this->barrier_active = false;
				}
			}
		);
	}

	private function apply_scope( string $scope_id, int $post_id ): void {
		$this->scope_posts[ $scope_id ] = $post_id;
		$this->write_language( $post_id, $this->scope_languages[ $scope_id ] );
	}

	private function pop_scope( string $queue ): ?string {
		$frames                 = $this->queues[ $queue ] ?? array();
		$scope_id               = array_pop( $frames );
		$this->queues[ $queue ] = array_values( array_filter( $frames, static fn( ?string $id ): bool => null !== $id ) );
		return null !== $scope_id && isset( $this->scope_languages[ $scope_id ] ) ? $scope_id : null;
	}

	private function is_writable_language( string $language ): bool {
		return 1 === preg_match( '/^[a-z]{2}$/D', $language ) && null !== $this->languages->get( $language ) && $this->availability->accepts_content_writes( $language );
	}

	private function is_primary_linked_post( WP_Post $post ): bool {
		return false === wp_is_post_revision( $post->ID ) && false === wp_is_post_autosave( $post->ID ) && $this->types->is_linked_post_type( $post->post_type );
	}
}
