<?php
/**
 * Test-only bundle pairing job controller, runner, and attachment scheduler.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;

/** Bundles job runtime collaborators for integration tests. */
final class Job_Test_Runtime {

	public function __construct(
		public readonly Job_Controller $controller,
		public readonly Job_Runner $runner,
		public readonly New_Language_Attachment_Scheduler $scheduler
	) {}
}
