<?php
/**
 * Synchronization metadata deny policy.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use DomainException;

/**
 * Prevents lifecycle, revision, edit-lock, and plugin state from registration.
 */
final class Meta_Key_Policy {

	/**
	 * Reserved exact WordPress post metadata.
	 *
	 * @var array<int, string>
	 */
	private const POST_KEYS = array(
		'_edit_lock',
		'_edit_last',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_wp_old_slug',
		'_wp_last_revision_id',
	);

	public static function allowed( string $meta_key, string $object_kind ): bool {
		if ( '' === $meta_key || str_starts_with( $meta_key, '_pwmlang_' ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^_wp_(?:autosave|revision)(?:_|$)/D', $meta_key ) ) {
			return false;
		}

		return 'term' === $object_kind || ! in_array( $meta_key, self::POST_KEYS, true );
	}

	public static function assert_allowed( string $meta_key, string $object_kind ): void {
		if ( ! self::allowed( $meta_key, $object_kind ) ) {
			throw new DomainException( 'Lifecycle and internal metadata cannot be synchronized.' );
		}
	}

	public static function field_key_allowed( string $field_key ): bool {
		return ! in_array(
			$field_key,
			array(
				'guid',
				'trash',
				'deletion',
				'autosave',
				'revision',
				'modified',
				'modified_date',
				'edit_lock',
				'edit_last',
			),
			true
		);
	}
}
