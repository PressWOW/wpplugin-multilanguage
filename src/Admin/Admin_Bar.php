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

	public function __construct( private Language_Catalog $languages, private Admin_Context $context, private Flag_Registry $flags ) {}

	public function register_hooks(): void {
		add_action( 'admin_bar_menu', array( $this, 'render' ), 80 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		if ( ! is_admin() || ! $this->context->allowed() || array() === $this->languages->all( true ) ) {
			return;
		}
		wp_enqueue_style( 'pwmlang-admin-bar', ( defined( 'PWMLANG_URL' ) ? (string) PWMLANG_URL : '' ) . 'assets/css/admin-bar.css', array(), defined( 'PWMLANG_VERSION' ) ? (string) PWMLANG_VERSION : '' );
	}

	public function render( mixed $bar = null ): void {
		$languages = $this->languages->all( true );
		if ( ! $bar instanceof WP_Admin_Bar || ! is_admin() || ! $this->context->allowed() || array() === $languages ) {
			return;
		}
		$all_label = $this->label( null );
		$selected  = $this->context->selected();
		$current   = 'all' === $selected ? null : ( $languages[ $selected ] ?? null );
		$this->add( $bar, 'pwmlang-language', null === $current ? $all_label : $this->label( $current ), 'all' );
		foreach ( array( 'all' => null ) + $languages as $code => $language ) {
			$check = $selected === $code ? ' <span class="pwmlang-admin-bar__check" aria-hidden="true">✓</span>' : '';
			$this->add( $bar, 'pwmlang-language-' . $code, ( null === $language ? $all_label : $this->label( $language ) ) . $check, $code, 'pwmlang-language' );
		}
	}

	private function add( WP_Admin_Bar $bar, string $id, string $title, string $target, string $parent_id = '' ): void {
		$node = array(
			'id'    => $id,
			'title' => $title,
			'href'  => $this->context->selection_url( $target ),
		);
		if ( '' !== $parent_id ) {
			$node['parent'] = $parent_id;
		}
		$bar->add_node( $node );
	}

	private function label( ?Language $language ): string {
		$url  = null === $language ? '' : $this->flags->path( $language->flag );
		$icon = match ( true ) {
			null === $language => '<span class="ab-icon svg-icon pwmlang-admin-bar__globe" aria-hidden="true">' . wp_get_icon( 'core-admin/globe', array( 'size' => 16 ) ) . '</span>',
			'' === $url        => '<span class="pwmlang-admin-bar__flag pwmlang-admin-bar__flag--empty" aria-hidden="true"></span>',
			default            => sprintf( '<img class="pwmlang-admin-bar__flag" src="%s" alt="" aria-hidden="true">', esc_url( $url ) ),
		};
		return sprintf( '<span class="pwmlang-admin-bar__label">%s<span class="pwmlang-admin-bar__name">%s</span></span>', $icon, esc_html( $language->native_name ?? __( 'All languages', 'presswow-multilanguage' ) ) );
	}
}
