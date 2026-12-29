<?php
/**
 * Settings tab contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

interface Settings_Tab {
	public function slug(): string;
	public function label(): string;
	public function render(): void;
	public function process( string $action ): void;
}
