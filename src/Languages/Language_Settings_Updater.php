<?php
/**
 * Complete administrator language-settings command.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Languages;

use DomainException;

/**
 * Builds one complete language-settings candidate.
 */
final class Language_Settings_Updater {

	public function __construct( private Language_Validator $validator ) {}

	/**
	 * Build one validated candidate without persistence or mutation staging.
	 *
	 * @param array<string, mixed>                                     $settings     Current normalized settings.
	 * @param array<string, array<string, mixed>>                       $records      Metadata keyed by current code.
	 * @param array<int, string>                                        $order        Complete ordered current codes.
	 * @param array<int, string>                                        $active       Active current codes.
	 * @param string                                                    $default_code Active default code.
	 * @param array<string, array{target_code: string, job_id: string}> $code_changes Planned code changes.
	 * @return array<string, mixed>
	 */
	public function build_candidate(
		array $settings,
		array $records,
		array $order,
		array $active,
		string $default_code,
		array $code_changes
	): array {
		$default_code = $this->validator->validate_code( $default_code );
		$existing     = array_keys( $settings['languages'] );
		if (
			count( $records ) !== count( $existing )
			|| array() !== array_diff( $existing, array_keys( $records ) )
			|| array() !== array_diff( array_keys( $records ), $existing )
		) {
			throw new DomainException( 'Language metadata must contain every registered language exactly once.' );
		}
		if (
			count( $order ) !== count( array_unique( $order ) )
			|| array() !== array_diff( $existing, $order )
			|| array() !== array_diff( $order, $existing )
		) {
			throw new DomainException( 'The language order must contain every registered language exactly once.' );
		}
		if ( count( $active ) !== count( array_unique( $active ) ) || array() !== array_diff( $active, $existing ) ) {
			throw new DomainException( 'The active language selection contains an unknown or duplicate language.' );
		}
		if ( ! in_array( $default_code, $active, true ) ) {
			throw new DomainException( 'The default language must be active and available for writes.' );
		}

		$positions = array_flip( $order );
		$desired   = array();
		foreach ( $existing as $code ) {
			$desired[ $code ] = $this->validator->validate(
				array_merge(
					$settings['languages'][ $code ],
					$records[ $code ],
					array(
						'code'     => $code,
						'position' => (int) $positions[ $code ],
						'active'   => in_array( $code, $active, true ),
					)
				)
			)->to_array();
		}

		if ( ! isset( $desired[ $default_code ] ) || empty( $desired[ $default_code ]['active'] ) ) {
			throw new DomainException( 'The default language must be active and available for writes.' );
		}

		$targets = array();
		foreach ( $code_changes as $code => $plan ) {
			if ( ! isset( $desired[ $code ] ) ) {
				throw new DomainException( 'A code change targets an unknown language.' );
			}
			$target = $this->validator->validate_code( $plan['target_code'] );
			$job_id = $plan['job_id'];
			if (
				$target === $code
				|| '' === $job_id
				|| isset( $settings['languages'][ $target ] )
				|| isset( $targets[ $target ] )
			) {
				throw new DomainException( 'The target language code is already in use or invalid.' );
			}
			$targets[ $target ] = true;
		}

		$settings['languages']        = $desired;
		$settings['default_language'] = $default_code;

		return $settings;
	}
}
