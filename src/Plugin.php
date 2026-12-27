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

/**
 * Coordinates plugin composition, public access, and hook registration.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	private Runtime_Composition $runtime;

	private bool $did_initialize = false;

	/**
	 * Return the single plugin instance.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Return the initialized plugin without booting it as a helper side effect.
	 */
	public static function initialized(): ?self {
		return self::$instance?->did_initialize ? self::$instance : null;
	}

	/**
	 * Return the stable public integration facade.
	 */
	public function public_api(): Public_API {
		return $this->runtime->public_api;
	}

	/**
	 * Prevent direct construction.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Compose feature slices and retain final hook registration order.
	 */
	private function initialize_services(): void {
		global $wpdb;

		$this->runtime = ( new Runtime_Module() )->compose( $wpdb );
	}

	/**
	 * Delegate WordPress hook registration to every service.
	 */
	private function register_hooks(): void {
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
	}

	/**
	 * Initialize the runtime once after WordPress has loaded every plugin.
	 */
	public function init(): void {
		if ( $this->did_initialize ) {
			return;
		}

		$this->initialize_services();
		$this->register_hooks();
		add_action( 'init', array( $this, 'load_textdomain' ) );
		$this->did_initialize = true;
	}

	/** Load translations from the plugin language directory. */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'presswow-multilanguage',
			false,
			dirname( PWMLANG_BASENAME ) . '/languages'
		);
	}
}
