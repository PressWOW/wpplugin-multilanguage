<?php
/**
 * Complete runtime composition result.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Bootstrap;

use PressWOW\MultiLanguage\Integration\Public_API;

/** Exposes only the stable integration facade and ordered hook groups. */
final class Runtime_Composition {

	/**
	 * @param array<int,Service_Group> $service_groups Ordered service groups.
	 */
	public function __construct(
		public readonly Public_API $public_api,
		public readonly array $service_groups
	) {}
}
