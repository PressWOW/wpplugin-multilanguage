<?php
/**
 * Integrated metadata projector unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Metadata_Projector_Test extends TestCase {

	public function test_projects_string_leaves_recursively_without_changing_other_values(): void {
		$object   = (object) array( 'value' => '[de]Objekt[/de][en]Object[/en]' );
		$resource = stream_context_create();
		self::assertIsResource( $resource );
		$repeated = '[de]Wiederholt[/de][en]Repeated[/en]';
		$leaf     = static fn( string $nested, string $rep ): array => array(
			'nested'   => $nested,
			'repeated' => array( $rep, array( 'again' => $rep ) ),
			'int'      => 7,
			'float'    => 2.5,
			'bool'     => false,
			'null'     => null,
			'object'   => $object,
			'handle'   => $resource,
		);

		$settings  = pwmlang_unit_settings_repository();
		$projector = new Metadata_Projector(
			new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), $settings ),
			new Language_Catalog( pwmlang_unit_language_validator(), $settings ),
			new Scoped_Context( new Language_Context( 'en', false, 'request' ) ),
			new Language_Tag_Parser(),
			new Projection_Context()
		);

		self::assertSame(
			array(
				'scalar' => 'Hello',
				'list'   => array( 'One', $leaf( 'Shared Value', 'Repeated' ) ),
			),
			$projector->project_value(
				array(
					'scalar' => '[de]Hallo[/de][en]Hello[/en]',
					'list'   => array( '[de]Eins[/de][en]One[/en]', $leaf( 'Shared [de]Wert[/de][en]Value[/en]', $repeated ) ),
				),
				'en',
				'de',
				array( 'de', 'en' )
			)
		);
	}
}
