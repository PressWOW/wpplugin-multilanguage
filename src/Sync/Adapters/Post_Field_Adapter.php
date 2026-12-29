<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use DomainException;
use RuntimeException;
use WP_Error;
use WP_Post;

/** Reads and writes an allowlisted native post or attachment field. */
final class Post_Field_Adapter implements Cache_Invalidating_Adapter {

	/** @var array<string, string> */
	private const FIELDS = array(
		'title'          => 'post_title',
		'content'        => 'post_content',
		'excerpt'        => 'post_excerpt',
		'caption'        => 'post_excerpt',
		'description'    => 'post_content',
		'mime_type'      => 'post_mime_type',
		'author'         => 'post_author',
		'status'         => 'post_status',
		'comment_status' => 'comment_status',
		'ping_status'    => 'ping_status',
		'password'       => 'post_password',
		'menu_order'     => 'menu_order',
		'parent'         => 'post_parent',
	);

	public function __construct( private string $field ) {
		if ( 'publication_date' !== $field && ! isset( self::FIELDS[ $field ] ) ) {
			throw new DomainException( 'Unsupported post field adapter.' );
		}
	}

	public function read( int $object_id ): mixed {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			throw new RuntimeException( 'The synchronized post no longer exists.' );
		}
		return 'publication_date' !== $this->field ? $post->{self::FIELDS[ $this->field ]} : array(
			'post_date'     => $post->post_date,
			'post_date_gmt' => $post->post_date_gmt,
		);
	}

	/** @return array<string, mixed> */
	public function column_values( mixed $value ): array {
		if ( 'publication_date' !== $this->field ) {
			return array( self::FIELDS[ $this->field ] => $value );
		}
		return ! is_array( $value ) || ! isset( $value['post_date'], $value['post_date_gmt'] ) ? throw new RuntimeException( 'The stored publication date is invalid.' ) : array(
			'post_date'     => (string) $value['post_date'],
			'post_date_gmt' => (string) $value['post_date_gmt'],
		);
	}

	public function write( int $object_id, mixed $value ): void {
		self::write_batch( $object_id, $this->column_values( $value ) );
	}

	/** @param array<string, mixed> $columns */
	public static function write_batch( int $object_id, array $columns ): void {
		if ( array() !== $columns && wp_update_post( wp_slash( array( 'ID' => $object_id ) + $columns ), true ) instanceof WP_Error ) {
			throw new RuntimeException( 'The synchronized post field could not be written.' );
		}
	}

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void {
		unset( $snapshot );
		clean_post_cache( $object_id );
	}
}
