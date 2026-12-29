<?php
/**
 * Main plugin orchestrator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage;

use PressWOW\MultiLanguage\Bootstrap\Runtime_Composition;
use PressWOW\MultiLanguage\Bootstrap\Runtime_Module;
use PressWOW\MultiLanguage\Bootstrap\Service_Group;
use PressWOW\MultiLanguage\Integration\Public_API;

/** Coordinates plugin composition, public access, and hook registration. */
final class Plugin {

	private static ?self $instance = null;

	private Runtime_Composition $runtime;

	private bool $did_initialize = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public static function initialized(): ?self {
		return self::$instance?->did_initialize ? self::$instance : null;
	}

	public function public_api(): Public_API {
		return $this->runtime->public_api;
	}

	private function __construct() {}

	private function __clone() {}

	public function init(): void {
		if ( $this->did_initialize ) {
			return;
		}

		global $wpdb;
		$this->runtime = ( new Runtime_Module() )->compose( $wpdb );
		foreach ( $this->runtime->service_groups as $group ) {
			if ( Service_Group::REST === $group->audience ) {
				add_action(
					'rest_api_init',
					static function () use ( $group ): void {
						foreach ( $group->services() as $service ) {
							$service->register_hooks();
						}
					},
					5
				);
				continue;
			}
			if ( ! $group->applies_to_current_request() ) {
				continue;
			}
			foreach ( $group->services() as $service ) {
				$service->register_hooks();
			}
		}
		add_action( 'init', array( $this, 'load_textdomain' ) );
		$this->did_initialize = true;
		if ( defined( 'ABSPATH' ) ) {
			require_once __DIR__ . '/functions.php';
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'presswow-multilanguage', false, dirname( PWMLANG_BASENAME ) . '/languages' );
	}
}
