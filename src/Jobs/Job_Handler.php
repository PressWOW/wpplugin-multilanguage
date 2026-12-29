<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

interface Job_Handler {
	public function process( Job $job, int $batch_size ): Job;
}
