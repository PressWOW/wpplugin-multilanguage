<?php
/**
 * Plugin activation lifecycle.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Lifecycle;

use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;

/** Installs durable runtime state and refreshes active rewrite rules. */
final class Activation_Service {

	public function __construct(
		private Schema $schema,
		private Attachment_Reference_Index_Initializer $attachment_references,
		private Job_Runner $jobs,
		private Rewrite_Manager $rewrites
	) {}

	public function run(): void {
		Rewrite_Manager::resume_prefixing();
		$this->schema->install();
		$this->attachment_references->initialize();
		$this->jobs->schedule();
		add_filter( 'rewrite_rules_array', array( $this->rewrites, 'prefix_rules' ), 20 );

		try {
			flush_rewrite_rules();
		} finally {
			remove_filter( 'rewrite_rules_array', array( $this->rewrites, 'prefix_rules' ), 20 );
		}
	}
}
