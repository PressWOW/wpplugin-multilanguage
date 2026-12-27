<?php
/**
 * Integrated metadata projector unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;

final class Metadata_Projector_Test extends TestCase {

	public function test_projects_string_leaves_recursively_without_changing_other_values(): void {
		$object   = (object) array( 'value' => '[de]Objekt[/de][en]Object[/en]' );
		$resource = stream_context_create();
		self::assertIsResource( $resource );
		$repeated = '[de]Wiederholt[/de][en]Repeated[/en]';
		$value    = array(
			'scalar' => '[de]Hallo[/de][en]Hello[/en]',
			'list'   => array(
				'[de]Eins[/de][en]One[/en]',
				array(
					'nested'   => 'Shared [de]Wert[/de][en]Value[/en]',
					'repeated' => array( $repeated, array( 'again' => $repeated ) ),
					'int'      => 7,
					'float'    => 2.5,
					'bool'     => false,
					'null'     => null,
					'object'   => $object,
					'handle'   => $resource,
				),
			),
		);

		$projector = ( new ReflectionClass( Metadata_Projector::class ) )->newInstanceWithoutConstructor();
		$property  = new ReflectionProperty( Metadata_Projector::class, 'parser' );
		$property->setValue( $projector, new Language_Tag_Parser() );
		$method = new ReflectionMethod( Metadata_Projector::class, 'project_value' );

		self::assertSame(
			array(
				'scalar' => 'Hello',
				'list'   => array(
					'One',
					array(
						'nested'   => 'Shared Value',
						'repeated' => array( 'Repeated', array( 'again' => 'Repeated' ) ),
						'int'      => 7,
						'float'    => 2.5,
						'bool'     => false,
						'null'     => null,
						'object'   => $object,
						'handle'   => $resource,
					),
				),
			),
			$method->invoke( $projector, $value, 'en', 'de', array( 'de', 'en' ) )
		);
	}
}
