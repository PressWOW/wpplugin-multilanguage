<?php
/**
 * Shared attachment metadata synchronization, revision tracking, and event publication.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\{After_Commit_Publications, Named_Lock, Transaction};
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Option_CAS_Store;
use PressWOW\MultiLanguage\Sync\{Field_Definition, Sync_Plan};
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use WP_Post;
use wpdb;

final class Attachment_Metadata_Synchronizer implements Hookable {

	public const REVISION_META_KEY = '_pwmlang_attachment_revision';
	private const REVISION_OPTION  = 'pwmlang_attachment_revision';

	private static int $event_sequence = 0;
	private int $guard                 = 0;
	private Transaction $transaction;
	private After_Commit_Publications $publications;
	private Named_Lock $locks;
	/** @var array<int, true> */
	private array $deleting = array();
	/** @var array<int, true> */
	private array $handled_attachment_update = array();

	public function __construct( private Post_Translations $translations, private Sync_Plan $fields, private wpdb $wpdb, ?Transaction $transaction = null, ?After_Commit_Publications $publications = null, private ?Content_Mode_Registry $modes = null ) {
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
		$this->locks        = new Named_Lock( $wpdb, 5 );
	}

	public function register_hooks(): void {
		add_action( 'added_post_meta', array( $this, 'meta_changed' ), 20, 4 );
		add_action( 'updated_post_meta', array( $this, 'meta_changed' ), 20, 4 );
		add_action( 'deleted_post_meta', array( $this, 'meta_deleted' ), 20, 4 );
		add_action( 'wp_after_insert_post', array( $this, 'post_saved' ), 40, 4 );
		add_action( 'attachment_updated', array( $this, 'attachment_saved' ), 40, 3 );
		add_action( 'delete_attachment', array( $this, 'deletion_started' ), 0 );
		add_action( 'deleted_post', array( $this, 'deletion_finished' ), 0, 2 );
	}

	public function initialize( int $source_id, int $target_id, string $language ): void {
		$this->sync_definitions( $source_id, array( $language => $target_id ), $this->fields->attachment_selection( 'copy' ) + $this->fields->attachment_selection( 'link' ), false );
	}

	public function touch_revision( int $attachment_id ): int {
		return $this->locks->run(
			'pwmlang_attachment_revision_' . md5( $this->wpdb->prefix ),
			function () use ( $attachment_id ): int {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
				$revision = max( 0, (int) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $this->wpdb->options, self::REVISION_OPTION ) ) ) + 1;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
				if ( false === $this->wpdb->query( $this->wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)', $this->wpdb->options, self::REVISION_OPTION, (string) $revision, 'off' ) ) ) {
					throw new RuntimeException( 'The attachment revision could not be persisted.' );
				}
				++$this->guard;
				try {
					update_post_meta( $attachment_id, self::REVISION_META_KEY, $revision );
				} finally {
					--$this->guard;
				}
				Option_CAS_Store::delete_option_cache( self::REVISION_OPTION );
				return $revision;
			},
			static fn(): never => throw new RuntimeException( 'The attachment revision is busy.' )
		);
	}

	public function revision( int $attachment_id ): int {
		return max( 0, (int) get_post_meta( $attachment_id, self::REVISION_META_KEY, true ) );
	}

	public function publish_event( string $hook, mixed ...$arguments ): void {
		$this->publications->publish_action( $hook, array_values( $arguments ), 'attachment-event:' . ( ++self::$event_sequence ) );
	}

	public function meta_changed( mixed $meta_id, mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		unset( $meta_id );
		$this->handle_meta_change( $object_id, $meta_key, $meta_value, false );
	}

	public function meta_deleted( mixed $meta_ids, mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		unset( $meta_ids, $meta_value );
		$this->handle_meta_change( $object_id, $meta_key, '', true );
	}

	public function attachment_saved( mixed $post_id, mixed $post_after = null, mixed $post_before = null ): void {
		if ( is_numeric( $post_id ) ) {
			$this->handled_attachment_update[ (int) $post_id ] = true;
		}
		$this->handle_post_saved( $post_id, $post_after, true, $post_before );
	}

	public function post_saved( mixed $post_id, mixed $post = null, mixed $update = false, mixed $post_before = null ): void {
		if ( $update && is_numeric( $post_id ) && isset( $this->handled_attachment_update[ (int) $post_id ] ) ) {
			unset( $this->handled_attachment_update[ (int) $post_id ] );
			return;
		}
		$this->handle_post_saved( $post_id, $post, (bool) $update, $post_before );
	}

	public function deletion_started( mixed $attachment_id ): void {
		if ( $this->is_active() && is_numeric( $attachment_id ) ) {
			$this->deleting[ (int) $attachment_id ] = true;
		}
	}

	public function deletion_finished( mixed $post_id, mixed $post = null ): void {
		if ( $this->is_active() && is_numeric( $post_id ) && $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			unset( $this->deleting[ (int) $post_id ] );
		}
	}

	/** @param array<string, mixed> $metadata */
	public function synchronize_physical_edit( int $source_id, array $metadata ): void {
		update_post_meta( $source_id, '_wp_attachment_metadata', wp_slash( $metadata ) );
		$snapshot = $this->fields->attachment_snapshot();
		$by_meta  = array_flip( $snapshot['meta_keys'] );
		foreach ( array( '_wp_attached_file', '_wp_original_image', '_wp_attachment_backup_sizes' ) as $key ) {
			if ( metadata_exists( 'post', $source_id, $key ) ) {
				$fk = $by_meta[ $key ] ?? $key;
				$this->propagate_meta_value( $source_id, $key, get_post_meta( $source_id, $key, true ), false, $fk, $snapshot['definitions'][ $fk ] ?? null );
			}
		}
		$this->handle_post_saved( $source_id, get_post( $source_id ), true, null );
	}

	private function is_active(): bool {
		return null === $this->modes || $this->modes->is_linked_post_type( 'attachment' );
	}

	private function handle_post_saved( mixed $post_id, mixed $post, bool $update, mixed $post_before ): void {
		unset( $post_before );
		if ( ! $this->is_active() || ! is_numeric( $post_id ) || ! $post instanceof WP_Post || 0 < $this->guard || 'attachment' !== $post->post_type ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( $update ) {
			$this->touch_revision( $post_id );
		}
		$snapshot    = $this->fields->attachment_snapshot();
		$definitions = array_filter( $snapshot['linked'], static fn( Field_Definition $def ): bool => ! isset( $snapshot['meta_keys'][ $def->key() ] ) );
		$this->sync_definitions( $post_id, array() === $definitions ? array() : $this->targets( $post_id ), $definitions, true );
	}

	private function handle_meta_change( mixed $object_id, mixed $meta_key, mixed $meta_value, bool $delete ): void {
		$id        = $this->is_active() && is_numeric( $object_id ) && is_string( $meta_key ) && self::REVISION_META_KEY !== $meta_key && 0 === $this->guard ? (int) $object_id : 0;
		$snapshot  = 0 < $id && ! isset( $this->deleting[ $id ] ) && 'attachment' === get_post_type( $id ) ? $this->fields->attachment_snapshot() : null;
		$field_key = null === $snapshot ? null : ( array_flip( $snapshot['meta_keys'] )[ $meta_key ] ?? null );
		if ( null !== $field_key ) {
			$this->touch_revision( $id );
			if ( isset( $snapshot['linked'][ $field_key ] ) ) {
				$this->propagate_meta_value( $id, $meta_key, $meta_value, $delete, $field_key, $snapshot['linked'][ $field_key ] );
			}
		}
	}

	/**
	 * @param array<string, int>              $targets
	 * @param array<string, Field_Definition> $definitions
	 */
	private function sync_definitions( int $source_id, array $targets, array $definitions, bool $publish ): void {
		$this->apply_to_targets( $source_id, $targets, static fn( int $t, string $l ): array => array_map( static fn( Field_Definition $d ) => $d->write( $t, $d->map_for_target( $d->read( $source_id ), $source_id, $t, $l ) ), $definitions ), array_keys( $definitions ), $publish );
	}

	private function propagate_meta_value( int $source_id, string $meta_key, mixed $value, bool $delete, string $field_key, ?Field_Definition $def ): void {
		$this->apply_to_targets( $source_id, $this->targets( $source_id ), static fn( int $t, string $l ): mixed => $delete ? delete_post_meta( $t, $meta_key ) : update_post_meta( $t, $meta_key, wp_slash( null === $def ? $value : $def->map_for_target( $value, $source_id, $t, $l ) ) ), array( $field_key ), true );
	}

	/**
	 * @param array<string, int>           $targets
	 * @param callable(int, string): mixed $writer
	 * @param array<int, string>           $keys
	 */
	private function apply_to_targets( int $source_id, array $targets, callable $writer, array $keys, bool $publish ): void {
		if ( array() === $targets ) {
			return;
		}
		++$this->guard;
		try {
			foreach ( $targets as $language => $target_id ) {
				$writer( $target_id, $language );
			}
		} finally {
			--$this->guard;
		}
		if ( $publish ) {
			$this->publish_event( 'pwmlang_attachment_synchronized', $source_id, array_values( $targets ), $keys );
			$this->publish_event( 'pwmlang_object_synchronized', 'attachment', $source_id, array_values( $targets ), $keys, wp_generate_uuid4(), '' );
		}
	}

	/** @return array<string, int> */
	private function targets( int $source_id ): array {
		$post = get_post( $source_id );
		return $post instanceof WP_Post && 'attachment' === $post->post_type ? array_filter( $this->translations->get_map( $source_id )->translations(), static fn( int $id ): bool => $id !== $source_id ) : array();
	}
}
