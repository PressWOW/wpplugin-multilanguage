import apiFetch from '@wordpress/api-fetch';

/**
 * Enhance native settings tabs while preserving normal links and forms.
 *
 * @param {Document|HTMLElement}                   root     DOM root.
 * @param {((...args: unknown[]) => unknown)|null} onUpdate Called with the ordered language codes.
 */
export function initLanguageOrdering( root = document, onUpdate = null ) {
	const table = root.querySelector( '[data-pwmlang-language-order]' );
	const jQuery = window.jQuery;
	if (
		! table ||
		'true' === table.dataset.pwmlangOrderingReady ||
		! jQuery?.fn ||
		'function' !== typeof jQuery.fn.sortable
	) {
		return;
	}

	const body = table.tBodies[ 0 ];
	if ( ! body ) {
		return;
	}

	const primaryRows = () => [
		...body.querySelectorAll( ':scope > tr[data-pwmlang-language-row]' ),
	];
	const editorFor = ( code ) =>
		[ ...body.children ].find(
			( row ) => row.dataset.pwmlangLanguageEditor === code
		);
	const pairRows = () => {
		primaryRows().forEach( ( row, index ) => {
			const editor = editorFor( row.dataset.pwmlangLanguageRow );
			body.appendChild( row );
			if ( editor ) {
				body.appendChild( editor );
			}
			row.classList.toggle( 'alternate', 1 === index % 2 );
			editor?.classList.toggle( 'alternate', 1 === index % 2 );
		} );
	};
	const orderedCodes = () =>
		primaryRows().map( ( row ) => row.dataset.pwmlangLanguageRow );
	const restoreOrder = ( codes ) => {
		codes.forEach( ( code ) => {
			const row = primaryRows().find(
				( candidate ) => candidate.dataset.pwmlangLanguageRow === code
			);
			const editor = editorFor( code );
			if ( row ) {
				body.appendChild( row );
			}
			if ( editor ) {
				body.appendChild( editor );
			}
		} );
		pairRows();
	};
	let confirmedOrder = orderedCodes();
	table.dataset.pwmlangOrderingReady = 'true';
	pairRows();
	jQuery( body ).sortable( {
		items: '> tr[data-pwmlang-language-row]',
		handle: '[data-pwmlang-drag-handle]',
		axis: 'y',
		containment: table,
		cancel: 'input, textarea, button:not([data-pwmlang-drag-handle]), select, option, a',
		distance: 2,
		opacity: 0.8,
		tolerance: 'pointer',
		start( event, ui ) {
			ui.placeholder.height( ui.item.outerHeight() );
		},
		helper( event, row ) {
			row.children().each( function () {
				const cell = jQuery( this );
				cell.width( cell.width() );
			} );
			return row;
		},
		stop( event, ui ) {
			ui.item.children().css( 'width', '' );
		},
		update() {
			pairRows();
			if ( 'function' !== typeof onUpdate ) {
				confirmedOrder = orderedCodes();
				return;
			}
			const requestedOrder = orderedCodes();
			Promise.resolve( onUpdate( requestedOrder ) )
				.then( () => {
					confirmedOrder = requestedOrder;
				} )
				.catch( () => restoreOrder( confirmedOrder ) );
		},
	} );
}

const formatMessage = ( template, first, second ) =>
	template.replace( '%1$s', first ).replace( '%2$s', second );

function initLanguageMutations( root, closeEditor ) {
	const container = root.querySelector( '[data-pwmlang-language-settings]' );
	const config =
		'undefined' === typeof window ? {} : window.pwmlangSettings || {};
	if ( ! container || ! config.settingsPath || ! config.nonce ) {
		return;
	}

	const status = container.querySelector( '[data-pwmlang-settings-status]' );
	const showStatus = ( state, message ) => {
		if ( ! status ) {
			return;
		}
		status.hidden = false;
		status.classList.remove(
			'notice-success',
			'notice-error',
			'notice-info'
		);
		let noticeClass = 'notice-info';
		if ( 'error' === state ) {
			noticeClass = 'notice-error';
		} else if ( 'saved' === state ) {
			noticeClass = 'notice-success';
		}
		status.classList.add( noticeClass );
		status.setAttribute( 'role', 'error' === state ? 'alert' : 'status' );
		const messageNode = status.querySelector( 'p' ) || status;
		messageNode.textContent = message;
		if ( 'error' === state ) {
			status.focus();
		}
	};
	const request = ( data ) =>
		apiFetch( {
			path: config.settingsPath,
			method: 'POST',
			headers: { 'X-WP-Nonce': config.nonce },
			data,
		} );
	let queue = Promise.resolve();
	const enqueue = ( operation, onSuccess, onFailure ) => {
		showStatus( 'saving', config.savingMessage || 'Saving…' );
		const current = queue.then( operation );
		queue = current.catch( () => undefined );
		current
			.then( ( response ) => {
				onSuccess?.( response );
				showStatus( 'saved', config.savedMessage || 'Saved.' );
			} )
			.catch( ( error ) => {
				onFailure?.( error );
				showStatus(
					'error',
					error?.message ||
						config.failedMessage ||
						'The language change could not be saved.'
				);
			} );

		return current;
	};
	const fieldValue = ( editor, code, field ) =>
		editor.querySelector( `[name="languages[${ code }][${ field }]"]` )
			?.value || '';

	container
		.querySelectorAll( '[data-pwmlang-save-language]' )
		.forEach( ( button ) => {
			const code = button.dataset.pwmlangSaveLanguage;
			const editor = root.querySelector(
				`[data-pwmlang-language-editor="${ code }"]`
			);
			if ( ! editor ) {
				return;
			}
			button.addEventListener( 'click', () => {
				const targetCode = fieldValue( editor, code, 'code' );
				const language = {
					locale: fieldValue( editor, code, 'locale' ),
					name: fieldValue( editor, code, 'name' ),
					native_name: fieldValue( editor, code, 'native_name' ),
					direction: fieldValue( editor, code, 'direction' ),
					flag:
						editor.querySelector(
							`[name="languages[${ code }][flag]"]:checked`
						)?.value || '',
				};
				button.disabled = true;
				enqueue(
					async () => {
						const response = await request( {
							action: 'update_language',
							code,
							language,
						} );
						if ( targetCode !== code ) {
							return request( {
								action: 'change_code',
								code,
								target_code: targetCode,
							} );
						}
						return response;
					},
					() => {
						button.disabled = false;
						const row = root.querySelector(
							`[data-pwmlang-language-row="${ code }"]`
						);
						const nativeName = row?.querySelector(
							'[data-pwmlang-language-native]'
						);
						const metadata = row?.querySelector(
							'[data-pwmlang-language-meta]'
						);
						const locale = row?.querySelector(
							'[data-pwmlang-language-locale]'
						);
						if ( nativeName ) {
							nativeName.textContent = language.native_name;
						}
						if ( metadata ) {
							metadata.textContent = `${
								language.name
							} · ${ targetCode.toUpperCase() }`;
						}
						if ( locale ) {
							locale.textContent = language.locale;
						}
						closeEditor( code );
					},
					() => {
						button.disabled = false;
					}
				);
			} );
		} );

	container
		.querySelectorAll( '[data-pwmlang-active-language]' )
		.forEach( ( checkbox ) => {
			let confirmed = checkbox.checked;
			checkbox.addEventListener( 'change', () => {
				const requested = checkbox.checked;
				checkbox.disabled = true;
				enqueue(
					() =>
						request( {
							action: 'activate_language',
							code: checkbox.dataset.pwmlangActiveLanguage,
							active: requested,
						} ),
					() => {
						confirmed = requested;
						checkbox.defaultChecked = requested;
						checkbox.disabled = false;
					},
					() => {
						checkbox.checked = confirmed;
						checkbox.disabled = false;
					}
				);
			} );
		} );

	const defaultControls = [
		...container.querySelectorAll( '[data-pwmlang-default-language]' ),
	];
	let confirmedDefault = defaultControls.find(
		( control ) => control.checked
	)?.dataset.pwmlangDefaultLanguage;
	defaultControls.forEach( ( radio ) => {
		radio.addEventListener( 'change', () => {
			if ( ! radio.checked ) {
				return;
			}
			const requested = radio.dataset.pwmlangDefaultLanguage;
			defaultControls.forEach( ( control ) => {
				control.disabled = true;
			} );
			enqueue(
				() => request( { action: 'set_default', code: requested } ),
				() => {
					confirmedDefault = requested;
					defaultControls.forEach( ( control ) => {
						control.defaultChecked =
							control.dataset.pwmlangDefaultLanguage ===
							requested;
						control.disabled = false;
					} );
					container
						.querySelectorAll( '[data-pwmlang-delete-language]' )
						.forEach( ( link ) => {
							link.hidden =
								link.dataset.pwmlangDeleteLanguage ===
								requested;
						} );
					container
						.querySelectorAll(
							'[data-pwmlang-default-delete-note]'
						)
						.forEach( ( note ) => {
							note.hidden =
								note.dataset.pwmlangDefaultDeleteNote !==
								requested;
						} );
				},
				() => {
					defaultControls.forEach( ( control ) => {
						control.checked =
							control.dataset.pwmlangDefaultLanguage ===
							confirmedDefault;
						control.disabled = false;
					} );
				}
			);
		} );
	} );

	initLanguageOrdering( root, ( codes ) =>
		enqueue(
			() => request( { action: 'reorder_languages', codes } ),
			null,
			null
		)
	);
}

function initLanguageDeletionConfirmation( root ) {
	root.querySelectorAll( '[data-pwmlang-confirm-language-deletion]' ).forEach(
		( form ) => {
			form.addEventListener( 'submit', ( event ) => {
				const replacement = form.elements.namedItem( 'replacement' );
				const option =
					replacement?.options?.[ replacement.selectedIndex ];
				if ( ! replacement?.value || ! option ) {
					return;
				}
				const template =
					window.pwmlangSettings?.deleteConfirmMessage ||
					'Delete %1$s and move its content to %2$s?';
				const message = formatMessage(
					template,
					form.dataset.pwmlangLanguageName || '',
					option.textContent.trim()
				);
				// eslint-disable-next-line no-alert -- The approved destructive action uses the browser's native confirmation.
				if ( ! window.confirm( message ) ) {
					event.preventDefault();
				}
			} );
		}
	);
}

export function initSettings( root = document ) {
	root.querySelectorAll( '[data-pwmlang-tabs]' ).forEach( ( container ) => {
		const tabs = [ ...container.querySelectorAll( '[role="tab"]' ) ];
		tabs.forEach( ( tab, index ) => {
			tab.addEventListener( 'keydown', ( event ) => {
				if (
					! [ 'ArrowLeft', 'ArrowRight', 'Home', 'End' ].includes(
						event.key
					)
				) {
					return;
				}
				event.preventDefault();
				let target = index;
				if ( event.key === 'ArrowRight' ) {
					target = ( index + 1 ) % tabs.length;
				} else if ( event.key === 'ArrowLeft' ) {
					target = ( index - 1 + tabs.length ) % tabs.length;
				} else if ( event.key === 'Home' ) {
					target = 0;
				} else {
					target = tabs.length - 1;
				}
				if ( tabs[ target ].tagName === 'A' ) {
					tabs.forEach( ( candidate, candidateIndex ) => {
						candidate.tabIndex = candidateIndex === target ? 0 : -1;
					} );
					tabs[ target ].focus();
					return;
				}
				tabs.forEach( ( candidate, candidateIndex ) => {
					const active = candidateIndex === target;
					candidate.setAttribute(
						'aria-selected',
						active ? 'true' : 'false'
					);
					candidate.tabIndex = active ? 0 : -1;
					const panel = root.querySelector(
						`#${ candidate.getAttribute( 'aria-controls' ) }`
					);
					if ( panel ) {
						panel.hidden = ! active;
					}
				} );
				tabs[ target ].focus();
			} );
		} );
	} );

	const editorClosers = new Map();
	root.querySelectorAll( '[data-pwmlang-edit-language]' ).forEach(
		( button ) => {
			const code = button.getAttribute( 'data-pwmlang-edit-language' );
			const editor = root.querySelector(
				`#pwmlang-language-editor-${ code }`
			);
			if ( ! editor ) {
				return;
			}
			editor.hidden = true;
			const setOpen = ( open ) => {
				editor.hidden = ! open;
				button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( open ) {
					editor.querySelector( 'input, select, button' )?.focus();
				} else {
					button.focus();
				}
			};
			editorClosers.set( code, () => setOpen( false ) );
			button.addEventListener( 'click', () => {
				setOpen( 'true' !== button.getAttribute( 'aria-expanded' ) );
			} );
			root.querySelector(
				`[data-pwmlang-close-language="${ code }"]`
			)?.addEventListener( 'click', () => setOpen( false ) );
		}
	);

	initLanguageMutations( root, ( code ) => editorClosers.get( code )?.() );
	if ( ! root.querySelector( '[data-pwmlang-language-settings]' ) ) {
		initLanguageOrdering( root );
	}
	initLanguageDeletionConfirmation( root );

	root.querySelectorAll( '[data-pwmlang-language-preset]' ).forEach(
		( select ) => {
			select.addEventListener( 'change', () => {
				const option = select.options[ select.selectedIndex ];
				const form = select.closest( 'form' );
				const details = form?.querySelector(
					'[data-pwmlang-language-details]'
				);
				if ( ! form ) {
					return;
				}
				if ( 'custom' === select.value ) {
					if ( details ) {
						details.open = true;
					}
					form.elements.namedItem( 'language[code]' )?.focus();
					return;
				}
				if ( ! option?.dataset.language ) {
					return;
				}
				const language = JSON.parse( option.dataset.language );
				[
					'code',
					'locale',
					'name',
					'native_name',
					'direction',
					'flag',
				].forEach( ( field ) => {
					const control = form.elements.namedItem(
						`language[${ field }]`
					);
					if ( control ) {
						control.value = language[ field ] || '';
					}
				} );
			} );
		}
	);

	const error = root.querySelector( '[data-pwmlang-error]' );
	if ( error ) {
		error.setAttribute( 'role', 'alert' );
		error.focus();
		if ( 'undefined' !== typeof window ) {
			window.addEventListener( 'load', () => error.focus(), {
				once: true,
			} );
		}
	}
}

if ( typeof document !== 'undefined' ) {
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () =>
			initSettings( document )
		);
	} else {
		initSettings( document );
	}
}
