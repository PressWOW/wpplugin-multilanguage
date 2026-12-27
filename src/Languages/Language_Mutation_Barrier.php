<?php
/**
 * Shared language-bearing write barrier.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use RuntimeException;
use wpdb;

/**
 * Serializes ordinary language writes with final migration verification.
 */
final class Language_Mutation_Barrier {

	private const LOCK = 'pwmlang_language_mutation_barrier';

	private wpdb $wpdb;

	public function __construct( wpdb $database ) {
		$this->wpdb = $database;
	}

	/**
	 * Execute one complete language-bearing write while finalization is excluded.
	 *
	 * @template T
	 * @param callable(): T $operation Protected operation.
	 * @return T
	 */
	public function run( callable $operation ): mixed {
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::LOCK, 10 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$acquired = (int) $this->wpdb->get_var( $query );
		if ( 1 !== $acquired ) {
			throw new RuntimeException( 'Language-bearing writes are temporarily busy.' );
		}
		try {
			return $operation();
		} finally {
			$query = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $query );
		}
	}
}
