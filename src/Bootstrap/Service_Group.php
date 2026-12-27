<?php
/**
 * Ordered hook-service group.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Bootstrap;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;

/** Keeps hook order and request audience together. */
final class Service_Group {

	public const ALWAYS = 'always';

	public const ADMIN = 'admin';

	public const FRONTEND = 'frontend';

	public const JOBS = 'jobs';

	public const REST = 'rest';

	public readonly string $audience;

	/** @var array<int,Hookable>|null */
	private ?array $resolved = null;

	/** @var (Closure(): array<int,Hookable>)|null */
	private ?Closure $factory = null;

	/**
	 * @param array<int,Hookable>|(callable(): array<int,Hookable>) $services Ordered hookable services or lazy factory.
	 */
	public function __construct(
		string $audience,
		array|callable $services
	) {
		if ( ! in_array( $audience, array( self::ALWAYS, self::ADMIN, self::FRONTEND, self::JOBS, self::REST ), true ) ) {
			throw new DomainException( 'Unknown composition service audience.' );
		}
		$this->audience = $audience;
		if ( is_array( $services ) ) {
			$this->resolved = $services;
		} else {
			$this->factory = Closure::fromCallable( $services );
		}
	}

	public function is_resolved(): bool {
		return null !== $this->resolved;
	}

	/** @return array<int,Hookable> */
	public function services(): array {
		if ( null === $this->resolved ) {
			$factory        = $this->factory;
			$this->resolved = null === $factory ? array() : $factory();
			$this->factory  = null;
		}

		return $this->resolved;
	}

	public function applies_to_current_request(): bool {
		return match ( $this->audience ) {
			self::ADMIN => is_admin(),
			self::FRONTEND => ! is_admin(),
			self::JOBS => is_admin()
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI ),
			self::REST => false,
			default => true,
		};
	}
}
