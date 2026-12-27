<?php
/**
 * Translation mutation authorization failure.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use RuntimeException;

/**
 * Signals that the authoritative, barrier-owned member set was not editable.
 */
final class Translation_Authorization extends RuntimeException {}
