<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;

final class Attachment_Event_Lifecycle_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private const HOOKS = array( 'pwmlang_attachment_translation_created', 'pwmlang_attachment_creation_failed', 'pwmlang_attachment_synchronized' );

	public function test_created_failed_and_synchronized_payloads_publish_only_after_commit(): void {
		global $wpdb;

		$error         = new RuntimeException( 'synthetic creation failure' );
		$publisher     = $this->publisher();
		$before_commit = array();
		$events        = $this->record_actions(
			self::HOOKS,
			function () use ( $wpdb, $publisher, $error, &$before_commit ): void {
				try {
					$this->publish_sample_events( $publisher, $error );
					$before_commit = array( 'checked' => true );
					$wpdb->query( 'COMMIT' );
					After_Commit_Publications::flush_deferred( $wpdb );
				} finally {
					$wpdb->query( 'START TRANSACTION' );
				}
			}
		);

		self::assertSame( array( 'checked' => true ), $before_commit );
		self::assertSame(
			array(
				array_combine( array( 'hook', 'args' ), array( 'pwmlang_attachment_translation_created', array( 11, 12, 'en' ) ) ),
				array_combine( array( 'hook', 'args' ), array( 'pwmlang_attachment_creation_failed', array( 11, 'fr', $error ) ) ),
				array_combine( array( 'hook', 'args' ), array( 'pwmlang_attachment_synchronized', array( 11, array( 12, 13 ), array( 'metadata', 'mime_type' ) ) ) ),
			),
			$events
		);
		self::assertSame( array(), $this->record_actions( self::HOOKS, fn() => $this->publish_sample_events( $publisher, $error ) ) );
	}

	public function test_rollback_and_unknown_outcomes_never_publish_semantic_attachment_actions(): void {
		global $wpdb;

		$publisher = $this->publisher();
		$events    = $this->record_actions(
			array( 'pwmlang_attachment_translation_created', 'pwmlang_attachment_synchronized' ),
			static function () use ( $wpdb, $publisher ): void {
				try {
					$publisher->publish_event( 'pwmlang_attachment_translation_created', 1, 2, 'en' );
					$wpdb->query( 'ROLLBACK' );
					After_Commit_Publications::discard_deferred( $wpdb );
					$wpdb->query( 'START TRANSACTION' );
					$publisher->publish_event( 'pwmlang_attachment_synchronized', 1, array( 2 ), array( 'metadata' ) );
					After_Commit_Publications::finish_request();
					$wpdb->query( 'ROLLBACK' );
				} finally {
					After_Commit_Publications::discard_deferred( $wpdb );
					$wpdb->query( 'START TRANSACTION' );
				}
			}
		);

		self::assertSame( array(), $events );
	}

	public function test_throwing_attachment_observer_is_contained_and_reported(): void {
		$failures = $this->without_test_transaction(
			fn(): array => $this->with_filter(
				'pwmlang_attachment_translation_created',
				static function (): void {
					throw new RuntimeException( 'synthetic observer failure' );
				},
				fn(): array => $this->record_actions(
					array( 'pwmlang_lifecycle_observer_failed' ),
					fn() => $this->publisher()->publish_event( 'pwmlang_attachment_translation_created', 1, 2, 'en' )
				),
				10,
				3
			)
		);

		self::assertCount( 1, $failures );
		self::assertSame( 'pwmlang_attachment_translation_created', $failures[0]['args'][0] );
		self::assertInstanceOf( Throwable::class, $failures[0]['args'][1] );
		self::assertSame( 'synthetic observer failure', $failures[0]['args'][1]->getMessage() );
	}

	private function publish_sample_events( Attachment_Metadata_Synchronizer $publisher, RuntimeException $error ): void {
		$publisher->publish_event( 'pwmlang_attachment_translation_created', 11, 12, 'en' );
		$publisher->publish_event( 'pwmlang_attachment_creation_failed', 11, 'fr', $error );
		$publisher->publish_event( 'pwmlang_attachment_synchronized', 11, array( 12, 13 ), array( 'metadata', 'mime_type' ) );
	}

	private function publisher(): Attachment_Metadata_Synchronizer {
		global $wpdb;

		$languages = Test_Service_Factory::languages();
		return Explicit_Dependency_Test_Factory::attachment_metadata(
			Translation_Service_Test_Factory::posts( Explicit_Dependency_Test_Factory::posts( $wpdb ), $languages->catalog, $languages->availability, new Cache_Versions(), $wpdb ),
			null,
			$wpdb
		);
	}
}
