<?php
/**
 * Plugin lifecycle composition.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Bootstrap;

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Lifecycle\Activation_Service;
use PressWOW\MultiLanguage\Lifecycle\Deactivation_Service;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use wpdb;

/** Builds activation and deactivation operations with explicit database dependencies. */
final class Lifecycle_Module {

	public Activation_Service $activation;

	public Deactivation_Service $deactivation;

	public function compose( wpdb $wpdb ): self {
		$transaction           = new Transaction( $wpdb );
		$after_commit          = new After_Commit_Publications( $wpdb, $transaction );
		$settings              = new Settings_Repository( $wpdb, transaction: $transaction, publications: $after_commit );
		$schema                = new Schema( $wpdb );
		$attachment_references = new Attachment_Reference_Index( $wpdb, $schema );
		$attachment_init       = new Attachment_Reference_Index_Initializer( $wpdb, $attachment_references );
		$language_validator    = new Language_Validator( new Flag_Registry() );
		$language_catalog      = new Language_Catalog( $language_validator, $settings );
		$language_availability = new Language_Availability( $settings );
		$modes                 = new Content_Mode_Registry( new Type_Registry(), new Taxonomy_Registry(), $settings );
		$runner                = new Job_Runner( new Job_Store( $wpdb ), $wpdb );
		$rewrite_manager       = new Rewrite_Manager( $language_catalog, $modes, $wpdb );

		$this->activation   = new Activation_Service( $schema, $attachment_init, $runner, $rewrite_manager );
		$this->deactivation = new Deactivation_Service( $wpdb, $language_catalog, $language_availability );

		return $this;
	}
}
