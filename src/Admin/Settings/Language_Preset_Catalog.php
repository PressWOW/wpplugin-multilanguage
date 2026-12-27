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

	/**
	 * @return array<string, array{label: string, choices: array<string, array{label: string, code: string, locale: string, name: string, native_name: string, direction: string, flag: string}>}>
	 */
	public function groups(): array {
		return array(
			'english'    => $this->group(
				__( 'English', 'presswow-multilanguage' ),
				'en',
				'English',
				'English',
				'en',
				array(
					'en_US' => __( 'United States', 'presswow-multilanguage' ),
					'en_GB' => __( 'United Kingdom', 'presswow-multilanguage' ),
					'en_AU' => __( 'Australia', 'presswow-multilanguage' ),
				)
			),
			'german'     => $this->group(
				__( 'German', 'presswow-multilanguage' ),
				'de',
				'German',
				'Deutsch',
				'de',
				array(
					'de_CH' => __( 'Switzerland', 'presswow-multilanguage' ),
					'de_DE' => __( 'Germany', 'presswow-multilanguage' ),
					'de_AT' => __( 'Austria', 'presswow-multilanguage' ),
				)
			),
			'french'     => $this->group(
				__( 'French', 'presswow-multilanguage' ),
				'fr',
				'French',
				'Français',
				'fr',
				array(
					'fr_CH' => __( 'Switzerland', 'presswow-multilanguage' ),
					'fr_FR' => __( 'France', 'presswow-multilanguage' ),
					'fr_BE' => __( 'Belgium', 'presswow-multilanguage' ),
					'fr_CA' => __( 'Canada', 'presswow-multilanguage' ),
				)
			),
			'italian'    => $this->group(
				__( 'Italian', 'presswow-multilanguage' ),
				'it',
				'Italian',
				'Italiano',
				'it',
				array(
					'it_CH' => __( 'Switzerland', 'presswow-multilanguage' ),
					'it_IT' => __( 'Italy', 'presswow-multilanguage' ),
				)
			),
			'spanish'    => $this->group(
				__( 'Spanish', 'presswow-multilanguage' ),
				'es',
				'Spanish',
				'Español',
				'es',
				array(
					'es_ES' => __( 'Spain', 'presswow-multilanguage' ),
					'es_MX' => __( 'Mexico', 'presswow-multilanguage' ),
					'es_AR' => __( 'Argentina', 'presswow-multilanguage' ),
				)
			),
			'portuguese' => $this->group(
				__( 'Portuguese', 'presswow-multilanguage' ),
				'pt',
				'Portuguese',
				'Português',
				'pt',
				array(
					'pt_BR' => __( 'Brazil', 'presswow-multilanguage' ),
					'pt_PT' => __( 'Portugal', 'presswow-multilanguage' ),
				)
			),
			'dutch'      => $this->group(
				__( 'Dutch', 'presswow-multilanguage' ),
				'nl',
				'Dutch',
				'Nederlands',
				'nl',
				array(
					'nl_NL' => __( 'Netherlands', 'presswow-multilanguage' ),
					'nl_BE' => __( 'Belgium', 'presswow-multilanguage' ),
				)
			),
			'chinese'    => $this->group(
				__( 'Chinese', 'presswow-multilanguage' ),
				'zh',
				'Chinese',
				'中文',
				'zh',
				array(
					'zh_CN' => __( 'Simplified Chinese', 'presswow-multilanguage' ),
					'zh_TW' => __( 'Traditional Chinese', 'presswow-multilanguage' ),
					'zh_HK' => __( 'Hong Kong', 'presswow-multilanguage' ),
				)
			),
			'japanese'   => $this->group( __( 'Japanese', 'presswow-multilanguage' ), 'ja', 'Japanese', '日本語', 'ja', array( 'ja' => __( 'Japan', 'presswow-multilanguage' ) ) ),
			'korean'     => $this->group( __( 'Korean', 'presswow-multilanguage' ), 'ko', 'Korean', '한국어', 'ko', array( 'ko_KR' => __( 'South Korea', 'presswow-multilanguage' ) ) ),
		);
	}

	/** @return array<string, mixed>|null */
	public function find( string $key ): ?array {
		foreach ( $this->groups() as $group ) {
			if ( isset( $group['choices'][ $key ] ) ) {
				$choice = $group['choices'][ $key ];
				unset( $choice['label'] );

				return $choice;
			}
		}

		return null;
	}

	/**
	 * @param array<string, string> $locales Locale-to-region labels.
	 * @return array{label: string, choices: array<string, array{label: string, code: string, locale: string, name: string, native_name: string, direction: string, flag: string}>}
	 */
	private function group( string $label, string $code, string $name, string $native_name, string $flag, array $locales ): array {
		$choices = array();
		foreach ( $locales as $locale => $region ) {
			$key             = strtolower( $code . '_' . $locale );
			$choices[ $key ] = array(
				'label'       => $region,
				'code'        => $code,
				'locale'      => $locale,
				'name'        => $name,
				'native_name' => $native_name,
				'direction'   => 'ltr',
				'flag'        => $flag,
			);
		}

		return array(
			'label'   => $label,
			'choices' => $choices,
		);
	}
}
