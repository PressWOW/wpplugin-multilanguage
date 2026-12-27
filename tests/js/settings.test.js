/**
 * Multilingual settings progressive-enhancement tests.
 */

import fs from 'fs';
import path from 'path';
import { axe, toHaveNoViolations } from 'jest-axe';
import apiFetch from '@wordpress/api-fetch';
import { initListTables } from '../../src/js/admin';
import { initLanguageOrdering, initSettings } from '../../src/js/settings';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ), { virtual: true } );

expect.extend( toHaveNoViolations );

const settlePromises = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'PressWOW multilingual settings', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		window.pwmlangSettings = {
			nonce: 'rest-nonce',
			settingsPath: '/pwmlang/v1/settings',
			savingMessage: 'Saving…',
			savedMessage: 'Saved.',
			failedMessage: 'Save failed.',
			deleteConfirmMessage:
				'Delete %1$s and move its content to %2$s? This cannot be undone after reassignment starts.',
		};
	} );

	afterEach( () => {
		delete window.pwmlangSettings;
		delete window.jQuery;
	} );

	test( 'tabs are keyboard accessible and focus the selected panel', () => {
		document.body.innerHTML = `
			<div data-pwmlang-tabs>
				<div role="tablist">
					<button role="tab" aria-selected="true" aria-controls="one">One</button>
					<button role="tab" aria-selected="false" aria-controls="two" tabindex="-1">Two</button>
				</div>
				<section id="one" role="tabpanel" tabindex="-1"></section>
				<section id="two" role="tabpanel" tabindex="-1" hidden></section>
			</div>`;
		initSettings( document );
		const tabs = document.querySelectorAll( '[role="tab"]' );
		tabs[ 0 ].dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'ArrowRight', bubbles: true } )
		);
		expect( tabs[ 1 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( document.querySelector( '#two' ).hidden ).toBe( false );
		expect( document.activeElement ).toBe( tabs[ 1 ] );
	} );

	test( 'server errors are announced and focused', () => {
		document.body.innerHTML = `
			<div data-pwmlang-settings>
				<div class="notice notice-error" data-pwmlang-error tabindex="-1">Invalid value</div>
				<button type="button">Competing control</button>
			</div>`;
		initSettings( document );
		const error = document.querySelector( '[data-pwmlang-error]' );
		expect( error.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( document.activeElement ).toBe( error );
		document.querySelector( 'button' ).focus();
		window.dispatchEvent( new Event( 'load' ) );
		expect( document.activeElement ).toBe( error );
	} );

	test( 'opens and closes one language inline editor', () => {
		document.body.innerHTML = `
			<button type="button" data-pwmlang-edit-language="de" aria-expanded="false">Edit</button>
			<div id="pwmlang-language-editor-de"><input aria-label="German locale"><button type="button" data-pwmlang-close-language="de">Done</button></div>`;
		initSettings( document );
		const edit = document.querySelector( '[data-pwmlang-edit-language]' );
		const editor = document.querySelector( '#pwmlang-language-editor-de' );
		expect( editor.hidden ).toBe( true );
		edit.click();
		expect( editor.hidden ).toBe( false );
		expect( edit.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		document.querySelector( '[data-pwmlang-close-language]' ).click();
		expect( editor.hidden ).toBe( true );
		expect( document.activeElement ).toBe( edit );
	} );

	test( 'Done saves one language and closes its editor', async () => {
		document.body.innerHTML = `
			<div data-pwmlang-language-settings>
				<div data-pwmlang-settings-status hidden><p></p></div>
				<table><tbody>
					<tr data-pwmlang-language-row="de"><td><strong data-pwmlang-language-native>Deutsch</strong><span data-pwmlang-language-meta>German · DE</span><code data-pwmlang-language-locale>de_DE</code></td></tr>
					<tr id="pwmlang-language-editor-de" data-pwmlang-language-editor="de"><td><div class="pwmlang-inline-editor">
						<input name="languages[de][code]" value="de"><input name="languages[de][locale]" value="de_DE"><input name="languages[de][name]" value="German updated"><input name="languages[de][native_name]" value="Deutsch aktualisiert"><select name="languages[de][direction]"><option value="ltr">LTR</option></select><input type="radio" name="languages[de][flag]" value="de" checked>
						<button type="button" data-pwmlang-save-language="de">Done</button>
					</div></td></tr>
				</tbody></table>
				<button type="button" data-pwmlang-edit-language="de" aria-expanded="false">Edit</button>
			</div>`;
		apiFetch.mockResolvedValue( {
			languages: [ { code: 'de' } ],
			default_language: 'de',
		} );
		initSettings( document );
		document.querySelector( '[data-pwmlang-edit-language]' ).click();
		document.querySelector( '[data-pwmlang-save-language]' ).click();
		await settlePromises();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/pwmlang/v1/settings',
				method: 'POST',
				data: {
					action: 'update_language',
					code: 'de',
					language: {
						locale: 'de_DE',
						name: 'German updated',
						native_name: 'Deutsch aktualisiert',
						direction: 'ltr',
						flag: 'de',
					},
				},
			} )
		);
		expect( document.querySelector( '[data-pwmlang-language-editor]' ).hidden ).toBe( true );
		expect( document.querySelector( '[data-pwmlang-language-native]' ).textContent ).toBe( 'Deutsch aktualisiert' );
		expect( document.querySelector( '[data-pwmlang-settings-status]' ).textContent ).toContain( 'Saved.' );
	} );

	test( 'failed automatic save restores the active checkbox', async () => {
		document.body.innerHTML = `
			<div data-pwmlang-language-settings>
				<div data-pwmlang-settings-status hidden><p></p></div>
				<input type="checkbox" data-pwmlang-active-language="de" checked>
			</div>`;
		apiFetch.mockRejectedValue( { message: 'The default language cannot be disabled.' } );
		initSettings( document );
		const active = document.querySelector( '[data-pwmlang-active-language]' );
		active.checked = false;
		active.dispatchEvent( new Event( 'change' ) );
		await settlePromises();

		expect( active.checked ).toBe( true );
		expect( document.querySelector( '[data-pwmlang-settings-status]' ).textContent ).toContain( 'default language' );
	} );

	test( 'language mutations are sent in interaction order', async () => {
		document.body.innerHTML = `
			<div data-pwmlang-language-settings>
				<div data-pwmlang-settings-status hidden><p></p></div>
				<input type="checkbox" data-pwmlang-active-language="de" checked>
				<input type="radio" name="default_language" data-pwmlang-default-language="de">
				<input type="radio" name="default_language" data-pwmlang-default-language="en" checked>
			</div>`;
		let finishFirst;
		apiFetch
			.mockImplementationOnce( () => new Promise( ( resolve ) => {
				finishFirst = resolve;
			} ) )
			.mockResolvedValue( { languages: [], default_language: 'de' } );
		initSettings( document );
		const active = document.querySelector( '[data-pwmlang-active-language]' );
		active.checked = false;
		active.dispatchEvent( new Event( 'change' ) );
		const germanDefault = document.querySelector( '[data-pwmlang-default-language="de"]' );
		germanDefault.checked = true;
		germanDefault.dispatchEvent( new Event( 'change' ) );
		await settlePromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		finishFirst( { languages: [], default_language: 'en' } );
		await settlePromises();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.action ).toBe( 'set_default' );
	} );

	test( 'cancelling the native language deletion confirmation prevents submission', () => {
		document.body.innerHTML = `
			<form data-pwmlang-confirm-language-deletion data-pwmlang-language-name="Deutsch">
				<select name="replacement"><option value="en" selected>English</option></select>
			</form>`;
		window.confirm = jest.fn( () => false );
		initSettings( document );
		const event = new Event( 'submit', { bubbles: true, cancelable: true } );
		document.querySelector( 'form' ).dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		expect( window.confirm ).toHaveBeenCalledWith(
			'Delete Deutsch and move its content to English? This cannot be undone after reassignment starts.'
		);
	} );

	test( 'fills advanced language settings from a preset', () => {
		document.body.innerHTML = `
			<form>
				<select data-pwmlang-language-preset>
					<option value="">Choose</option>
					<option value="de_ch" data-language='{"code":"de","locale":"de_CH","name":"German","native_name":"Deutsch","direction":"ltr","flag":"de"}'>Switzerland</option>
					<option value="custom">Custom</option>
				</select>
				<details data-pwmlang-language-details></details>
				<input name="language[code]"><input name="language[locale]"><input name="language[name]"><input name="language[native_name]"><select name="language[direction]"><option value="ltr">LTR</option></select>
				<fieldset aria-label="Flag">
					<label><input type="radio" name="language[flag]" value="" checked>No flag</label>
					<label><input type="radio" name="language[flag]" value="de">DE</label>
				</fieldset>
			</form>`;
		initSettings( document );
		const preset = document.querySelector(
			'[data-pwmlang-language-preset]'
		);
		preset.value = 'de_ch';
		preset.dispatchEvent( new Event( 'change' ) );
		expect(
			document.querySelector( '[name="language[code]"]' ).value
		).toBe( 'de' );
		expect(
			document.querySelector( '[name="language[locale]"]' ).value
		).toBe( 'de_CH' );
		expect(
			document.querySelector( '[name="language[flag]"][value="de"]' )
				.checked
		).toBe( true );
		preset.value = 'custom';
		preset.dispatchEvent( new Event( 'change' ) );
		expect( document.querySelector( 'details' ).open ).toBe( true );
	} );

	test( 'reorders complete language row pairs from the drag handle', () => {
		document.body.innerHTML = `
			<table data-pwmlang-language-order><tbody>
				<tr data-pwmlang-language-row="de"><td><button type="button" data-pwmlang-drag-handle></button><input name="language_order[]" value="de"></td></tr>
				<tr data-pwmlang-language-editor="de"><td>German editor</td></tr>
				<tr data-pwmlang-language-row="en"><td><button type="button" data-pwmlang-drag-handle></button><input name="language_order[]" value="en"></td></tr>
				<tr data-pwmlang-language-editor="en"><td>English editor</td></tr>
			</tbody></table>`;
		let sortableOptions;
		const sortable = jest.fn( ( options ) => {
			sortableOptions = options;
		} );
		const jQuery = jest.fn( () => ( { sortable } ) );
		jQuery.fn = { sortable };
		window.jQuery = jQuery;

		initLanguageOrdering( document );

		expect( sortableOptions.handle ).toBe( '[data-pwmlang-drag-handle]' );
		expect( sortableOptions.items ).toBe(
			'> tr[data-pwmlang-language-row]'
		);
		const body = document.querySelector( 'tbody' );
		body.insertBefore(
			document.querySelector( '[data-pwmlang-language-row="en"]' ),
			document.querySelector( '[data-pwmlang-language-row="de"]' )
		);
		sortableOptions.update();

		expect(
			[ ...body.children ].map(
				( row ) =>
					row.dataset.pwmlangLanguageRow ||
					`${ row.dataset.pwmlangLanguageEditor }-editor`
			)
		).toEqual( [ 'en', 'en-editor', 'de', 'de-editor' ] );
		expect(
			[ ...body.querySelectorAll( '[name="language_order[]"]' ) ].map(
				( input ) => input.value
			)
		).toEqual( [ 'en', 'de' ] );

	} );

	test( 'saves drag order and restores the confirmed order after failure', async () => {
		document.body.innerHTML = `
			<div data-pwmlang-language-settings>
				<div data-pwmlang-settings-status hidden><p></p></div>
				<table data-pwmlang-language-order><tbody>
					<tr data-pwmlang-language-row="de"><td><button type="button" data-pwmlang-drag-handle></button></td></tr>
					<tr data-pwmlang-language-editor="de"><td>German editor</td></tr>
					<tr data-pwmlang-language-row="en"><td><button type="button" data-pwmlang-drag-handle></button></td></tr>
					<tr data-pwmlang-language-editor="en"><td>English editor</td></tr>
				</tbody></table>
			</div>`;
		let sortableOptions;
		const sortable = jest.fn( ( options ) => {
			sortableOptions = options;
		} );
		const jQuery = jest.fn( () => ( { sortable } ) );
		jQuery.fn = { sortable };
		window.jQuery = jQuery;
		apiFetch.mockRejectedValue( { message: 'Order failed.' } );
		initSettings( document );
		const body = document.querySelector( 'tbody' );
		body.insertBefore(
			document.querySelector( '[data-pwmlang-language-row="en"]' ),
			document.querySelector( '[data-pwmlang-language-row="de"]' )
		);
		sortableOptions.update();
		await settlePromises();

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			action: 'reorder_languages',
			codes: [ 'en', 'de' ],
		} );
		expect(
			[ ...body.querySelectorAll( '[data-pwmlang-language-row]' ) ].map(
				( row ) => row.dataset.pwmlangLanguageRow
			)
		).toEqual( [ 'de', 'en' ] );
	} );

	test( 'server-rendered settings and operation controls have no axe violations', async () => {
		document.body.innerHTML = fs.readFileSync(
			path.resolve( __dirname, 'fixtures/admin-settings.html' ),
			'utf8'
		);
		expect( await axe( document.body ) ).toHaveNoViolations();
	} );

	test( 'wide multilingual list tables get one accessible overflow region', async () => {
		document.body.innerHTML = `<main>
			<table class="wp-list-table">
				<thead><tr><th>Title</th><th class="column-pwmlang_en">English translation</th></tr></thead>
				<tbody><tr><td>Example</td><td><a href="/edit">Edit English translation</a></td></tr></tbody>
			</table>
		</main>`;
		initListTables( document );
		initListTables( document );
		const wrapper = document.querySelector( '.pwmlang-list-table-wrap' );
		expect( wrapper.tabIndex ).toBe( 0 );
		expect( wrapper.getAttribute( 'aria-label' ) ).toBeTruthy();
		expect(
			document.querySelectorAll( '.pwmlang-list-table-wrap' )
		).toHaveLength( 1 );
		expect( await axe( document.body ) ).toHaveNoViolations();
	} );
} );
