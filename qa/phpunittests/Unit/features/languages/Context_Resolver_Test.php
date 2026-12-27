<?php
/**
 * Language context contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;

/**
 * Verifies request priority and scope restoration.
 */
final class Context_Resolver_Test extends TestCase {

	public function test_resolution_uses_the_first_registered_language_in_priority_order(): void {
		$resolver = new Context_Resolver(
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en', 'fr', 'it', 'nl' ), true ),
			static fn(): string => 'nl',
			new Query_Guard()
		);

		self::assertSame( array( 'de', false, 'explicit' ), $resolver->resolve( 'de', 'en', 'fr', 'it' )->to_array() );
		self::assertSame( array( 'en', false, 'folder' ), $resolver->resolve( null, 'en', 'fr', 'it' )->to_array() );
		self::assertSame( array( 'fr', false, 'admin' ), $resolver->resolve( null, null, 'fr', 'it' )->to_array() );
		self::assertSame( array( 'it', false, 'object' ), $resolver->resolve( null, null, null, 'it' )->to_array() );
		self::assertSame( array( 'nl', false, 'default' ), $resolver->resolve()->to_array() );
	}

	public function test_invalid_explicit_language_is_rejected_instead_of_silently_falling_back(): void {
		$resolver = new Context_Resolver( static fn( string $code ): bool => 'de' === $code, static fn(): string => 'de', new Query_Guard() );

		$this->expectException( DomainException::class );
		$resolver->resolve( 'xx', 'de' );
	}

	public function test_scoped_context_restores_nested_and_exceptional_state(): void {
		$base   = new Language_Context( 'de', false, 'request' );
		$scope  = new Scoped_Context( $base );
		$caught = false;

		$scope->with_language(
			'en',
			function () use ( $scope, &$caught ): void {
				self::assertSame( 'en', $scope->current()->code );
				try {
					$scope->with_all_languages(
						function () use ( $scope ): void {
							self::assertTrue( $scope->current()->all_languages );
							throw new RuntimeException( 'scope test' );
						}
					);
				} catch ( RuntimeException $error ) {
					$caught = true;
				}
				self::assertSame( 'en', $scope->current()->code );
			}
		);

		self::assertTrue( $caught );
		self::assertSame( $base, $scope->current() );
	}

	public function test_query_guard_restores_nested_and_exceptional_state(): void {
		$guard = new Query_Guard();

		try {
			$guard->without_filtering(
				function () use ( $guard ): void {
					self::assertTrue( $guard->is_filtering_disabled() );
					$guard->without_filtering(
						function () use ( $guard ): void {
							self::assertTrue( $guard->is_filtering_disabled() );
						}
					);
					throw new RuntimeException( 'guard test' );
				}
			);
		} catch ( RuntimeException $error ) {
			self::assertSame( 'guard test', $error->getMessage() );
		}

		self::assertFalse( $guard->is_filtering_disabled() );
	}

	public function test_all_language_query_is_limited_to_trusted_editing_contexts(): void {
		$guard = new Query_Guard();

		self::assertTrue( $guard->allows_all_languages( true, false, false, false ) );
		self::assertTrue( $guard->allows_all_languages( false, true, false, true ) );
		self::assertTrue( $guard->allows_all_languages( false, false, true, true ) );
		self::assertFalse( $guard->allows_all_languages( false, false, true, false ) );
		self::assertFalse( $guard->allows_all_languages( false, false, false, true ) );
	}

	public function test_authorized_admin_all_context_is_explicit_and_unauthorized_all_is_rejected(): void {
		$resolver = new Context_Resolver(
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en' ), true ),
			static fn(): string => 'de',
			new Query_Guard()
		);

		$context = $resolver->resolve( null, null, 'all', 'en', array(), false, true, false, true );
		self::assertSame( array( null, true, 'admin' ), $context->to_array() );

		foreach (
			array(
				array( false, true, false, false ),
				array( false, false, false, true ),
				array( false, false, false, false ),
			) as $authorization
		) {
			try {
				$resolver->resolve( null, null, 'all', 'en', array(), ...$authorization );
				self::fail( 'An unauthorized all-language context silently fell through.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_explicit_all_and_empty_require_an_authorized_editing_boundary(): void {
		$resolver = new Context_Resolver(
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en' ), true ),
			static fn(): string => 'de',
			new Query_Guard()
		);

		foreach ( array( 'all', '' ) as $explicit ) {
			$internal = $resolver->resolve( $explicit, 'en', null, null, array( 'explicit' => array( 'value' => $explicit ) ), true );
			self::assertSame( array( null, true, 'explicit' ), $internal->to_array() );
			self::assertSame( array( 'value' => $explicit ), $internal->metadata );

			$admin = $resolver->resolve( $explicit, 'en', null, null, array(), false, true, false, true );
			self::assertSame( array( null, true, 'explicit' ), $admin->to_array() );

			$rest = $resolver->resolve( $explicit, 'en', null, null, array(), false, false, true, true );
			self::assertSame( array( null, true, 'explicit' ), $rest->to_array() );

			foreach (
				array(
					array( false, false, false, false ),
					array( false, true, false, false ),
					array( false, false, true, false ),
					array( false, false, false, true ),
				) as $authorization
			) {
				try {
					$resolver->resolve( $explicit, 'en', null, 'de', array(), ...$authorization );
					self::fail( 'An unauthorized explicit all-language value silently fell through.' );
				} catch ( DomainException $error ) {
					self::assertNotSame( '', $error->getMessage() );
				}
			}
		}
	}

	public function test_folder_context_outranks_remembered_admin_all(): void {
		$resolver = new Context_Resolver(
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en' ), true ),
			static fn(): string => 'de',
			new Query_Guard()
		);

		$context = $resolver->resolve( null, 'en', 'all', 'de', array(), false, true, false, true );

		self::assertSame( array( 'en', false, 'folder' ), $context->to_array() );
	}

	public function test_resolved_context_preserves_immutable_source_metadata(): void {
		$resolver = new Context_Resolver(
			static fn( string $code ): bool => in_array( $code, array( 'de', 'en', 'fr', 'it', 'nl' ), true ),
			static fn(): string => 'nl',
			new Query_Guard()
		);
		$metadata = array(
			'explicit' => array( 'query_var' => 'language' ),
			'folder'   => array( 'segment' => 'en' ),
			'admin'    => array( 'user_id' => 7 ),
			'object'   => array( 'object_id' => 42 ),
			'default'  => array( 'fallback' => true ),
		);

		$contexts = array(
			$resolver->resolve( 'de', 'en', 'fr', 'it', $metadata ),
			$resolver->resolve( null, 'en', 'fr', 'it', $metadata ),
			$resolver->resolve( null, null, 'fr', 'it', $metadata ),
			$resolver->resolve( null, null, null, 'it', $metadata ),
			$resolver->resolve( null, null, null, null, $metadata ),
		);

		foreach ( array_values( $metadata ) as $index => $expected ) {
			self::assertSame( $expected, $contexts[ $index ]->metadata );
		}

		$metadata['explicit']['query_var'] = 'changed';
		self::assertSame( 'language', $contexts[0]->metadata['query_var'] );

		$this->expectException( Error::class );
		$contexts[0]->metadata['query_var'] = 'mutation';
	}

	public function test_context_rejects_non_scalar_or_malformed_source_metadata(): void {
		$resolver = new Context_Resolver( static fn( string $code ): bool => 'de' === $code, static fn(): string => 'de', new Query_Guard() );

		foreach (
			array(
				array( 'explicit' => 'not-a-map' ),
				array( 'explicit' => array( 'nested' => array( 'not' => 'scalar' ) ) ),
			) as $metadata
		) {
			try {
				$resolver->resolve( 'de', null, null, null, $metadata );
				self::fail( 'Malformed context metadata was accepted.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}
}
