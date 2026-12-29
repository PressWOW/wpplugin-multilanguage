<?php
/**
 * Plugin composition-root integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Bootstrap\Runtime_Module;
use PressWOW\MultiLanguage\Bootstrap\Service_Group;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;

final class Plugin_Composition_Integration_Test extends Integration_Test_Case {

	public function test_fresh_composition_defers_non_always_audience_groups(): void {
		global $wpdb;

		$fresh     = ( new Runtime_Module() )->compose( $wpdb );
		$audiences = array();
		$excluded  = array( Service_Group::JOBS, Service_Group::ADMIN, Service_Group::REST );
		set_current_screen( 'front' );
		foreach ( $fresh->service_groups as $group ) {
			$audiences[] = $group->audience;
			self::assertSame( Service_Group::ALWAYS === $group->audience, $group->is_resolved(), "Unexpected resolution state for {$group->audience}." );
			if ( Service_Group::ALWAYS === $group->audience || Service_Group::FRONTEND === $group->audience ) {
				self::assertTrue( $group->applies_to_current_request() );
			} elseif ( in_array( $group->audience, $excluded, true ) ) {
				self::assertFalse( $group->applies_to_current_request(), "Expected {$group->audience} group to be excluded on public frontend requests." );
			}
		}
		self::assertSame( array(), array_diff( array( Service_Group::ALWAYS, Service_Group::FRONTEND, Service_Group::JOBS, Service_Group::ADMIN, Service_Group::REST ), $audiences ) );
		foreach ( $fresh->service_groups as $group ) {
			foreach ( $group->services() as $service ) {
				self::assertInstanceOf( Hookable::class, $service );
			}
			self::assertTrue( $group->is_resolved() );
		}
	}

	public function test_runtime_preserves_template_redirect_order_shortcode_and_clean_init_hooks(): void {
		global $wp_filter;

		self::assertTrue( shortcode_exists( 'translation-url' ) );
		$redirect = $this->hook_callbacks( $wp_filter['template_redirect'] ?? null );
		self::assertSame( 0, $redirect[ Request_Router::class . '::dispatch' ] ?? null );
		self::assertSame( 10, $redirect[ Translation_URL_Token_Buffer::class . '::start' ] ?? null );
		$init_callbacks = array_keys( $this->hook_callbacks( $wp_filter['init'] ?? null ) );
		foreach ( array( Schema::class, Attachment_Reference_Index::class, Linked_Mode_Transitioner::class, Job_Runner::class, Attachment_Reference_Backfill_Handler::class ) as $excluded ) {
			foreach ( $init_callbacks as $cb ) {
				self::assertStringStartsNotWith( $excluded . '::', $cb );
			}
		}
		self::assertNotContains( Rewrite_Manager::class . '::maybe_flush', $init_callbacks );
	}

	/** @return array<string, int> */
	private function hook_callbacks( mixed $hook ): array {
		$map = array();
		foreach ( $hook instanceof WP_Hook ? $hook->callbacks : array() as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$fn = $entry['function'] ?? null;
				if ( is_array( $fn ) && is_object( $fn[0] ?? null ) ) {
					$map[ get_class( $fn[0] ) . '::' . (string) ( $fn[1] ?? '' ) ] = (int) $priority;
				}
			}
		}
		return $map;
	}
}
