<?php
/**
 * Settings tab renderer contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

interface Tab_Renderer {

	public function slug(): string;

	public function label(): string;

	public function render(): void;
}
