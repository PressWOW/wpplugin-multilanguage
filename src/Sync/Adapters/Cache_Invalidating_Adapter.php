<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Clears object caches after transactional or savepoint rollback. */
interface Cache_Invalidating_Adapter extends Field_Adapter {

	public function invalidate_snapshot_cache( int $object_id, mixed $snapshot ): void;
}
