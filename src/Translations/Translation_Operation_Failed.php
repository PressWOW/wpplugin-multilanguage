<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use RuntimeException;
use WP_Error;

final class Translation_Operation_Failed extends RuntimeException {

	public function __construct( public readonly WP_Error $error ) {
		parent::__construct( $error->get_error_message() );
	}
}
