<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

final readonly class Translation_Language_Change {

	public function __construct( public Translation_Map $map, public string $old_language, public string $new_language, public bool $changed ) {}
}
