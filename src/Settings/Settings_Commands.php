<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Settings;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\{Jobs\Job_Controller, Languages\Language, Languages\Language_Commands, Modes\Content_Mode, Modes\Linked\Linked_Mode_Transitioner, Modes\Linked\Linked_Object_Type, Options\Settings_Repository};
use Throwable;

final class Settings_Commands {

	public function __construct( private Language_Commands $languages, private Job_Controller $jobs, private Linked_Mode_Transitioner $transitions, private Settings_Repository $settings, private ?Closure $authorizer = null ) {}

	/** @param array<string, mixed> $data */
	public function add_language( array $data ): Language {
		$this->assert_allowed();
		return $this->jobs->add_language( $data );
	}
	/** @param array<string, mixed> $changes */
	public function update_language( string $code, array $changes ): Language {
		$this->assert_allowed();
		return $this->languages->update( $code, $changes );
	}
	public function activate_language( string $code, bool $active ): void {
		$this->assert_allowed();
		$this->jobs->activate_language( $code, $active );
	}
	public function set_default_language( string $code ): void {
		$this->assert_allowed();
		$this->languages->set_default( $code );
	}
	/** @param array<int, string> $codes */
	public function reorder_languages( array $codes ): void {
		$this->assert_allowed();
		$this->languages->reorder( $codes );
	}
	public function change_language_code( string $code, string $target_code ): string {
		$this->assert_allowed();
		return $this->jobs->change_code( $code, $target_code );
	}
	public function delete_language( string $code, string $replacement ): string {
		$this->assert_allowed();
		return $this->jobs->delete_language( $code, $replacement );
	}
	public function transition_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->assert_allowed();
		$this->transitions->transition( Linked_Object_Type::post_type( $post_type ), $mode );
	}
	public function transition_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->assert_allowed();
		$this->transitions->transition( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}
	/**
	 * @param array<string, Content_Mode|null> $post_types
	 * @param array<string, Content_Mode|null> $taxonomies
	 */
	public function transition_content_modes( array $post_types, array $taxonomies ): void {
		$this->assert_allowed();
		/** @var array<int, array{Linked_Object_Type, Content_Mode|null}> $transitions */
		$transitions = array_merge( array_map( static fn( string $id, ?Content_Mode $mode ): array => array( Linked_Object_Type::post_type( $id ), $mode ), array_keys( $post_types ), $post_types ), array_map( static fn( string $id, ?Content_Mode $mode ): array => array( Linked_Object_Type::taxonomy( $id ), $mode ), array_keys( $taxonomies ), $taxonomies ) );
		foreach ( $transitions as list( $type, $mode ) ) {
			$this->transitions->assert_transition_allowed( $type, $mode );
		}
		$completed = array();
		try {
			foreach ( $transitions as list( $type, $mode ) ) {
				if ( $this->transitions->transition_is_needed( $type, $mode ) ) {
					$this->transitions->transition( $type, $mode );
					$completed[] = $type->kind() . ':' . $type->identifier();
				}
			}
		} catch ( Throwable $error ) {
			/* translators: %s: comma-separated content type identifiers. */
			$partial = sprintf( __( 'The content mode changes were only partially saved. Completed: %s.', 'presswow-multilanguage' ), implode( ', ', $completed ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Application exception is escaped by the boundary adapter.
			throw new DomainException( array() === $completed ? __( 'The content mode changes could not be saved.', 'presswow-multilanguage' ) : $partial, 0, $error );
		}
	}
	/** @param array<string, array<string, mixed>> $updates */
	public function update_field_selections( array $updates ): void {
		$this->assert_allowed();
		$mutate = static function ( array $settings ) use ( $updates ): array {
			$selections = is_array( $settings['field_selections'] ?? null ) ? $settings['field_selections'] : array();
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
		};
		$this->settings->mutate( $mutate, null, true );
	}
	private function assert_allowed(): void {
		if ( ! ( null === $this->authorizer ? current_user_can( 'manage_options' ) : (bool) ( $this->authorizer )() ) ) {
			throw new DomainException( 'You are not allowed to manage multilingual settings.' );
		}
	}
}
