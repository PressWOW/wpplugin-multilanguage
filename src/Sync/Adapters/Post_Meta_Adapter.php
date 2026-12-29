<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Convenience wrapper over Meta_Adapter for post metadata. */
final class Post_Meta_Adapter extends Meta_Adapter {

	public function __construct( string $meta_key ) {
		parent::__construct( 'post', $meta_key );
	}
}
