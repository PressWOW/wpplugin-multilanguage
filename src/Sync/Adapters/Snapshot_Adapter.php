<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Supports exact state capture and non-transactional restoration. */
interface Snapshot_Adapter extends Field_Adapter {

	public function snapshot( int $object_id ): mixed;

	public function snapshot_matches( int $object_id, mixed $snapshot ): bool;

	public function restore( int $object_id, mixed $snapshot ): void;
}
