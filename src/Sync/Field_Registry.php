<?php
/**
 * Explicit synchronization field registry.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use Closure;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Meta_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Meta_Adapter;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Publishes a stable allowlist and accepts only explicit integration entries.
 */
final class Field_Registry {

	private ?Closure $filter;

	private ?Closure $post_id_mapper;

	private ?Closure $term_id_mapper;

	private ?Closure $term_assignment_mapper;

	private ?Closure $taxonomy_is_linked;

	private Closure $post_type_supports;

	private Closure $post_type_is_hierarchical;

	private Closure $post_type_has_templates;

	private Closure $post_type_has_taxonomies;

	private Closure $taxonomy_is_hierarchical;

	/**
	 * Constructor.
	 *
	 * @param wpdb                 $wpdb                       WordPress database handle.
	 * @param Term_Identity_Reader $term_identities            Term taxonomy-to-term ID reader.
	 * @param callable|null        $filter                     Testable WordPress-filter dispatcher.
	 * @param callable|null        $post_id_mapper             Target post-ID mapper.
	 * @param callable|null        $term_id_mapper             Target term-ID mapper.
	 * @param bool                 $allow_object_registrations Whether tests may inject Field_Definition instances.
	 * @param callable|null        $term_assignment_mapper     Batch taxonomy-assignment mapper.
	 * @param callable|null        $taxonomy_is_linked         Predicate returning whether a taxonomy is linked.
	 * @param callable|null        $post_type_supports         Predicate checking post-type feature support.
	 * @param callable|null        $post_type_is_hierarchical  Predicate checking post-type hierarchy.
	 * @param callable|null        $post_type_has_templates    Predicate checking post-type page templates.
	 * @param callable|null        $post_type_has_taxonomies   Predicate checking post-type taxonomies.
	 * @param callable|null        $taxonomy_is_hierarchical   Predicate checking taxonomy hierarchy.
	 */
	public function __construct(
		private wpdb $wpdb,
		private Term_Identity_Reader $term_identities,
		?callable $filter = null,
		?callable $post_id_mapper = null,
		?callable $term_id_mapper = null,
		private bool $allow_object_registrations = false,
		?callable $term_assignment_mapper = null,
		?callable $taxonomy_is_linked = null,
		?callable $post_type_supports = null,
		?callable $post_type_is_hierarchical = null,
		?callable $post_type_has_templates = null,
		?callable $post_type_has_taxonomies = null,
		?callable $taxonomy_is_hierarchical = null
	) {
		$this->filter                    = null === $filter ? null : Closure::fromCallable( $filter );
		$this->post_id_mapper            = null === $post_id_mapper ? null : Closure::fromCallable( $post_id_mapper );
		$this->term_id_mapper            = null === $term_id_mapper ? null : Closure::fromCallable( $term_id_mapper );
		$this->term_assignment_mapper    = null === $term_assignment_mapper ? null : Closure::fromCallable( $term_assignment_mapper );
		$this->taxonomy_is_linked        = null === $taxonomy_is_linked ? null : Closure::fromCallable( $taxonomy_is_linked );
		$this->post_type_supports        = Closure::fromCallable(
			$post_type_supports
			?? static fn( string $post_type, string $feature ): bool => ! function_exists( 'post_type_supports' )
				|| post_type_supports( $post_type, $feature )
		);
		$this->post_type_is_hierarchical = Closure::fromCallable(
			$post_type_is_hierarchical
			?? static function ( string $post_type ): bool {
				if ( ! function_exists( 'get_post_type_object' ) ) {
					return true;
				}
				$object = get_post_type_object( $post_type );

				return null !== $object && $object->hierarchical;
			}
		);
		$this->post_type_has_templates   = Closure::fromCallable(
			$post_type_has_templates
			?? static function ( string $post_type ): bool {
				if ( 'page' === $post_type || ( function_exists( 'post_type_supports' ) && post_type_supports( $post_type, 'page-attributes' ) ) ) {
					return true;
				}
				if ( ! function_exists( 'wp_get_theme' ) ) {
					return true;
				}

				return array() !== wp_get_theme()->get_page_templates( null, $post_type );
			}
		);
		$this->post_type_has_taxonomies  = Closure::fromCallable(
			$post_type_has_taxonomies
			?? static fn( string $post_type ): bool => ! function_exists( 'get_object_taxonomies' )
				|| array() !== get_object_taxonomies( $post_type )
		);
		$this->taxonomy_is_hierarchical  = Closure::fromCallable(
			$taxonomy_is_hierarchical
			?? static fn( string $taxonomy ): bool => ! function_exists( 'is_taxonomy_hierarchical' )
				|| is_taxonomy_hierarchical( $taxonomy )
		);
	}

	/**
	 * Return definitions in stable display/write order.
	 *
	 * @return array<string, Field_Definition>
	 */
	public function post_fields( string $post_type ): array {
		/**
		 * Filters consumer-owned post taxonomy assignments copied or linked with translations.
		 *
		 * @param array<string, array{copy?: bool, link?: bool}> $registrations Registrations keyed by taxonomy name.
		 * @param string                                        $post_type     Post type being synchronized.
		 */
		$assignment_registrations = $this->apply( 'pwmlang_post_taxonomy_assignments', array(), $post_type );
		$registered               = $this->registered_taxonomy_assignments( $post_type, $assignment_registrations );
		$dedicated_taxonomies     = array_map(
			static fn( string $key ): string => substr( $key, strlen( 'taxonomy_assignment:' ) ),
			array_keys( $registered )
		);
		$core                     = $this->built_in_post_fields( $post_type, $dedicated_taxonomies ) + $registered;
		/**
		 * Filters explicitly registered synchronization fields.
		 *
		 * @param array<string, mixed> $fields    Core post fields plus registrations.
		 * @param string               $post_type Post type being configured.
		 */
		$fields = $this->apply( 'pwmlang_post_fields', $core, $post_type );
		if ( 'attachment' === $post_type ) {
			/**
			 * Filters explicitly registered attachment synchronization fields.
			 *
			 * @param array<string, mixed> $fields Core fields plus registrations.
			 */
			$fields = $this->apply( 'pwmlang_attachment_fields', $fields );
		}
		$fields = $core + array_diff_key( $fields, $core );

		return $this->validate_collection( $fields, array( 'post', 'attachment' ), $core );
	}

	/**
	 * @return array<string, Field_Definition>
	 */
	public function term_fields( string $taxonomy ): array {
		$core = $this->built_in_term_fields( $taxonomy );
		/**
		 * Filters explicitly registered synchronization fields.
		 *
		 * @param array<string, mixed> $fields   Core term fields plus registrations.
		 * @param string               $taxonomy Taxonomy being configured.
		 */
		$fields = $this->apply( 'pwmlang_term_fields', $core, $taxonomy );
		$fields = $core + array_diff_key( $fields, $core );

		return $this->validate_collection( $fields, array( 'term' ), $core, $taxonomy );
	}

	/**
	 * Convert a documented explicit array registration to a definition.
	 *
	 * @param array<string, mixed> $registration Registration from an integration filter.
	 */
	public function definition_from_registration( array $registration, string $object_kind, string $taxonomy = '' ): ?Field_Definition {
		$key     = $registration['key'] ?? null;
		$label   = $registration['label'] ?? null;
		$storage = $registration['storage'] ?? null;
		$copy    = true === ( $registration['copy'] ?? false );
		$link    = true === ( $registration['link'] ?? false );
		if ( ! is_string( $key ) || ! is_string( $label ) || ! is_string( $storage ) || ! Meta_Key_Policy::field_key_allowed( $key ) ) {
			return null;
		}
		if ( ! in_array( $storage, array( 'post_meta', 'term_meta' ), true ) || ! is_string( $registration['meta_key'] ?? null ) ) {
			return null;
		}
		if ( 'post_meta' === $storage && ! in_array( $object_kind, array( 'post', 'attachment' ), true ) ) {
			return null;
		}
		if ( 'term_meta' === $storage && 'term' !== $object_kind ) {
			return null;
		}

		try {
			return new Field_Definition(
				$object_kind,
				$key,
				$label,
				'post_meta' === $storage
					? new Post_Meta_Adapter( $registration['meta_key'] )
					: new Term_Meta_Adapter( $registration['meta_key'], $this->wpdb ),
				$copy,
				$link,
				is_callable( $registration['validator'] ?? null ) ? $registration['validator'] : null,
				is_callable( $registration['mapper'] ?? null )
					? $this->external_mapper( $registration['mapper'], $object_kind, $taxonomy )
					: null,
				$copy,
				$link
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Keys owned by the provider before consumer registrations are applied.
	 *
	 * @return array<int, string>
	 */
	public function built_in_keys( string $object_kind, string $object_type ): array {
		return array_keys(
			'term' === $object_kind
			? $this->built_in_term_fields( $object_type )
			: $this->built_in_post_fields( $object_type )
		);
	}

	/**
	 * @param array<int, string> $dedicated_taxonomies Taxonomies handled by registered isolated fields.
	 * @return array<string, Field_Definition>
	 */
	private function built_in_post_fields( string $post_type, array $dedicated_taxonomies = array() ): array {
		$fields = array();
		if ( ( $this->post_type_supports )( $post_type, 'title' ) ) {
			$fields['title'] = $this->post_field( 'title', $this->label( 'Title' ), true, false, null, true, false );
		}
		if ( ( $this->post_type_supports )( $post_type, 'editor' ) ) {
			$fields['content'] = $this->post_field( 'content', $this->label( 'Content' ), true, false, null, true, false );
		}
		if ( ( $this->post_type_supports )( $post_type, 'excerpt' ) ) {
			$fields['excerpt'] = $this->post_field( 'excerpt', $this->label( 'Excerpt' ), true, false, null, true, false );
		}
		if ( ( $this->post_type_supports )( $post_type, 'author' ) ) {
			$fields['author'] = $this->post_field( 'author', $this->label( 'Author' ), true, true, null, true, true );
		}
		$fields += array(
			'publication_date' => $this->post_field( 'publication_date', $this->label( 'Publication date' ), true, true, null, true, true ),
			'status'           => $this->post_field( 'status', $this->label( 'Status' ), true, true ),
		);
		if ( ( $this->post_type_supports )( $post_type, 'comments' ) ) {
			$fields['comment_status'] = $this->post_field( 'comment_status', $this->label( 'Comment status' ), true, true, null, true, true );
		}
		if ( ( $this->post_type_supports )( $post_type, 'trackbacks' ) ) {
			$fields['ping_status'] = $this->post_field( 'ping_status', $this->label( 'Ping status' ), true, true, null, true, true );
		}
		$fields['password'] = $this->post_field( 'password', $this->label( 'Password' ), true, true, null, true, true );
		if ( ( $this->post_type_supports )( $post_type, 'page-attributes' ) ) {
			$fields['menu_order'] = $this->post_field( 'menu_order', $this->label( 'Menu order' ), true, true, null, true, true );
		}
		if ( ( $this->post_type_is_hierarchical )( $post_type ) ) {
			$fields['parent'] = $this->post_field( 'parent', $this->label( 'Parent' ), true, true, $this->post_mapper(), true, true );
		}
		if ( ( $this->post_type_has_templates )( $post_type ) ) {
			$fields['template'] = new Field_Definition( 'post', 'template', $this->label( 'Template' ), new Post_Meta_Adapter( '_wp_page_template' ), true, true, null, null, true, true );
		}
		if ( ( $this->post_type_supports )( $post_type, 'thumbnail' ) ) {
			$fields['featured_image'] = new Field_Definition(
				'post',
				'featured_image',
				$this->label( 'Featured image' ),
				new Post_Meta_Adapter( '_thumbnail_id' ),
				true,
				true,
				null,
				$this->post_mapper(),
				true,
				true
			);
		}
		if ( ( $this->post_type_has_taxonomies )( $post_type ) ) {
			$fields['taxonomy_assignments'] = $this->taxonomy_definition( $dedicated_taxonomies );
		}

		return $fields;
	}

	/** @return array<string, Field_Definition> */
	private function built_in_term_fields( string $taxonomy ): array {
		$fields = array(
			'name'        => $this->term_field( 'name', $this->label( 'Name' ), true, true, null, true, false ),
			'slug'        => $this->term_field( 'slug', $this->label( 'Slug' ), true, true, null, true, false ),
			'description' => $this->term_field( 'description', $this->label( 'Description' ), true, true, null, true, false ),
		);
		if ( ( $this->taxonomy_is_hierarchical )( $taxonomy ) ) {
			$fields['parent'] = $this->term_field( 'parent', $this->label( 'Parent' ), true, true, $this->term_mapper( $taxonomy ), true, true );
		}

		return $fields;
	}

	/**
	 * @param array<array-key, mixed> $registrations Consumer registrations keyed by taxonomy.
	 * @return array<string, Field_Definition>
	 */
	private function registered_taxonomy_assignments( string $post_type, array $registrations ): array {
		$fields = array();
		foreach ( $registrations as $taxonomy => $registration ) {
			if (
				! is_string( $taxonomy )
				|| 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/D', $taxonomy )
				|| ! is_array( $registration )
			) {
				continue;
			}
			$copy = true === ( $registration['copy'] ?? false );
			$link = true === ( $registration['link'] ?? false );
			if ( ! $copy && ! $link ) {
				continue;
			}
			if ( function_exists( 'taxonomy_exists' ) && ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) ) {
				continue;
			}
			$adapter        = new Post_Taxonomy_Assignment_Adapter(
				$this->wpdb,
				$taxonomy,
				null !== $this->taxonomy_is_linked && true === ( $this->taxonomy_is_linked )( $taxonomy ),
				$this->term_assignment_mapper
			);
			$key            = 'taxonomy_assignment:' . $taxonomy;
			$fields[ $key ] = new Field_Definition(
				'post',
				$key,
				ucwords( str_replace( array( '-', '_' ), ' ', $taxonomy ) ) . ' assignments',
				$adapter,
				$copy,
				$link,
				null,
				static fn( mixed $value, int $_source, int $_target, string $language ): array => $adapter->map( $value, $language ),
				$copy,
				$link
			);
		}

		return $fields;
	}

	/**
	 * @param array<array-key, mixed>         $fields       Filtered definitions.
	 * @param array<int, string>              $object_kinds Allowed kinds.
	 * @param array<string, Field_Definition> $core         Exact core definitions.
	 * @return array<string, Field_Definition>
	 */
	private function validate_collection( array $fields, array $object_kinds, array $core, string $taxonomy = '' ): array {
		$valid = array();
		foreach ( $fields as $key => $candidate ) {
			$array_registration = is_array( $candidate );
			if ( $array_registration ) {
				$kind      = 'term' === $object_kinds[0] ? 'term' : $object_kinds[0];
				$candidate = $this->definition_from_registration( $candidate, $kind, $taxonomy );
			}
			$is_core = is_string( $key ) && isset( $core[ $key ] ) && $candidate === $core[ $key ];
			if (
				! $candidate instanceof Field_Definition
				|| ! in_array( $candidate->object_kind(), $object_kinds, true )
				|| ! is_string( $key )
				|| $key !== $candidate->key()
				|| ! Meta_Key_Policy::field_key_allowed( $key )
				|| ( ! $this->allow_object_registrations && ! $is_core && ! $array_registration )
			) {
				continue;
			}
			$valid[ $key ] = $candidate;
		}

		return $valid;
	}

	/** Keep internal term-taxonomy identity out of integration callbacks. */
	private function external_mapper( callable $mapper, string $object_kind, string $taxonomy ): Closure {
		$callback = Closure::fromCallable( $mapper );
		if ( 'term' !== $object_kind ) {
			return $callback;
		}

		return function ( mixed $value, int $source_id, int $target_id, string $language ) use ( $callback, $taxonomy ): mixed {
			$source_term_id = $this->term_identities->term_id( $source_id, $taxonomy );
			$target_term_id = $this->term_identities->term_id( $target_id, $taxonomy );
			if ( 1 > $source_term_id || 1 > $target_term_id ) {
				throw new RuntimeException( 'The synchronized term no longer exists.' );
			}

			return $callback( $value, $source_term_id, $target_term_id, $language );
		};
	}

	private function post_field(
		string $key,
		string $label,
		bool $copy,
		bool $link,
		?callable $mapper = null,
		bool $copy_default = false,
		bool $link_default = false
	): Field_Definition {
		return new Field_Definition( 'post', $key, $label, new Post_Field_Adapter( $key ), $copy, $link, null, $mapper, $copy_default, $link_default );
	}

	private function term_field(
		string $key,
		string $label,
		bool $copy,
		bool $link,
		?callable $mapper = null,
		bool $copy_default = false,
		bool $link_default = false
	): Field_Definition {
		return new Field_Definition( 'term', $key, $label, new Term_Field_Adapter( $key, $this->wpdb ), $copy, $link, null, $mapper, $copy_default, $link_default );
	}

	/** @param array<int, string> $dedicated_taxonomies Taxonomies handled by registered isolated fields. */
	private function taxonomy_definition( array $dedicated_taxonomies ): Field_Definition {
		$adapter = new Taxonomy_Assignment_Adapter(
			$this->term_id_mapper ?? static fn(): ?int => null,
			$this->term_assignment_mapper,
			$dedicated_taxonomies
		);

		return new Field_Definition(
			'post',
			'taxonomy_assignments',
			$this->label( 'Taxonomy assignments' ),
			$adapter,
			true,
			true,
			null,
			static fn( mixed $value, int $_source, int $_target, string $language ): array => $adapter->map( $value, $language ),
			true,
			true
		);
	}

	private function post_mapper(): Closure {
		return $this->post_id_mapper ?? static fn(): int => 0;
	}

	private function term_mapper( string $taxonomy ): Closure {
		$mapper = $this->term_id_mapper;

		return static function ( mixed $value, int $_source, int $_target, string $language ) use ( $mapper, $taxonomy ): int {
			if ( 0 === (int) $value || null === $mapper ) {
				return 0;
			}
			$mapped = $mapper( (int) $value, $taxonomy, $language );

			return null === $mapped ? 0 : (int) $mapped;
		};
	}

	private function label( string $text ): string {
		if ( ! function_exists( '__' ) ) {
			return $text;
		}

		return match ( $text ) {
			'Title' => __( 'Title', 'presswow-multilanguage' ),
			'Content' => __( 'Content', 'presswow-multilanguage' ),
			'Excerpt' => __( 'Excerpt', 'presswow-multilanguage' ),
			'Author' => __( 'Author', 'presswow-multilanguage' ),
			'Publication date' => __( 'Publication date', 'presswow-multilanguage' ),
			'Status' => __( 'Status', 'presswow-multilanguage' ),
			'Comment status' => __( 'Comment status', 'presswow-multilanguage' ),
			'Ping status' => __( 'Ping status', 'presswow-multilanguage' ),
			'Password' => __( 'Password', 'presswow-multilanguage' ),
			'Menu order' => __( 'Menu order', 'presswow-multilanguage' ),
			'Parent' => __( 'Parent', 'presswow-multilanguage' ),
			'Template' => __( 'Template', 'presswow-multilanguage' ),
			'Featured image' => __( 'Featured image', 'presswow-multilanguage' ),
			'Taxonomy assignments' => __( 'Taxonomy assignments', 'presswow-multilanguage' ),
			'Name' => __( 'Name', 'presswow-multilanguage' ),
			'Slug' => __( 'Slug', 'presswow-multilanguage' ),
			'Description' => __( 'Description', 'presswow-multilanguage' ),
			default => $text,
		};
	}

	/**
	 * @param array<array-key, mixed> $fields Fields.
	 * @return array<array-key, mixed>
	 */
	private function apply( string $hook, array $fields, mixed ...$arguments ): array {
		if ( null !== $this->filter ) {
			$result = ( $this->filter )( $hook, $fields, ...$arguments );

			return is_array( $result ) ? $result : $fields;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$result = apply_filters( $hook, $fields, ...array_values( $arguments ) );

			return is_array( $result ) ? $result : $fields;
		}

		return $fields;
	}
}
