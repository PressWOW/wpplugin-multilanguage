<?php
/**
 * Staged language mutation state tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_View;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use wpdb;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Language_Mutation_State_Test extends TestCase {

	public function test_staged_view_enforces_aliases_freezing_and_deletion_reservations(): void {
		$code_mut = static fn( string $state ): array => array(
			'en' => array(
				'state'       => $state,
				'target_code' => 'gb',
			),
		);
		$changing = new Language_Mutation_View( $this->settings( $code_mut( 'changing' ), false ) );
		self::assertSame( 'en', $changing->canonical_code( 'gb' ) );
		self::assertSame( array( 'en', 'gb' ), $changing->storage_codes( 'gb' ) );
		self::assertTrue( $changing->target_is_reserved( 'gb' ) && $changing->codes_match( 'en', 'gb' ) && $changing->accepts_content_writes( 'en' ) && $changing->is_frozen( 'gb' ) );
		self::assertFalse( $changing->accepts_content_writes( 'de' ) );
		self::assertSame( array( 'en' => 22 ), $changing->canonicalize_map( array( 'gb' => 22 ) ) );

		$finalizing = new Language_Mutation_View( $this->settings( $code_mut( 'finalizing' ) ) );
		self::assertFalse( $finalizing->accepts_content_writes( 'en' ) );
		self::assertSame( 'en', $finalizing->canonical_code( 'gb' ) );
		self::assertSame( array( 'en', 'gb' ), $finalizing->storage_codes( 'en' ) );

		$deleting = new Language_Mutation_View(
			$this->settings(
				array(
					'de' => array(
						'state'            => 'deleting',
						'replacement_code' => 'en',
						'prior_active'     => true,
					),
				),
				false
			)
		);
		self::assertTrue( $deleting->is_deleting( 'de' ) && $deleting->replacement_is_reserved( 'en' ) );
		self::assertFalse( $deleting->accepts_content_writes( 'de' ) );
		self::assertSame( array( 'de' ), $deleting->storage_codes( 'de' ) );
	}

	public function test_code_change_transitions_publish_the_target_and_retire_the_source(): void {
		list( $commands, $repository ) = $this->commands_with_settings( $this->settings( array() ) );
		$commands->plan_code_change( 'en', 'gb', 'code-job' );
		self::assertSame( 'changing', $commands->mutation( 'en' )['state'] ?? null );

		$commands->prepare_code_finalization( 'en', 'gb' );
		self::assertFalse( ( new Language_Mutation_View( $repository->read() ) )->accepts_content_writes( 'en' ) );

		$commands->finalize_code_change( 'en', 'gb' );
		$persisted = $repository->read();
		self::assertArrayNotHasKey( 'en', $persisted['languages'] );
		self::assertSame( array( 'gb', 'gb', array( 'en' ), array() ), array( $persisted['languages']['gb']['code'] ?? null, $persisted['default_language'], $persisted['retired_language_codes'], $commands->mutations() ) );
	}

	public function test_deletion_cancellation_and_idempotent_finalization(): void {
		list( $commands, $repository ) = $this->commands_with_settings( $this->settings( array() ) );
		$commands->plan_delete( 'de', 'en', 'delete-job' );
		self::assertFalse( $repository->read()['languages']['de']['active'] );
		$commands->cancel( 'de' );

		$checked = array();
		$this->with_activation_filter(
			static function ( bool $allowed, string $code ) use ( &$checked ): bool {
				$checked[] = array( $code, $allowed );
				return $allowed;
			},
			static function () use ( $commands ): void {
				$commands->finalize_cancellation( 'de' );
			}
		);
		self::assertTrue( $repository->read()['languages']['de']['active'] );
		self::assertSame( array( array( 'de', true ) ), $checked );
		self::assertNull( $commands->mutation( 'de' ) );

		$commands->plan_delete( 'de', 'en', 'delete-job' );
		self::assertTrue( ( new Language_Mutation_View( $repository->read() ) )->is_deleting( 'de' ) );
		$commands->finalize_deletion( 'de', 'en' );
		self::assertArrayNotHasKey( 'de', $repository->read()['languages'] );
		self::assertNull( $commands->mutation( 'de' ) );
		$commands->finalize_deletion( 'de', 'en' );
		self::assertArrayNotHasKey( 'de', $repository->read()['languages'] );

		$this->expectException( DomainException::class );
		$commands->finalize_deletion( 'en', 'de' );
	}

	/** @return array{Language_Mutation_Commands, Settings_Repository} */
	private function commands_with_settings( array $initial ): array {
		$repository = new Settings_Repository( $this->in_memory_options_wpdb( $initial ) );
		return array( new Language_Mutation_Commands( \pwmlang_unit_language_validator(), $repository, new Multilingual_Settings_Validator() ), $repository );
	}

	private function with_activation_filter( callable $filter, callable $callback ): void {
		$hook = 'pwmlang_allow_language_activation';
		if ( function_exists( 'add_filter' ) ) {
			add_filter( $hook, $filter, 10, 2 );
			try {
				$callback();
			} finally {
				remove_filter( $hook, $filter, 10 );
			}
			return;
		}
		$previous                                 = $GLOBALS['pwmlang_unit_filters'][ $hook ] ?? null;
		$GLOBALS['pwmlang_unit_filters'][ $hook ] = $filter;
		try {
			$callback();
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['pwmlang_unit_filters'][ $hook ] );
			} else {
				$GLOBALS['pwmlang_unit_filters'][ $hook ] = $previous;
			}
		}
	}

	/** @return array<string, mixed> */
	private function settings( array $mutations, bool $de_active = true ): array {
		$lang = static fn( string $code, bool $active ): array => array(
			'code'   => $code,
			'active' => $active,
		);
		return array(
			'languages'              => array(
				'en' => $lang( 'en', true ),
				'de' => $lang( 'de', $de_active ),
			),
			'default_language'       => 'en',
			'language_mutations'     => $mutations,
			'retired_language_codes' => array(),
		);
	}

	private function in_memory_options_wpdb( array $initial ): wpdb {
		return new class( (string) maybe_serialize( $initial ) ) extends wpdb {
			private ?array $pending_write = null;

			public function __construct( private ?string $raw ) {}

			public function prepare( $query, ...$args ): string {
				$sql                 = (string) $query;
				$this->pending_write = null;
				if ( str_starts_with( $sql, 'UPDATE ' ) ) {
					$this->pending_write = array( 'update', (string) ( $args[1] ?? '' ), (string) ( $args[4] ?? '' ) );
				} elseif ( str_starts_with( $sql, 'INSERT IGNORE ' ) ) {
					$this->pending_write = array( 'insert', (string) ( $args[2] ?? '' ), null );
				}
				return $sql;
			}

			public function get_row( $query = null, $output = ARRAY_A, $y = 0 ): ?array {
				unset( $query, $output, $y );
				if ( null === $this->raw ) {
					return null;
				}
				return array(
					'option_value' => $this->raw,
					'autoload'     => 'off',
				);
			}

			public function query( $query ): int {
				unset( $query );
				$write               = $this->pending_write;
				$this->pending_write = null;
				if ( null === $write || ( 'insert' === $write[0] && null !== $this->raw ) || ( 'update' === $write[0] && $write[2] !== $this->raw ) ) {
					return 0;
				}
				$this->raw = $write[1];
				return 1;
			}
		};
	}
}
