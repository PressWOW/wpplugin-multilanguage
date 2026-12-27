<?php
/**
 * Authorized multilingual settings commands.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Settings;

use DomainException;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use Throwable;

/** Provides one capability-enforced command boundary for admin and REST adapters. */
final class Settings_Commands {

	public function __construct(
		private Settings_Authorization $authorization,
		private Language_Commands $languages,
		private Job_Controller $jobs,
		private Linked_Mode_Transitioner $transitions,
		private Settings_Repository $settings
	) {}

	/** @param array<string, mixed> $data */
	public function add_language( array $data ): Language {
		$this->authorization->assert_allowed();

		return $this->jobs->add_language( $data );
	}

	/** @param array<string, mixed> $changes */
	public function update_language( string $code, array $changes ): Language {
		$this->authorization->assert_allowed();

		return $this->languages->update( $code, $changes );
	}

	public function activate_language( string $code, bool $active ): void {
		$this->authorization->assert_allowed();
		$this->jobs->activate_language( $code, $active );
	}

	public function set_default_language( string $code ): void {
		$this->authorization->assert_allowed();
		$this->languages->set_default( $code );
	}

	/** @param array<int, string> $codes */
	public function reorder_languages( array $codes ): void {
		$this->authorization->assert_allowed();
		$this->languages->reorder( $codes );
	}

	public function change_language_code( string $code, string $target_code ): string {
		$this->authorization->assert_allowed();

		return $this->jobs->change_code( $code, $target_code );
	}

	public function delete_language( string $code, string $replacement ): string {
		$this->authorization->assert_allowed();

		return $this->jobs->delete_language( $code, $replacement );
	}

	public function transition_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->authorization->assert_allowed();
		$this->transitions->transition( Linked_Object_Type::post_type( $post_type ), $mode );
	}

	public function transition_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->authorization->assert_allowed();
		$this->transitions->transition( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}

	/**
	 * Apply one content-mode form after validating the complete desired map.
	 *
	 * @param array<string, Content_Mode|null> $post_types Post type modes.
	 * @param array<string, Content_Mode|null> $taxonomies Taxonomy modes.
	 */
	public function transition_content_modes( array $post_types, array $taxonomies ): void {
		$this->authorization->assert_allowed();
		/** @var array<int, array{Linked_Object_Type, Content_Mode|null}> $transitions */
		$transitions = array();
		foreach ( $post_types as $identifier => $mode ) {
			$transitions[] = array( Linked_Object_Type::post_type( $identifier ), $mode );
		}
		foreach ( $taxonomies as $identifier => $mode ) {
			$transitions[] = array( Linked_Object_Type::taxonomy( $identifier ), $mode );
		}
		foreach ( $transitions as $transition ) {
			[ $type, $mode ] = $transition;
			$this->transitions->assert_transition_allowed( $type, $mode );
		}

		$completed = array();
		try {
			foreach ( $transitions as $transition ) {
				[ $type, $mode ] = $transition;
				if ( ! $this->transitions->transition_is_needed( $type, $mode ) ) {
					continue;
				}
				$this->transitions->transition( $type, $mode );
				$completed[] = $type->kind() . ':' . $type->identifier();
			}
		} catch ( Throwable $error ) {
			$message = empty( $completed )
			? __( 'The content mode changes could not be saved.', 'presswow-multilanguage' )
			: sprintf(
				/* translators: %s: comma-separated content type identifiers. */
				__( 'The content mode changes were only partially saved. Completed: %s.', 'presswow-multilanguage' ),
				implode( ', ', $completed )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Application exception is escaped by the boundary adapter.
			throw new DomainException( $message, 0, $error );
		}
	}

	/**
	 * @param array<string, array<string, mixed>> $records
	 * @param array<int, string> $order
	 * @param array<int, string> $active
	 * @param array<string, string> $code_changes
	 */
	public function apply_language_settings(
		array $records,
		array $order,
		array $active,
		string $default_code,
		array $code_changes,
		string $submitted_snapshot
	): void {
		$this->authorization->assert_allowed();
		$this->jobs->apply_language_settings( $records, $order, $active, $default_code, $code_changes, $submitted_snapshot );
	}

	/** @param array<string, array<string, mixed>> $updates Validated target updates. */
	public function update_field_selections( array $updates ): void {
		$this->authorization->assert_allowed();
		$this->settings->mutate(
			static function ( array $settings ) use ( $updates ): array {
				$selections = isset( $settings['field_selections'] ) && is_array( $settings['field_selections'] )
				? $settings['field_selections']
				: array();
				foreach ( $updates as $kind => $targets ) {
					foreach ( $targets as $type => $selection ) {
						$selections[ $kind ][ $type ] = $selection;
					}
				}
				$settings['field_selections'] = $selections;

				return array(
					'settings' => $settings,
					'result'   => null,
				);
			},
			null,
			true
		);
	}
}
