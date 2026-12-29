<?php
/**
 * Curated language presets for the settings UI.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

/** Provides common WordPress locale choices without limiting custom languages. */
final class Language_Preset_Catalog {

	/** @return array<string, array{label: string, choices: array<string, array{label: string, code: string, locale: string, name: string, native_name: string, direction: string, flag: string}>}> */
	public function groups(): array {
		$definitions = array(
			array( 'english', __( 'English', 'presswow-multilanguage' ), 'en', 'English', 'English', array( array( 'en_US', __( 'United States', 'presswow-multilanguage' ) ), array( 'en_GB', __( 'United Kingdom', 'presswow-multilanguage' ) ), array( 'en_AU', __( 'Australia', 'presswow-multilanguage' ) ) ) ),
			array( 'german', __( 'German', 'presswow-multilanguage' ), 'de', 'German', 'Deutsch', array( array( 'de_CH', __( 'Switzerland', 'presswow-multilanguage' ) ), array( 'de_DE', __( 'Germany', 'presswow-multilanguage' ) ), array( 'de_AT', __( 'Austria', 'presswow-multilanguage' ) ) ) ),
			array( 'french', __( 'French', 'presswow-multilanguage' ), 'fr', 'French', 'Français', array( array( 'fr_CH', __( 'Switzerland', 'presswow-multilanguage' ) ), array( 'fr_FR', __( 'France', 'presswow-multilanguage' ) ), array( 'fr_BE', __( 'Belgium', 'presswow-multilanguage' ) ), array( 'fr_CA', __( 'Canada', 'presswow-multilanguage' ) ) ) ),
			array( 'italian', __( 'Italian', 'presswow-multilanguage' ), 'it', 'Italian', 'Italiano', array( array( 'it_CH', __( 'Switzerland', 'presswow-multilanguage' ) ), array( 'it_IT', __( 'Italy', 'presswow-multilanguage' ) ) ) ),
			array( 'spanish', __( 'Spanish', 'presswow-multilanguage' ), 'es', 'Spanish', 'Español', array( array( 'es_ES', __( 'Spain', 'presswow-multilanguage' ) ), array( 'es_MX', __( 'Mexico', 'presswow-multilanguage' ) ), array( 'es_AR', __( 'Argentina', 'presswow-multilanguage' ) ) ) ),
			array( 'portuguese', __( 'Portuguese', 'presswow-multilanguage' ), 'pt', 'Portuguese', 'Português', array( array( 'pt_BR', __( 'Brazil', 'presswow-multilanguage' ) ), array( 'pt_PT', __( 'Portugal', 'presswow-multilanguage' ) ) ) ),
			array( 'dutch', __( 'Dutch', 'presswow-multilanguage' ), 'nl', 'Dutch', 'Nederlands', array( array( 'nl_NL', __( 'Netherlands', 'presswow-multilanguage' ) ), array( 'nl_BE', __( 'Belgium', 'presswow-multilanguage' ) ) ) ),
			array( 'chinese', __( 'Chinese', 'presswow-multilanguage' ), 'zh', 'Chinese', '中文', array( array( 'zh_CN', __( 'Simplified Chinese', 'presswow-multilanguage' ) ), array( 'zh_TW', __( 'Traditional Chinese', 'presswow-multilanguage' ) ), array( 'zh_HK', __( 'Hong Kong', 'presswow-multilanguage' ) ) ) ),
			array( 'japanese', __( 'Japanese', 'presswow-multilanguage' ), 'ja', 'Japanese', '日本語', array( array( 'ja', __( 'Japan', 'presswow-multilanguage' ) ) ) ),
			array( 'korean', __( 'Korean', 'presswow-multilanguage' ), 'ko', 'Korean', '한국어', array( array( 'ko_KR', __( 'South Korea', 'presswow-multilanguage' ) ) ) ),
		);
		$groups      = array();
		foreach ( $definitions as [ $slug, $label, $code, $name, $native_name, $locales ] ) {
			$choices = array();
			foreach ( $locales as [ $locale, $region ] ) {
				$choices[ strtolower( $code . '_' . $locale ) ] = array(
					'label'       => $region,
					'code'        => $code,
					'locale'      => $locale,
					'name'        => $name,
					'native_name' => $native_name,
					'direction'   => 'ltr',
					'flag'        => $code,
				);
			}
			$groups[ $slug ] = array(
				'label'   => $label,
				'choices' => $choices,
			);
		}
		return $groups;
	}

	/** @return array<string, mixed>|null */
	public function find( string $key ): ?array {
		foreach ( $this->groups() as $group ) {
			if ( isset( $group['choices'][ $key ] ) ) {
				return array_diff_key( $group['choices'][ $key ], array( 'label' => true ) );
			}
		}
		return null;
	}
}
