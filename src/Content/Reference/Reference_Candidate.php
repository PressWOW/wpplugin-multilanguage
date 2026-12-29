<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content\Reference;

final readonly class Reference_Candidate {

	public function __construct( public int $object_id, public string $storage_language, public bool $available ) {}
}
