<?php
/**
 * Attachment lifecycle action contract tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;

/**
 * Freezes payloads, durability timing, and observer containment.
 */
final class Attachment_Event_Lifecycle_Integration_Test extends WP_UnitTestCase {

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		After_Commit_Publications::discard_deferred( $wpdb );
	}

	public function tear_down(): void {
		global $wpdb;
		After_Commit_Publications::discard_deferred( $wpdb );
		parent::tear_down();
	}

	public function test_created_failed_and_synchronized_payloads_publish_only_after_commit(): void {
		global $wpdb;
		$events    = array();
		$error     = new RuntimeException( 'synthetic creation failure' );
		$created   = static function ( int $source, int $target, string $language ) use ( &$events ): void {
			$events[] = array( 'created', $source, $target, $language );
		};
		$failed    = static function ( int $source, string $language, Throwable $failure ) use ( &$events ): void {
			$events[] = array( 'failed', $source, $language, $failure );
		};
		$synced    = static function ( int $source, array $targets, array $fields ) use ( &$events ): void {
			$events[] = array( 'synchronized', $source, $targets, $fields );
		};
		$publisher = $this->publisher();
		add_action( 'pwmlang_attachment_translation_created', $created, 10, 3 );
		add_action( 'pwmlang_attachment_creation_failed', $failed, 10, 3 );
		add_action( 'pwmlang_attachment_synchronized', $synced, 10, 3 );
		try {
			$publisher->publish_event( 'pwmlang_attachment_translation_created', 11, 12, 'en' );
			$publisher->publish_event( 'pwmlang_attachment_creation_failed', 11, 'fr', $error );
			$publisher->publish_event( 'pwmlang_attachment_synchronized', 11, array( 12, 13 ), array( 'metadata', 'mime_type' ) );
			self::assertSame( array(), $events );

			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			self::assertSame(
				array(
					array( 'created', 11, 12, 'en' ),
					array( 'failed', 11, 'fr', $error ),
					array( 'synchronized', 11, array( 12, 13 ), array( 'metadata', 'mime_type' ) ),
				),
				$events
			);
		} finally {
			remove_action( 'pwmlang_attachment_translation_created', $created, 10 );
			remove_action( 'pwmlang_attachment_creation_failed', $failed, 10 );
			remove_action( 'pwmlang_attachment_synchronized', $synced, 10 );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_rollback_and_unknown_outcomes_never_publish_semantic_attachment_actions(): void {
		global $wpdb;
		$events   = array();
		$listener = static function () use ( &$events ): void {
			$events[] = current_action();
		};
		add_action( 'pwmlang_attachment_translation_created', $listener, 10, 3 );
		add_action( 'pwmlang_attachment_synchronized', $listener, 10, 3 );
		$publisher = $this->publisher();
		try {
			$publisher->publish_event( 'pwmlang_attachment_translation_created', 1, 2, 'en' );
			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
			self::assertSame( array(), $events );

			$wpdb->query( 'START TRANSACTION' );
			$publisher->publish_event( 'pwmlang_attachment_synchronized', 1, array( 2 ), array( 'metadata' ) );
			After_Commit_Publications::finish_request();
			$wpdb->query( 'ROLLBACK' );
			self::assertSame( array(), $events );
		} finally {
			remove_action( 'pwmlang_attachment_translation_created', $listener, 10 );
			remove_action( 'pwmlang_attachment_synchronized', $listener, 10 );
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_throwing_attachment_observer_is_contained_and_reported(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$failures = array();
		$throwing = static function (): void {
			throw new RuntimeException( 'synthetic observer failure' );
		};
		$failed   = static function ( string $hook, Throwable $error ) use ( &$failures ): void {
			$failures[] = array( $hook, $error->getMessage() );
		};
		add_action( 'pwmlang_attachment_translation_created', $throwing, 10, 3 );
		add_action( 'pwmlang_lifecycle_observer_failed', $failed, 10, 2 );
		try {
			$this->publisher()->publish_event( 'pwmlang_attachment_translation_created', 1, 2, 'en' );
			self::assertSame(
				array( array( 'pwmlang_attachment_translation_created', 'synthetic observer failure' ) ),
				$failures
			);
		} finally {
			remove_action( 'pwmlang_attachment_translation_created', $throwing, 10 );
			remove_action( 'pwmlang_lifecycle_observer_failed', $failed, 10 );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	private function publisher(): Attachment_Metadata_Synchronizer {
		global $wpdb;

		$languages    = Test_Service_Factory::languages();
		$translations = Translation_Service_Test_Factory::posts(
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$languages->catalog,
			$languages->availability,
			new Cache_Versions(),
			$wpdb
		);

		return new Attachment_Metadata_Synchronizer(
			$translations,
			new Attachment_Field_Registry(),
			$wpdb
		);
	}
}
