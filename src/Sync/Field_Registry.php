<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use Closure;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Sync\Adapters\Meta_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Post_Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Taxonomy_Assignment_Adapter;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Field_Adapter;
use RuntimeException;
use Throwable;
use wpdb;

/** Publishes a stable allowlist and accepts only explicit integration entries. */
final class Field_Registry {

	/** @var array<int, string> */
	private const ATTACHMENT_LOCKED_KEYS = array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' );

	/** @var array<int, array{0: string, 1: string, 2: ?string, 3: bool, 4: bool, 5: bool, 6: bool, 7: ?string}> */
	private const POST_SPECS = array(
		array( 'title', 'Title', null, false, true, false, false, 'supports:title' ),
		array( 'content', 'Content', null, false, true, false, false, 'supports:editor' ),
		array( 'excerpt', 'Excerpt', null, false, true, false, false, 'supports:excerpt' ),
		array( 'author', 'Author', null, true, true, true, false, 'supports:author' ),
		array( 'publication_date', 'Publication date', null, true, true, true, false, null ),
		array( 'status', 'Status', null, true, false, false, false, null ),
		array( 'comment_status', 'Comment status', null, true, true, true, false, 'supports:comments' ),
		array( 'ping_status', 'Ping status', null, true, true, true, false, 'supports:trackbacks' ),
		array( 'password', 'Password', null, true, true, true, false, null ),
		array( 'menu_order', 'Menu order', null, true, true, true, false, 'supports:page-attributes' ),
		array( 'parent', 'Parent', null, true, true, true, true, 'hierarchical' ),
		array( 'template', 'Template', '_wp_page_template', true, true, true, false, 'templates' ),
		array( 'featured_image', 'Featured image', '_thumbnail_id', true, true, true, true, 'supports:thumbnail' ),
	);

	/** @var array<int, array{0: string, 1: string, 2: ?string, 3: bool, 4: bool, 5: bool, 6: bool, 7: ?string}> */
	private const ATTACHMENT_SPECS = array(
		array( 'title', 'Title', null, true, true, false, false, null ),
		array( 'caption', 'Caption', null, true, true, false, false, null ),
		array( 'description', 'Description', null, true, true, false, false, null ),
		array( 'alt_text', 'Alternative text', '_wp_attachment_image_alt', true, true, false, false, null ),
		array( 'attached_file', 'Attached file', '_wp_attached_file', true, true, true, false, null ),
		array( 'mime_type', 'MIME type', null, true, true, true, false, null ),
		array( 'metadata', 'Dimensions and generated sizes', '_wp_attachment_metadata', true, true, true, false, null ),
		array( 'original_image', 'Original image', '_wp_original_image', true, true, true, false, null ),
		array( 'backup_sizes', 'Backup sizes', '_wp_attachment_backup_sizes', true, true, true, false, null ),
		array( 'parent', 'Parent', null, true, true, true, true, null ),
	);

	/** @var array<string, ?Closure> */
	private array $cb;

	public function __construct( private wpdb $wpdb, private Term_Identity_Reader $term_identities, ?callable $filter = null, ?callable $post_id_mapper = null, ?callable $term_id_mapper = null, private bool $allow_object_registrations = false, ?callable $term_assignment_mapper = null, ?callable $taxonomy_is_linked = null, ?callable $post_type_supports = null, ?callable $post_type_is_hierarchical = null, ?callable $post_type_has_templates = null, ?callable $post_type_has_taxonomies = null, ?callable $taxonomy_is_hierarchical = null ) {
		$this->cb = array(
			'filter'            => null === $filter ? null : $filter( ... ),
			'post_mapper'       => null === $post_id_mapper ? null : $post_id_mapper( ... ),
			'term_mapper'       => null === $term_id_mapper ? null : $term_id_mapper( ... ),
			'assignment_mapper' => null === $term_assignment_mapper ? null : $term_assignment_mapper( ... ),
			'taxonomy_linked'   => null === $taxonomy_is_linked ? null : $taxonomy_is_linked( ... ),
			'supports'          => null === $post_type_supports ? null : $post_type_supports( ... ),
			'hierarchical'      => null === $post_type_is_hierarchical ? null : $post_type_is_hierarchical( ... ),
			'templates'         => null === $post_type_has_templates ? null : $post_type_has_templates( ... ),
			'taxonomies'        => null === $post_type_has_taxonomies ? null : $post_type_has_taxonomies( ... ),
			'term_hierarchical' => null === $taxonomy_is_hierarchical ? null : $taxonomy_is_hierarchical( ... ),
		);
	}

	/** @return array<string, Field_Definition> */
	public function post_fields( string $post_type ): array {
		$registered = $this->registered_taxonomy_assignments( $post_type, $this->apply( 'pwmlang_post_taxonomy_assignments', array(), $post_type ) );
		$core       = $this->built_in_post_fields( $post_type, array_map( static fn( string $k ): string => substr( $k, 20 ), array_keys( $registered ) ) ) + $registered;
		$fields     = $this->apply( 'pwmlang_post_fields', $core, $post_type );
		$fields     = 'attachment' === $post_type ? $this->apply( 'pwmlang_attachment_fields', $fields ) : $fields;
		return $this->validate_collection( $core + array_diff_key( $fields, $core ), array( 'post', 'attachment' ), $core );
	}

	/** @return array<string, Field_Definition> */
	public function attachment_fields(): array {
		$core = $this->from_specs( 'attachment', self::ATTACHMENT_SPECS );
		return $this->validate_collection( $core + array_diff_key( $this->apply( 'pwmlang_attachment_fields', $core ), $core ), array( 'attachment' ), $core );
	}

	/** @return array<int, string> */
	public function attachment_locked_keys(): array {
		return self::ATTACHMENT_LOCKED_KEYS;
	}

	/** @return array<string, Field_Definition> */
	public function term_fields( string $taxonomy ): array {
		$core = $this->built_in_term_fields( $taxonomy );
		return $this->validate_collection( $core + array_diff_key( $this->apply( 'pwmlang_term_fields', $core, $taxonomy ), $core ), array( 'term' ), $core, $taxonomy );
	}

	/** @param array<string, mixed> $registration */
	public function definition_from_registration( array $registration, string $object_kind, string $taxonomy = '' ): ?Field_Definition {
		$key      = $registration['key'] ?? null;
		$label    = $registration['label'] ?? null;
		$storage  = $registration['storage'] ?? null;
		$meta_key = $registration['meta_key'] ?? null;
		$copy     = true === ( $registration['copy'] ?? false );
		$link     = true === ( $registration['link'] ?? false );
		if ( ! is_string( $key ) || ! is_string( $label ) || ! is_string( $storage ) || ! is_string( $meta_key ) || ! Meta_Key_Policy::field_key_allowed( $key ) || ! ( ( 'post_meta' === $storage && ( 'post' === $object_kind || 'attachment' === $object_kind ) ) || ( 'term_meta' === $storage && 'term' === $object_kind ) ) ) {
			return null;
		}
		$default = is_string( $registration['default'] ?? null ) ? $registration['default'] : '';
		try {
			return new Field_Definition( $object_kind, $key, $label, 'post_meta' === $storage ? new Meta_Adapter( 'post', $meta_key ) : new Meta_Adapter( 'term', $meta_key, $this->term_identities ), $copy, $link, is_callable( $registration['validator'] ?? null ) ? $registration['validator'] : null, is_callable( $registration['mapper'] ?? null ) ? $this->external_mapper( $registration['mapper'], $object_kind, $taxonomy ) : null, 'attachment' === $object_kind ? ( $copy && ( 'copy' === $default || 'both' === $default ) ) : $copy, 'attachment' === $object_kind ? ( $link && ( 'link' === $default || 'both' === $default ) ) : $link );
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @return array<int, string> */
	public function built_in_keys( string $object_kind, string $object_type ): array {
		return array_keys(
			match ( $object_kind ) {
				'attachment' => $this->from_specs( 'attachment', self::ATTACHMENT_SPECS ),
				'term'       => $this->built_in_term_fields( $object_type ),
				default      => $this->built_in_post_fields( $object_type ),
			}
		);
	}

	/**
	 * @param array<int, string> $dedicated_taxonomies
	 * @return array<string, Field_Definition>
	 */
	private function built_in_post_fields( string $post_type, array $dedicated_taxonomies = array() ): array {
		$fields = $this->from_specs( 'post', self::POST_SPECS, $post_type );
		if ( $this->check_post_type( $post_type, 'taxonomies' ) ) {
			$adapter                        = new Taxonomy_Assignment_Adapter( $this->cb['term_mapper'] ?? static fn(): ?int => null, $this->cb['assignment_mapper'], $dedicated_taxonomies );
			$fields['taxonomy_assignments'] = new Field_Definition( 'post', 'taxonomy_assignments', $this->label( 'Taxonomy assignments' ), $adapter, true, true, null, static fn( mixed $v, int $_s, int $_t, string $l ): array => $adapter->map( $v, $l ), true, true );
		}
		return $fields;
	}

	/**
	 * @param array<int, array{0: string, 1: string, 2: ?string, 3: bool, 4: bool, 5: bool, 6: bool, 7: ?string}> $specs
	 * @return array<string, Field_Definition>
	 */
	private function from_specs( string $kind, array $specs, ?string $post_type = null ): array {
		$fields      = array();
		$post_mapper = $this->cb['post_mapper'] ?? static fn(): int => 0;
		foreach ( $specs as [$key, $label, $meta_key, $link, $copy_default, $link_default, $mapped, $guard] ) {
			if ( null === $guard || null === $post_type || $this->check_post_type( $post_type, $guard ) ) {
				$fields[ $key ] = new Field_Definition( $kind, $key, $this->label( $label ), null === $meta_key ? new Post_Field_Adapter( $key ) : new Meta_Adapter( 'post', $meta_key ), true, $link, null, $mapped ? $post_mapper : null, $copy_default, $link_default );
			}
		}
		return $fields;
	}

	/** @return array<string, Field_Definition> */
	private function built_in_term_fields( string $taxonomy ): array {
		$specs = array( array( 'name', 'Name', false ), array( 'slug', 'Slug', false ), array( 'description', 'Description', false ) );
		if ( null !== $this->cb['term_hierarchical'] ? (bool) ( $this->cb['term_hierarchical'] )( $taxonomy ) : ( ! function_exists( 'is_taxonomy_hierarchical' ) || is_taxonomy_hierarchical( $taxonomy ) ) ) {
			$specs[] = array( 'parent', 'Parent', true );
		}
		$mapper = $this->cb['term_mapper'];
		$fields = array();
		foreach ( $specs as [$key, $label, $is_parent] ) {
			$fields[ $key ] = new Field_Definition( 'term', $key, $this->label( $label ), new Term_Field_Adapter( $key, $this->wpdb, $this->term_identities, $taxonomy ), true, true, null, $is_parent ? static fn( mixed $v, int $_s, int $_t, string $l ): int => 0 === (int) $v || null === $mapper ? 0 : (int) ( $mapper( (int) $v, $taxonomy, $l ) ?? 0 ) : null, true, $is_parent );
		}
		return $fields;
	}

	private function check_post_type( string $post_type, string $guard ): bool {
		if ( str_starts_with( $guard, 'supports:' ) ) {
			$feature = substr( $guard, 9 );
			return null !== $this->cb['supports'] ? (bool) ( $this->cb['supports'] )( $post_type, $feature ) : ( ! function_exists( 'post_type_supports' ) || post_type_supports( $post_type, $feature ) );
		}
		if ( null !== $this->cb[ $guard ] ) {
			return (bool) ( $this->cb[ $guard ] )( $post_type );
		}
		if ( 'hierarchical' === $guard ) {
			$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
			return ! function_exists( 'get_post_type_object' ) || ( null !== $object && $object->hierarchical );
		}
		return 'templates' === $guard ? ( 'page' === $post_type || ( function_exists( 'post_type_supports' ) && post_type_supports( $post_type, 'page-attributes' ) ) || ! function_exists( 'wp_get_theme' ) || array() !== wp_get_theme()->get_page_templates( null, $post_type ) ) : ( ! function_exists( 'get_object_taxonomies' ) || array() !== get_object_taxonomies( $post_type ) );
	}

	/**
	 * @param array<array-key, mixed> $registrations
	 * @return array<string, Field_Definition>
	 */
	private function registered_taxonomy_assignments( string $post_type, array $registrations ): array {
		$fields = array();
		foreach ( $registrations as $taxonomy => $reg ) {
			$copy = is_array( $reg ) && true === ( $reg['copy'] ?? false );
			$link = is_array( $reg ) && true === ( $reg['link'] ?? false );
			if ( ! is_string( $taxonomy ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/D', $taxonomy ) || ( ! $copy && ! $link ) || ( function_exists( 'taxonomy_exists' ) && ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) ) ) {
				continue;
			}
			$adapter        = new Post_Taxonomy_Assignment_Adapter( $this->wpdb, $taxonomy, null !== $this->cb['taxonomy_linked'] && true === ( $this->cb['taxonomy_linked'] )( $taxonomy ), $this->cb['assignment_mapper'], term_identities: $this->term_identities );
			$key            = 'taxonomy_assignment:' . $taxonomy;
			$fields[ $key ] = new Field_Definition( 'post', $key, ucwords( str_replace( array( '-', '_' ), ' ', $taxonomy ) ) . ' assignments', $adapter, $copy, $link, null, static fn( mixed $v, int $_s, int $_t, string $l ): array => $adapter->map( $v, $l ), $copy, $link );
		}
		return $fields;
	}

	/**
	 * @param array<array-key, mixed>         $fields
	 * @param array<int, string>              $object_kinds
	 * @param array<string, Field_Definition> $core
	 * @return array<string, Field_Definition>
	 */
	private function validate_collection( array $fields, array $object_kinds, array $core, string $taxonomy = '' ): array {
		$valid = array();
		foreach ( $fields as $key => $candidate ) {
			$is_array  = is_array( $candidate );
			$candidate = $is_array ? $this->definition_from_registration( $candidate, $object_kinds[0], $taxonomy ) : $candidate;
			if ( $candidate instanceof Field_Definition && is_string( $key ) && $key === $candidate->key && in_array( $candidate->object_kind, $object_kinds, true ) && Meta_Key_Policy::field_key_allowed( $key ) && ( $this->allow_object_registrations || $is_array || ( isset( $core[ $key ] ) && $candidate === $core[ $key ] ) ) ) {
				$valid[ $key ] = $candidate;
			}
		}
		return $valid;
	}

	private function external_mapper( callable $mapper, string $object_kind, string $taxonomy ): Closure {
		$callback = $mapper( ... );
		return 'term' !== $object_kind ? $callback : function ( mixed $value, int $source_id, int $target_id, string $language ) use ( $callback, $taxonomy ): mixed {
			$source_term = $this->term_identities->term_id( $source_id, $taxonomy );
			$target_term = $this->term_identities->term_id( $target_id, $taxonomy );
			return 1 > $source_term || 1 > $target_term ? throw new RuntimeException( 'The synchronized term no longer exists.' ) : $callback( $value, $source_term, $target_term, $language );
		};
	}

	private function label( string $text ): string {
		return ! function_exists( '__' ) ? $text : match ( $text ) {
			'Title'                          => __( 'Title', 'presswow-multilanguage' ),
			'Content'                        => __( 'Content', 'presswow-multilanguage' ),
			'Excerpt'                        => __( 'Excerpt', 'presswow-multilanguage' ),
			'Caption'                        => __( 'Caption', 'presswow-multilanguage' ),
			'Alternative text'               => __( 'Alternative text', 'presswow-multilanguage' ),
			'Attached file'                  => __( 'Attached file', 'presswow-multilanguage' ),
			'MIME type'                      => __( 'MIME type', 'presswow-multilanguage' ),
			'Dimensions and generated sizes' => __( 'Dimensions and generated sizes', 'presswow-multilanguage' ),
			'Original image'                 => __( 'Original image', 'presswow-multilanguage' ),
			'Backup sizes'                   => __( 'Backup sizes', 'presswow-multilanguage' ),
			'Author'                         => __( 'Author', 'presswow-multilanguage' ),
			'Publication date'               => __( 'Publication date', 'presswow-multilanguage' ),
			'Status'                         => __( 'Status', 'presswow-multilanguage' ),
			'Comment status'                 => __( 'Comment status', 'presswow-multilanguage' ),
			'Ping status'                    => __( 'Ping status', 'presswow-multilanguage' ),
			'Password'                       => __( 'Password', 'presswow-multilanguage' ),
			'Menu order'                     => __( 'Menu order', 'presswow-multilanguage' ),
			'Parent'                         => __( 'Parent', 'presswow-multilanguage' ),
			'Template'                       => __( 'Template', 'presswow-multilanguage' ),
			'Featured image'                 => __( 'Featured image', 'presswow-multilanguage' ),
			'Taxonomy assignments'           => __( 'Taxonomy assignments', 'presswow-multilanguage' ),
			'Name'                           => __( 'Name', 'presswow-multilanguage' ),
			'Slug'                           => __( 'Slug', 'presswow-multilanguage' ),
			'Description'                    => __( 'Description', 'presswow-multilanguage' ),
			default                          => $text,
		};
	}

	/**
	 * @param array<array-key, mixed> $fields
	 * @return array<array-key, mixed>
	 */
	private function apply( string $hook, array $fields, mixed ...$arguments ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers pass fixed pwmlang_* filter names.
		$result = null !== $this->cb['filter'] ? ( $this->cb['filter'] )( $hook, $fields, ...$arguments ) : ( function_exists( 'apply_filters' ) ? apply_filters( $hook, $fields, ...array_values( $arguments ) ) : $fields );
		return is_array( $result ) ? $result : $fields;
	}
}
