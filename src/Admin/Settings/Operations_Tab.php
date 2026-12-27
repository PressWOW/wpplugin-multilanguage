<?php
/**
 * Operations settings tab.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Admin\Operations_Status;

final class Operations_Tab implements Tab_Renderer {

	public function __construct( private Operations_Status $operations ) {}

	public function slug(): string {
		return 'operations';
	}

	public function label(): string {
		return __( 'Background Tasks', 'presswow-multilanguage' );
	}

	public function render(): void {
		$this->operations->render();
	}
}
