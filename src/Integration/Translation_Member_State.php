<?php
/**
 * Derived translation-member lifecycle state.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

/** Projects storage, lifecycle, visibility, and capability facts to one stable state. */
final class Translation_Member_State {

	public const ACTIVE_EDITABLE      = 'active_editable';
	public const ACTIVE_VIEWABLE      = 'active_viewable';
	public const OCCUPIED_HIDDEN      = 'occupied_hidden';
	public const TRASHED              = 'trashed';
	public const STALE_MISSING_OBJECT = 'stale_missing_object';

	public static function project( bool $exists, bool $trashed, bool $editable, bool $viewable ): string {
		if ( ! $exists ) {
			return self::STALE_MISSING_OBJECT;
		}
		if ( $trashed ) {
			return self::TRASHED;
		}
		if ( $editable ) {
			return self::ACTIVE_EDITABLE;
		}

		return $viewable ? self::ACTIVE_VIEWABLE : self::OCCUPIED_HIDDEN;
	}

	public static function allows_mutation( string $state ): bool {
		return self::ACTIVE_EDITABLE === $state;
	}

	public static function discloses_object( string $state ): bool {
		return in_array( $state, array( self::ACTIVE_EDITABLE, self::ACTIVE_VIEWABLE ), true );
	}
}
