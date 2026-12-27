<?php
/**
 * Settings tab action contract.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

interface Tab_Action_Handler {

	public function process( string $action ): void;
}
