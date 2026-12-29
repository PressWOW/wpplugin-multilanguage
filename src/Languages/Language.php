<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

final readonly class Language {

	public function __construct(
		public string $code,
		public string $locale,
		public string $name,
		public string $native_name,
		public string $direction,
		public int $position,
		public bool $active,
		public string $flag
	) {}

	/** @return array{code: string, locale: string, name: string, native_name: string, direction: string, position: int, active: bool, flag: string} */
	public function to_array(): array {
		return array(
			'code'        => $this->code,
			'locale'      => $this->locale,
			'name'        => $this->name,
			'native_name' => $this->native_name,
			'direction'   => $this->direction,
			'position'    => $this->position,
			'active'      => $this->active,
			'flag'        => $this->flag,
		);
	}
}
