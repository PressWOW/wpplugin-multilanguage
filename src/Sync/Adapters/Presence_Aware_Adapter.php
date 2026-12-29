<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

/** Distinguishes an absent row from an explicitly stored empty value. */
interface Presence_Aware_Adapter extends Field_Adapter {

	public function stored_value_exists( int $object_id ): bool;
}
