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

final class Context_Resolver_Test extends TestCase {

	public function test_resolution_uses_priority_order_and_rejects_invalid_explicit_language(): void {
		$resolver = $this->resolver( array( 'de', 'en', 'fr', 'it', 'nl' ), 'nl' );
		self::assertSame( array( 'de', false, 'explicit' ), $resolver->resolve( 'de', 'en', 'fr', 'it' )->to_array() );
		self::assertSame( array( 'en', false, 'folder' ), $resolver->resolve( null, 'en', 'fr', 'it' )->to_array() );
		self::assertSame( array( 'fr', false, 'admin' ), $resolver->resolve( null, null, 'fr', 'it' )->to_array() );
		self::assertSame( array( 'it', false, 'object' ), $resolver->resolve( null, null, null, 'it' )->to_array() );
		self::assertSame( array( 'nl', false, 'default' ), $resolver->resolve()->to_array() );

		$this->expectException( DomainException::class );
		$this->resolver( array( 'de' ), 'de' )->resolve( 'xx', 'de' );
	}

	public function test_scoped_context_and_query_guard_restore_nested_state_and_limit_all_queries(): void {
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
		self::assertTrue( $guard->allows_all_languages( true, false, false, false ) && $guard->allows_all_languages( false, true, false, true ) && $guard->allows_all_languages( false, false, true, true ) );
		self::assertFalse( $guard->allows_all_languages( false, false, true, false ) || $guard->allows_all_languages( false, false, false, true ) );
	}

	public function test_all_language_authorization_and_folder_precedence(): void {
		$resolver = $this->resolver();
		self::assertSame( array( null, true, 'admin' ), $resolver->resolve( null, null, 'all', 'en', array(), false, true, false, true )->to_array() );
		self::assertSame( array( 'en', false, 'folder' ), $resolver->resolve( null, 'en', 'all', 'de', array(), false, true, false, true )->to_array() );

		foreach ( array( 'all', '' ) as $explicit ) {
			$internal = $resolver->resolve( $explicit, 'en', null, null, array( 'explicit' => array( 'value' => $explicit ) ), true );
			self::assertSame( array( null, true, 'explicit' ), $internal->to_array() );
			self::assertSame( array( 'value' => $explicit ), $internal->metadata );
			self::assertSame( array( null, true, 'explicit' ), $resolver->resolve( $explicit, 'en', null, null, array(), false, true, false, true )->to_array() );
			self::assertSame( array( null, true, 'explicit' ), $resolver->resolve( $explicit, 'en', null, null, array(), false, false, true, true )->to_array() );
		}

		$unauth = array(
			array( null, null, 'all', array( false, true, false, false ) ),
			array( null, null, 'all', array( false, false, false, true ) ),
			array( null, null, 'all', array( false, false, false, false ) ),
		);
		foreach ( array( 'all', '' ) as $explicit ) {
			foreach ( array( array( false, false, false, false ), array( false, true, false, false ), array( false, false, true, false ), array( false, false, false, true ) ) as $flags ) {
				$unauth[] = array( $explicit, 'en', null, $flags );
			}
		}
		foreach ( $unauth as list( $explicit, $folder, $admin, $flags ) ) {
			try {
				$resolver->resolve( $explicit, $folder, $admin, 'de', array(), ...$flags );
				self::fail( 'Unauthorized all-language context silently fell through.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}
	}

	public function test_resolved_context_preserves_immutable_source_metadata_and_rejects_malformed(): void {
		$resolver = $this->resolver( array( 'de', 'en', 'fr', 'it', 'nl' ), 'nl' );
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

		foreach ( array( array( 'explicit' => 'not-a-map' ), array( 'explicit' => array( 'nested' => array( 'not' => 'scalar' ) ) ) ) as $bad ) {
			try {
				$resolver->resolve( 'de', null, null, null, $bad );
				self::fail( 'Malformed context metadata was accepted.' );
			} catch ( DomainException $error ) {
				self::assertNotSame( '', $error->getMessage() );
			}
		}

		$this->expectException( Error::class );
		$contexts[0]->metadata['query_var'] = 'mutation';
	}

	/** @param array<int, string> $codes Registered codes. */
	private function resolver( array $codes = array( 'de', 'en' ), string $default_code = 'de' ): Context_Resolver {
		return new Context_Resolver( static fn( string $code ): bool => in_array( $code, $codes, true ), static fn(): string => $default_code, new Query_Guard() );
	}
}
