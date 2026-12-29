<?php
/**
 * Settings boundary contracts.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\REST\REST_Schemas;
use PressWOW\MultiLanguage\Settings\Settings_Commands;

require_once dirname( __DIR__, 3 ) . '/Support/language-registry-options.php';

final class Settings_Boundary_Test extends TestCase {

	public function test_authorization_rejects_direct_command_use_without_capability(): void {
		global $wpdb;
		$database           = $wpdb instanceof wpdb ? $wpdb : new wpdb();
		$settings           = pwmlang_unit_settings_repository();
		$validator          = pwmlang_unit_language_validator();
		$settings_validator = new Multilingual_Settings_Validator();
		$language_commands  = new Language_Commands( $validator, $settings, $settings_validator );
		$post_types         = new Type_Registry();
		$taxonomies         = new Taxonomy_Registry();
		$modes              = new Content_Mode_Registry( $post_types, $taxonomies, $settings );
		$jobs               = new Job_Store( $database );
		$runner             = new Job_Runner( $jobs, $database );
		$job_controller     = new Job_Controller(
			$language_commands,
			new Language_Mutation_Commands( $validator, $settings, $settings_validator ),
			$jobs,
			$runner,
			new New_Language_Attachment_Scheduler( $modes, new Language_Catalog( $validator, $settings ), new Language_Availability( $settings ), $jobs, $runner ),
			$database
		);
		$transitions        = new Linked_Mode_Transitioner(
			$modes,
			$post_types,
			$taxonomies,
			$database,
			new Linked_Backfill_Coordinator(
				$modes,
				new Backfill_Coordination_Repository( $settings, $jobs, $settings_validator ),
				$jobs,
				static fn(): ?string => null,
				static fn(): array => array()
			)
		);
		$commands           = new Settings_Commands(
			$language_commands,
			$job_controller,
			$transitions,
			$settings,
			static fn(): bool => false
		);

		$this->expectException( DomainException::class );
		$commands->set_default_language( 'de' );
	}

	public function test_rest_schema_has_the_established_actions_and_response_shape(): void {
		$args = REST_Schemas::settings_mutation_args();

		self::assertSame(
			array( 'add_language', 'update_language', 'activate_language', 'set_default', 'reorder_languages', 'change_code', 'delete_language', 'set_post_type_mode', 'set_taxonomy_mode' ),
			$args['action']['enum']
		);
		self::assertSame(
			array( 'languages', 'default_language', 'post_type_modes', 'taxonomy_modes' ),
			REST_Schemas::settings_item()['required']
		);
	}
}
