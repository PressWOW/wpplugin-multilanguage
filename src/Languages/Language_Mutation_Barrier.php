<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use RuntimeException;
use wpdb;

final class Language_Mutation_Barrier {

	private const LOCK = 'pwmlang_language_mutation_barrier';

	public function __construct( private wpdb $database ) {}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function run( callable $operation ): mixed {
		if ( 1 !== (int) $this->database->get_var( $this->database->prepare( 'SELECT GET_LOCK(%s, %d)', self::LOCK, 10 ) ) ) {
			throw new RuntimeException( 'Language-bearing writes are temporarily busy.' );
		}
		try {
			return $operation();
		} finally {
			$this->database->get_var( $this->database->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK ) );
		}
	}
}
