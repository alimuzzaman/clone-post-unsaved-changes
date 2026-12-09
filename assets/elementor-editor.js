( function () {
	'use strict';

	const config = window.clonePostUnsavedChangesElementor;
	if ( ! config || ! config.endpoint || ! config.nonce ) {
		return;
	}

	const supportedDocTypes = [ 'wp-page', 'wp-post' ];
	const NEW_TAB_PREF_KEY = 'clonePostUnsavedChangesOpenInNewTab';
	const configuredType = window.elementor?.config?.document?.type;
	if (
		configuredType &&
		! supportedDocTypes.includes( String( configuredType ) )
	) {
		return;
	}

	const text = ( key, fallback ) => config[ key ] || fallback;

	const readNewTabPref = () => {
		try {
			return window.localStorage.getItem( NEW_TAB_PREF_KEY ) === '1';
		} catch ( e ) {
			return false;
		}
	};

	const writeNewTabPref = ( value ) => {
		try {
			window.localStorage.setItem( NEW_TAB_PREF_KEY, value ? '1' : '0' );
		} catch ( e ) {
			// Ignore storage errors in private browsing.
		}
	};

	const createId = () => {
		if ( window.crypto && window.crypto.randomUUID ) {
			return window.crypto.randomUUID();
		}

		const hex = () =>
			Math.floor( Math.random() * 0x100000000 )
				.toString( 16 )
				.padStart( 8, '0' );
		return `${ hex() }-${ hex().slice( 0, 4 ) }-4${ hex().slice(
			0,
			3
		) }-${ ( 8 + Math.floor( Math.random() * 4 ) ).toString(
			16
		) }${ hex().slice( 0, 3 ) }-${ hex() }${ hex().slice( 0, 4 ) }`;
	};

	const activeDocument = () => window.elementor?.documents?.getCurrent?.();

	const activeDocType = () => {
		const current = activeDocument();
		const type =
			current?.config?.type || window.elementor?.config?.document?.type;
		return type ? String( type ) : '';
	};

	const sourceId = () => {
		const current = activeDocument();
		const configured =
			current?.id || window.elementor?.config?.document?.id;
		if ( configured ) {
			return Number( configured );
		}

		return Number(
			new URLSearchParams( window.location.search ).get( 'post' )
		);
	};

	const sourceTitle = () => {
		const current = activeDocument();
		const editedTitle = current?.container?.settings?.get?.( 'post_title' );
		const title = editedTitle || window.elementor?.config?.document?.title;
		return (
			title ||
			document.title.replace( /\s*[-|].*$/, '' ) ||
			config.untitledText ||
			'Untitled'
		);
	};

	const buildCopyTitle = ( rawTitle ) => {
		const trimmed = String( rawTitle || '' ).trim();
		const suffix = text( 'copySuffix', ' (Copy)' );
		const wordMatch = suffix.match( /[\(（](.+?)[\)）]/ );
		const copyWord = wordMatch ? wordMatch[ 1 ].trim() : 'Copy';
		if ( ! trimmed ) {
			return suffix.trim() || `(${ copyWord })`;
		}
		const escapedWord = copyWord.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
		const numberedPattern = new RegExp(
			`^(.*?)\\s*[\\(（]${ escapedWord }(?:\\s+(\\d+))?[\\)）]$`,
			'iu'
		);
		const match = trimmed.match( numberedPattern );
		if ( match ) {
			const base = match[ 1 ].trim();
			const parsed = match[ 2 ] ? Number( match[ 2 ] ) : 1;
			const nextNum = parsed >= 1 ? parsed + 1 : 2;
			return base
				? `${ base } (${ copyWord } ${ nextNum })`
				: `(${ copyWord } ${ nextNum })`;
		}
		return `${ trimmed }${ suffix }`;
	};

	let pendingRequest = null;
	let inFlight = false;

	const captureDocument = () => {
		const docType = activeDocType();
		if ( docType && ! supportedDocTypes.includes( docType ) ) {
			throw new Error(
				text(
					'snapshotErrorText',
					'This Elementor document cannot be copied safely.'
				)
			);
		}

		const current = activeDocument();
		const container = current?.container;
		const settings = container?.settings;
		const elements = container?.model?.get?.( 'elements' );
		if (
			! settings ||
			'function' !== typeof settings.toJSON ||
			! elements ||
			'function' !== typeof elements.toJSON
		) {
			throw new Error(
				text(
					'snapshotErrorText',
					'This Elementor document cannot be copied safely.'
				)
			);
		}

		const snapshotSettings = settings.toJSON( { remove: [ 'default' ] } );
		const snapshotElements = elements.toJSON( {
			remove: [ 'default', 'editSettings', 'defaultEditSettings' ],
		} );
		if (
			! snapshotSettings ||
			'object' !== typeof snapshotSettings ||
			Array.isArray( snapshotSettings ) ||
			! Array.isArray( snapshotElements )
		) {
			throw new Error(
				text(
					'snapshotErrorText',
					'This Elementor document cannot be copied safely.'
				)
			);
		}

		// Elementor's own Save command adds persistent document defaults that
		// are not present in the model JSON. Mirror that step before sending
		// the snapshot so page-level settings stay intact on the new draft.
		const persistentKeys = window.elementor?.config?.persistent_keys;
		const defaults = settings.defaults;
		if ( Array.isArray( persistentKeys ) && defaults ) {
			for ( const key of persistentKeys ) {
				if (
					Object.prototype.hasOwnProperty.call( defaults, key ) &&
					! Object.prototype.hasOwnProperty.call(
						snapshotSettings,
						key
					)
				) {
					snapshotSettings[ key ] = defaults[ key ];
				}
			}
		}

		for ( const key of [
			'ID',
			'post_id',
			'post_status',
			'post_author',
			'post_title',
			'post_name',
			'post_date',
			'post_modified',
			'guid',
			'post_content',
			'post_excerpt',
		] ) {
			delete snapshotSettings[ key ];
		}

		try {
			return JSON.parse(
				JSON.stringify( {
					elements: snapshotElements,
					settings: snapshotSettings,
				} )
			);
		} catch ( error ) {
			throw new Error(
				text(
					'snapshotErrorText',
					'This Elementor document cannot be copied safely.'
				)
			);
		}
	};

	const frozenDocument = async () => {
		let lastError;
		for ( let attempt = 0; attempt < 25; attempt++ ) {
			try {
				return captureDocument();
			} catch ( caught ) {
				lastError = caught;
				if ( activeDocument() ) {
					break;
				}
				await new Promise( ( resolve ) =>
					window.setTimeout( resolve, 100 )
				);
			}
		}
		throw lastError instanceof Error
			? lastError
			: new Error(
					text(
						'snapshotErrorText',
						'This Elementor document cannot be copied safely.'
					)
			  );
	};

	const modal = document.createElement( 'dialog' );
	modal.className = 'cpuc-elementor-modal';
	const form = document.createElement( 'form' );
	form.method = 'dialog';
	const heading = document.createElement( 'h2' );
	heading.textContent = text( 'dialogTitle', 'Save as draft' );
	const titleLabel = document.createElement( 'label' );
	titleLabel.textContent = text( 'draftTitleLabel', 'Draft title' );
	const titleInput = document.createElement( 'input' );
	titleInput.dataset.cpucTitle = '';
	titleInput.required = true;
	titleInput.type = 'text';
	titleLabel.appendChild( titleInput );

	const newTabLabel = document.createElement( 'label' );
	newTabLabel.className = 'cpuc-elementor-checkbox';
	const newTabInput = document.createElement( 'input' );
	newTabInput.type = 'checkbox';
	newTabInput.dataset.cpucNewTab = '';
	newTabInput.checked = readNewTabPref();
	const newTabText = document.createElement( 'span' );
	newTabText.textContent = text(
		'openInNewTabLabel',
		'Open new draft in a new tab'
	);
	newTabLabel.append( newTabInput, newTabText );

	const errorEl = document.createElement( 'p' );
	errorEl.dataset.cpucError = '';
	errorEl.hidden = true;
	errorEl.setAttribute( 'role', 'alert' );

	const successEl = document.createElement( 'p' );
	successEl.dataset.cpucSuccess = '';
	successEl.hidden = true;
	successEl.setAttribute( 'role', 'status' );
	const successText = document.createElement( 'span' );
	const openDraftLink = document.createElement( 'a' );
	openDraftLink.target = '_blank';
	openDraftLink.rel = 'noopener noreferrer';
	openDraftLink.textContent = text( 'openDraftText', 'Open draft' );
	successEl.append( successText, ' ', openDraftLink );

	const menu = document.createElement( 'menu' );
	const cancel = document.createElement( 'button' );
	cancel.type = 'button';
	cancel.value = 'cancel';
	cancel.className = 'cpuc-elementor-btn-secondary';
	cancel.textContent = text( 'cancelText', 'Cancel' );
	const confirm = document.createElement( 'button' );
	confirm.type = 'submit';
	confirm.dataset.cpucConfirm = '';
	confirm.value = 'default';
	confirm.className = 'cpuc-elementor-btn-primary';
	confirm.textContent = text( 'copyText', 'Save As' );
	menu.append( cancel, confirm );
	form.append( heading, titleLabel, newTabLabel, errorEl, successEl, menu );
	modal.appendChild( form );
	document.body.appendChild( modal );

	const showError = ( message ) => {
		errorEl.textContent = message || config.errorText;
		errorEl.hidden = false;
	};

	modal.addEventListener( 'cancel', ( event ) => {
		if ( inFlight ) {
			event.preventDefault();
			return;
		}
		pendingRequest = null;
	} );

	cancel.addEventListener( 'click', () => {
		if ( inFlight ) {
			return;
		}
		pendingRequest = null;
		modal.close( 'cancel' );
	} );

	const button = document.createElement( 'button' );
	button.className = 'cpuc-elementor-save-as';
	button.type = 'button';
	button.textContent = text( 'copyText', 'Save As' );
	button.addEventListener( 'click', () => {
		pendingRequest = null;
		inFlight = false;
		titleInput.value = buildCopyTitle( sourceTitle() );
		titleInput.disabled = false;
		newTabInput.checked = readNewTabPref();
		newTabInput.disabled = false;
		confirm.disabled = false;
		confirm.hidden = false;
		cancel.disabled = false;
		cancel.textContent = text( 'cancelText', 'Cancel' );
		confirm.textContent = text( 'copyText', 'Save As' );
		errorEl.hidden = true;
		successEl.hidden = true;
		modal.showModal();
		titleInput.focus();
		titleInput.select();
	} );
	document.body.appendChild( button );

	modal
		.querySelector( 'form' )
		.addEventListener( 'submit', async ( event ) => {
			if (
				event.submitter &&
				! event.submitter.matches( '[data-cpuc-confirm]' )
			) {
				return;
			}

			event.preventDefault();
			if ( inFlight ) {
				return;
			}
			const title = titleInput.value.trim();
			const postId = sourceId();
			if ( ! title || ! Number.isInteger( postId ) || postId < 1 ) {
				showError( config.errorText );
				return;
			}

			const openInNewTab = Boolean( newTabInput.checked );
			writeNewTabPref( openInNewTab );

			inFlight = true;
			confirm.disabled = true;
			cancel.disabled = true;
			confirm.textContent = text( 'creatingText', 'Creating…' );
			errorEl.hidden = true;
			successEl.hidden = true;

			let preopenedTab = null;
			try {
				if (
					! pendingRequest ||
					pendingRequest.source_id !== postId ||
					pendingRequest.copy_title !== title
				) {
					const elementor = await frozenDocument();
					pendingRequest = {
						source_id: postId,
						request_id: createId(),
						copy_title: title,
						editor: 'elementor',
						edited: { elementor },
					};
				}

				if ( openInNewTab ) {
					preopenedTab = window.open( '', '_blank' );
					if ( preopenedTab ) {
						preopenedTab.opener = null;
					}
				}

				const activeNonce = window.wpApiSettings?.nonce || config.nonce;
				const response = await window.fetch( config.endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': activeNonce,
					},
					body: JSON.stringify( pendingRequest ),
				} );
				const rawText = await response.text();
				let result = {};
				if ( rawText ) {
					try {
						result = JSON.parse( rawText );
					} catch ( parseError ) {
						result = {};
					}
				}
				if ( ! response.ok || ! result.edit_url ) {
					if ( response.status >= 400 && response.status < 500 ) {
						pendingRequest = null;
					}
					throw new Error( result.message || config.errorText );
				}

				pendingRequest = null;
				inFlight = false;
				cancel.disabled = false;

				if ( openInNewTab ) {
					let opened = false;
					if ( preopenedTab && ! preopenedTab.closed ) {
						preopenedTab.location.replace( result.edit_url );
						opened = true;
					} else {
						const fallback = window.open(
							result.edit_url,
							'_blank',
							'noopener,noreferrer'
						);
						opened = null !== fallback;
					}
					openDraftLink.href = result.edit_url;
					successText.textContent = opened
						? text(
								'openedInNewTabText',
								'Draft created and opened in a new tab.'
						  )
						: text(
								'popupBlockedText',
								'Draft created. Your browser blocked opening a new tab.'
						  );
					successEl.hidden = false;
					titleInput.disabled = true;
					newTabInput.disabled = true;
					confirm.hidden = true;
					cancel.textContent = text( 'closeText', 'Close' );
					( opened ? cancel : openDraftLink ).focus();
					return;
				}

				confirm.textContent = text( 'openingText', 'Opening…' );
				window.location.assign( result.edit_url );
			} catch ( caught ) {
				if ( preopenedTab && ! preopenedTab.closed ) {
					preopenedTab.close();
				}
				inFlight = false;
				showError(
					caught instanceof Error ? caught.message : config.errorText
				);
				confirm.disabled = false;
				cancel.disabled = false;
				confirm.textContent = text( 'copyText', 'Save As' );
			}
		} );
} )();
