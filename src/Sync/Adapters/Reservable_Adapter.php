<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Participates in target-level sorted lock discovery, activation, and release. */
interface Reservable_Adapter extends Snapshot_Adapter, Cache_Invalidating_Adapter {

	/** @return array{snapshot: mixed, keys: array<int, string>} */
	public function prepare_snapshot_reservation( int $object_id, mixed $planned_value ): array;

	/** @param array<int, string> $reserved_keys */
	public function activate_snapshot_reservation( int $object_id, array $reserved_keys ): void;

	public function release_snapshot( int $object_id, mixed $snapshot ): void;
}
