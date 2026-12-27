<?php
/**
 * Settings page integration-test factory.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Admin\Settings\Content_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Content_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Field_Target_Catalog;
use PressWOW\MultiLanguage\Admin\Settings\Fields_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Fields_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Form_View;
use PressWOW\MultiLanguage\Admin\Settings\Languages_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Languages_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Operations_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Operations_Tab;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Admin\Settings_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Settings\Settings_Authorization;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Settings_Page_Factory {

	public static function create( Test_Language_Runtime $languages ): Settings_Page {
		$store     = Job_Store_Test_Factory::create();
		$runner    = new Job_Runner( $store, Test_Service_Factory::database() );
		$modes     = Test_Service_Factory::modes();
		$activator = Test_Service_Factory::linked_activator( $languages, $store, modes: $modes );
		$runtime   = Job_Runtime_Factory::create( $languages, $store, $modes, null, $runner );
		$settings  = Explicit_Dependency_Test_Factory::settings();
		$commands  = new Settings_Commands(
			new Settings_Authorization( static fn(): bool => true ),
			$languages->commands,
			$runtime->controller,
			$activator->transitioner(),
			$settings
		);

		return self::assemble(
			$languages->catalog,
			$modes,
			$commands,
			new Type_Registry(),
			new Taxonomy_Registry(),
			Explicit_Dependency_Test_Factory::fields(),
			new Attachment_Field_Registry(),
			new Operations_Status( $store, $runner ),
			$runtime->controller,
			$settings
		);
	}

	public static function assemble(
		Language_Catalog $languages,
		Content_Mode_Registry $modes,
		Settings_Commands $commands,
		Type_Registry $post_types,
		Taxonomy_Registry $taxonomies,
		Field_Registry $fields,
		Attachment_Field_Registry $attachment_fields,
		Operations_Status $operations,
		Job_Controller $jobs,
		Settings_Repository $settings
	): Settings_Page {
		$form          = new Form_View();
		$field_targets = new Field_Target_Catalog( $modes, $fields, $attachment_fields );
		$validator     = new Settings_Validator();
		$tabs          = array();
		foreach (
			array(
				new Languages_Tab( $languages, $form ),
				new Content_Tab( $modes, $post_types, $taxonomies, $form, $languages ),
				new Fields_Tab( $field_targets, $fields, $attachment_fields, $form, $settings ),
				new Operations_Tab( $operations ),
			) as $tab
		) {
			$tabs[ $tab->slug() ] = $tab;
		}
		$actions = array(
			'languages'  => new Languages_Actions( $commands, $validator ),
			'content'    => new Content_Actions( $commands, $post_types, $taxonomies ),
			'fields'     => new Fields_Actions( $commands, $field_targets, $validator ),
			'operations' => new Operations_Actions( $operations, $jobs ),
		);

		return new Settings_Page( $tabs, $actions, $settings );
	}
}
