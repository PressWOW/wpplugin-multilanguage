<?php
/**
 * Administration language switcher.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Admin_Bar;

final class Admin_Bar implements Hookable {

	public function __construct(
		private Language_Catalog $languages,
		private Admin_Context $context,
		private Flag_Registry $flags
	) {}

	public function register_hooks(): void {
		add_action( 'admin_bar_menu', array( $this, 'render' ), 80 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		if ( ! is_admin() || ! $this->context->allowed() || array() === $this->languages->all( true ) ) {
			return;
		}
		$url     = defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '';
		$version = defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '';
		wp_enqueue_style( 'pwmlang-admin-bar', $url . 'assets/css/admin-bar.css', array(), $version );
	}

	public function render( mixed $bar = null ): void {
		if ( ! $bar instanceof WP_Admin_Bar ) {
			return;
		}
		$languages = $this->languages->all( true );
		if ( ! is_admin() || ! $this->context->allowed() || array() === $languages ) {
			return;
		}
		$selected          = $this->context->selected();
		$selected_language = 'all' === $selected ? null : $this->languages->get( $selected );
		$label             = null === $selected_language ? $this->all_languages_label() : $this->language_label( $selected_language );
		$bar->add_node(
			array(
				'id'    => 'pwmlang-language',
				'title' => $label,
				'href'  => $this->context->selection_url( 'all' ),
			)
		);
		$this->add( $bar, 'all', $this->all_languages_label(), $selected );
		foreach ( $languages as $language ) {
			$this->add( $bar, $language->code, $this->language_label( $language ), $selected );
		}
	}

	private function add( WP_Admin_Bar $bar, string $code, string $label, string $selected ): void {
		$bar->add_node(
			array(
				'id'     => 'pwmlang-language-' . $code,
				'parent' => 'pwmlang-language',
				'title'  => $label . ( $selected === $code ? ' <span class="pwmlang-admin-bar__check" aria-hidden="true">✓</span>' : '' ),
				'href'   => $this->context->selection_url( $code ),
			)
		);
	}

	private function language_label( Language $language ): string {
		$flag_url = $this->flags->path( $language->flag );
		$flag     = '' === $flag_url
		? '<span class="pwmlang-admin-bar__flag pwmlang-admin-bar__flag--empty" aria-hidden="true"></span>'
		: sprintf(
			'<img class="pwmlang-admin-bar__flag" src="%s" alt="" aria-hidden="true">',
			esc_url( $flag_url )
		);

		return sprintf(
			'<span class="pwmlang-admin-bar__label">%s<span class="pwmlang-admin-bar__name">%s</span></span>',
			$flag,
			esc_html( $language->native_name )
		);
	}

	private function all_languages_label(): string {
		$icon = wp_get_icon( 'core-admin/globe', array( 'size' => 16 ) );

		return sprintf(
			'<span class="pwmlang-admin-bar__label"><span class="ab-icon svg-icon pwmlang-admin-bar__globe" aria-hidden="true">%s</span><span class="pwmlang-admin-bar__name">%s</span></span>',
			$icon,
			esc_html__( 'All languages', 'presswow-multilanguage' )
		);
	}
}
