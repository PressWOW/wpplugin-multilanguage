<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Reads and writes one canonical synchronization field value. */
interface Field_Adapter {

	public function read( int $object_id ): mixed;

	public function write( int $object_id, mixed $value ): void;
}
