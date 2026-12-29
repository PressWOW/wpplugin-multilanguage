<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

final class Translation_Member_State {

	public const ACTIVE_EDITABLE      = 'active_editable';
	public const ACTIVE_VIEWABLE      = 'active_viewable';
	public const OCCUPIED_HIDDEN      = 'occupied_hidden';
	public const TRASHED              = 'trashed';
	public const STALE_MISSING_OBJECT = 'stale_missing_object';

	public static function project( bool $exists, bool $trashed, bool $editable, bool $viewable ): string {
		if ( ! $exists || $trashed ) {
			return ! $exists ? self::STALE_MISSING_OBJECT : self::TRASHED;
		}
		return $editable ? self::ACTIVE_EDITABLE : ( $viewable ? self::ACTIVE_VIEWABLE : self::OCCUPIED_HIDDEN );
	}

	public static function allows_mutation( string $state ): bool {
		return self::ACTIVE_EDITABLE === $state;
	}

	public static function discloses_object( string $state ): bool {
		return self::ACTIVE_EDITABLE === $state || self::ACTIVE_VIEWABLE === $state;
	}
}
