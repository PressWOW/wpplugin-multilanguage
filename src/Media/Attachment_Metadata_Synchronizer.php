<?php
/**
 * Shared attachment metadata synchronization, revision tracking, and event publication.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Media;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use RuntimeException;
use Throwable;
use WP_Post;
use wpdb;

/**
 * Keeps selected attachment fields identical without touching physical files.
 */
final class Attachment_Metadata_Synchronizer implements Hookable {

	public const REVISION_META_KEY = '_pwmlang_attachment_revision';

	private const REVISION_OPTION = 'pwmlang_attachment_revision';

	private static int $event_sequence = 0;

	private int $guard = 0;

	private Transaction $transaction;

	private After_Commit_Publications $publications;

	/**
	 * Attachments inside core permanent deletion.
	 *
	 * @var array<int, true>
	 */
	private array $deleting = array();

	public function __construct(
		private Post_Translations $translations,
		private Attachment_Field_Registry $fields,
		private wpdb $wpdb,
		?Transaction $transaction = null,
		?After_Commit_Publications $publications = null
	) {
		$this->transaction  = $transaction ?? new Transaction( $wpdb );
		$this->publications = $publications ?? new After_Commit_Publications( $wpdb, $this->transaction );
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

	/**
	 * Initialize one member from the latest source values.
	 */
	public function initialize( int $source_id, int $target_id, string $language ): void {
		$definitions = $this->fields->copy_fields() + $this->fields->linked_fields();
		$this->guarded(
			function () use ( $definitions, $source_id, $target_id, $language ): void {
				foreach ( $definitions as $definition ) {
					$value = $definition->read( $source_id );
					$value = $definition->map_for_target( $value, $source_id, $target_id, $language );
					$definition->write( $target_id, $value );
				}
			}
		);
	}

	public function touch_revision( int $attachment_id ): int {
		$name  = 'pwmlang_attachment_revision_' . md5( $this->wpdb->prefix );
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			throw new RuntimeException( 'The attachment revision is busy.' );
		}

		try {
			$read = $this->wpdb->prepare(
				'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
				$this->wpdb->options,
				self::REVISION_OPTION
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$revision = max( 0, (int) $this->wpdb->get_var( $read ) ) + 1;
			$write    = $this->wpdb->prepare(
				'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)
				ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
				$this->wpdb->options,
				self::REVISION_OPTION,
				(string) $revision,
				'off'
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $write ) ) {
				throw new RuntimeException( 'The attachment revision could not be persisted.' );
			}

			update_post_meta( $attachment_id, self::REVISION_META_KEY, $revision );
			wp_cache_delete( self::REVISION_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );

			return $revision;
		} finally {
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
	}

	public function revision( int $attachment_id ): int {
		return max( 0, (int) get_post_meta( $attachment_id, self::REVISION_META_KEY, true ) );
	}

	/**
	 * Publish one attachment lifecycle event only after caller-owned transactions commit.
	 */
	public function publish_event( string $hook, mixed ...$arguments ): void {
		$callback = static function () use ( $hook, $arguments ): void {
			try {
				/**
				 * Fires a documented attachment lifecycle action.
				 *
				 * Allowed hook names and their frozen argument lists are documented
				 * in integration.md.
				 *
				 * @param mixed ...$arguments Frozen attachment event arguments.
				 */
				do_action( $hook, ...array_values( $arguments ) );
			} catch ( Throwable $error ) {
				try {
					/**
					 * Fires when a lifecycle observer throws after a durable mutation.
					 *
					 * @param string    $hook  Failed lifecycle hook.
					 * @param Throwable $error Observer failure.
					 */
					do_action( 'pwmlang_lifecycle_observer_failed', $hook, $error );
				} catch ( Throwable ) {
					return;
				}
			}
		};

		if ( $this->transaction->is_active() ) {
			++self::$event_sequence;
			$this->publications->defer_semantic(
				'attachment-event:' . self::$event_sequence,
				$callback
			);
			return;
		}

		$callback();
	}

	public function meta_changed( mixed $meta_id, mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		unset( $meta_id );
		if ( ! is_numeric( $object_id ) || ! is_string( $meta_key ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( 0 < $this->guard || isset( $this->deleting[ $object_id ] ) || 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}
		if ( in_array( $meta_key, $this->registered_meta_keys(), true ) ) {
			$this->touch_revision( $object_id );
		}
		if ( ! in_array( $meta_key, $this->linked_meta_keys(), true ) ) {
			return;
		}
		$this->propagate_meta_value( $object_id, $meta_key, $meta_value, false );
	}

	public function meta_deleted( mixed $meta_ids, mixed $object_id = 0, mixed $meta_key = '', mixed $meta_value = null ): void {
		unset( $meta_ids, $meta_value );
		if ( ! is_numeric( $object_id ) || ! is_string( $meta_key ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( 0 < $this->guard || isset( $this->deleting[ $object_id ] ) || 'attachment' !== get_post_type( $object_id ) ) {
			return;
		}
		if ( in_array( $meta_key, $this->registered_meta_keys(), true ) ) {
			$this->touch_revision( $object_id );
		}
		if ( ! in_array( $meta_key, $this->linked_meta_keys(), true ) ) {
			return;
		}
		$this->propagate_meta_value( $object_id, $meta_key, '', true );
	}

	public function post_saved( mixed $post_id, mixed $post = null, mixed $update = false, mixed $post_before = null ): void {
		unset( $post_before );
		if ( ! is_numeric( $post_id ) || ! $post instanceof WP_Post || 0 < $this->guard || 'attachment' !== $post->post_type ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( $update ) {
			$this->touch_revision( $post_id );
		}

		$meta_keys   = array_fill_keys( $this->linked_meta_keys(), true );
		$definitions = array_filter(
			$this->fields->linked_fields(),
			fn( Field_Definition $definition ): bool => ! isset( $meta_keys[ $this->fields->meta_key( $definition->key() ) ?? '' ] )
		);
		if ( array() === $definitions ) {
			return;
		}

		$targets = $this->targets( $post_id );
		$this->guarded(
			function () use ( $definitions, $post_id, $targets ): void {
				foreach ( $targets as $language => $target_id ) {
					foreach ( $definitions as $definition ) {
						$value = $definition->map_for_target(
							$definition->read( $post_id ),
							$post_id,
							$target_id,
							$language
						);
						$definition->write( $target_id, $value );
					}
				}
			}
		);
		$this->publish( $post_id, array_values( $targets ), array_keys( $definitions ) );
	}

	public function attachment_saved( mixed $post_id, mixed $post_after = null, mixed $post_before = null ): void {
		$this->post_saved( $post_id, $post_after, true, $post_before );
	}

	public function deletion_started( mixed $attachment_id ): void {
		if ( is_numeric( $attachment_id ) ) {
			$this->deleting[ (int) $attachment_id ] = true;
		}
	}

	public function deletion_finished( mixed $post_id, mixed $post = null ): void {
		if ( is_numeric( $post_id ) && $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			unset( $this->deleting[ (int) $post_id ] );
		}
	}

	/**
	 * Explicit physical-edit completion seam.
	 *
	 * @param array<string, mixed> $metadata Final generated metadata.
	 */
	public function synchronize_physical_edit( int $source_id, array $metadata ): void {
		update_post_meta( $source_id, '_wp_attachment_metadata', wp_slash( $metadata ) );
		foreach ( array( '_wp_attached_file', '_wp_original_image', '_wp_attachment_backup_sizes' ) as $key ) {
			if ( metadata_exists( 'post', $source_id, $key ) ) {
				$this->propagate_meta_value( $source_id, $key, get_post_meta( $source_id, $key, true ), false );
			}
		}
		$post = get_post( $source_id );
		if ( $post instanceof WP_Post ) {
			$this->post_saved( $source_id, $post, true, null );
		}
	}

	private function propagate_meta_value( int $source_id, string $meta_key, mixed $value, bool $delete ): void {
		$targets = $this->targets( $source_id );
		if ( array() === $targets ) {
			return;
		}
		$definition = $this->definition_for_meta_key( $meta_key );
		$this->guarded(
			static function () use ( $targets, $meta_key, $value, $delete, $definition, $source_id ): void {
				foreach ( $targets as $language => $target_id ) {
					if ( $delete ) {
						delete_post_meta( $target_id, $meta_key );
					} else {
						$target_value = null === $definition
							? $value
							: $definition->map_for_target( $value, $source_id, $target_id, $language );
						update_post_meta( $target_id, $meta_key, wp_slash( $target_value ) );
					}
				}
			}
		);
		$this->publish( $source_id, array_values( $targets ), array( $this->field_key( $meta_key ) ) );
	}

	private function definition_for_meta_key( string $meta_key ): ?Field_Definition {
		foreach ( $this->fields->available() as $definition ) {
			if ( $meta_key === $this->fields->meta_key( $definition->key() ) ) {
				return $definition;
			}
		}

		return null;
	}

	/**
	 * @return array<string, int>
	 */
	private function targets( int $source_id ): array {
		$post = get_post( $source_id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return array();
		}
		$members = $this->translations->get_map( $source_id )->translations();
		foreach ( $members as $language => $member_id ) {
			if ( $source_id === $member_id ) {
				unset( $members[ $language ] );
			}
		}

		return $members;
	}

	/**
	 * @return array<int, string>
	 */
	private function linked_meta_keys(): array {
		$keys = array();
		foreach ( $this->fields->linked_fields() as $definition ) {
			$key = $this->fields->meta_key( $definition->key() );
			if ( null !== $key ) {
				$keys[] = $key;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * @return array<int, string>
	 */
	private function registered_meta_keys(): array {
		$keys = array();
		foreach ( $this->fields->available() as $definition ) {
			$key = $this->fields->meta_key( $definition->key() );
			if ( null !== $key ) {
				$keys[] = $key;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	private function field_key( string $meta_key ): string {
		foreach ( $this->fields->available() as $key => $definition ) {
			unset( $definition );
			if ( $meta_key === $this->fields->meta_key( $key ) ) {
				return $key;
			}
		}

		return $meta_key;
	}

	private function guarded( callable $callback ): void {
		++$this->guard;
		try {
			$callback();
		} finally {
			--$this->guard;
		}
	}

	/**
	 * @param array<int, int>    $targets Target IDs.
	 * @param array<int, string> $keys Field keys.
	 */
	private function publish( int $source, array $targets, array $keys ): void {
		if ( array() === $targets ) {
			return;
		}
		$operation_id = wp_generate_uuid4();
		$this->publish_event( 'pwmlang_attachment_synchronized', $source, $targets, $keys );
		$this->publish_event(
			'pwmlang_object_synchronized',
			'attachment',
			$source,
			$targets,
			$keys,
			$operation_id
		);
	}
}
