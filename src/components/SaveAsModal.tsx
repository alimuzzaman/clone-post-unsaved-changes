/**
 * The Save As dialog: title for the copy, plus the "don't ask", open-in-new-tab,
 * and button-visibility preferences.
 */
import type { FormEvent } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { select } from '@wordpress/data';
import { useState, useEffect, useRef } from '@wordpress/element';
import {
	Button,
	Modal,
	TextControl,
	CheckboxControl,
	Notice,
	Flex,
} from '@wordpress/components';
import { getPref, setPref, PREF_KEYS } from '../preferences';
import {
	createDraftCopy,
	redirectToEditor,
	preopenDraftTab,
	closePreopenedDraftTab,
	openDraft,
	errorMessage,
	isDeterministicClientError,
} from '../api/draft';
import {
	buildDraftRequest,
	deepEqual,
	getNonInheritedDirtyFields,
	resolveTaxonomiesForPostType,
} from '../api/payload';
import type { DraftRequest } from '../types';

export interface SaveAsModalProps {
	defaultTitle: string;
	onClose: () => void;
	hideToolbar: boolean;
	hideSidebar: boolean;
	onToggleToolbar: ( hide: boolean ) => void;
	onToggleSidebar: ( hide: boolean ) => void;
}

export const SaveAsModal = ( {
	defaultTitle,
	onClose,
	hideToolbar,
	hideSidebar,
	onToggleToolbar,
	onToggleSidebar,
}: SaveAsModalProps ) => {
	const [ title, setTitle ] = useState( defaultTitle );
	const [ dontAsk, setDontAsk ] = useState( () =>
		getPref( PREF_KEYS.skipModal )
	);
	const [ openInNewTab, setOpenInNewTab ] = useState( () =>
		getPref( PREF_KEYS.openInNewTab )
	);
	const [ busy, setBusy ] = useState( false );
	const [ isComplete, setIsComplete ] = useState( false );
	const [ createdEditUrl, setCreatedEditUrl ] = useState( '' );
	const [ popupBlocked, setPopupBlocked ] = useState( false );
	const [ copiedLink, setCopiedLink ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ pendingRequest, setPendingRequest ] =
		useState< DraftRequest | null >( null );

	const titleWrapRef = useRef< HTMLDivElement | null >( null );
	const openDraftLinkRef = useRef< HTMLAnchorElement | null >( null );
	const closeButtonRef = useRef< HTMLButtonElement | null >( null );
	const mountedRef = useRef( true );
	const redirectTimerRef = useRef< number | null >( null );
	const copiedTimerRef = useRef< number | null >( null );

	const nonInheritedFields = getNonInheritedDirtyFields();
	const hasNonPostChanges = Boolean(
		(
			select( 'core/editor' ) as unknown as {
				hasNonPostEntityChanges?: () => boolean;
			}
		 )?.hasNonPostEntityChanges?.()
	);

	useEffect( () => {
		mountedRef.current = true;
		const input = titleWrapRef.current?.querySelector( 'input' );
		if ( input ) {
			input.focus();
			input.select();
		}
		return () => {
			mountedRef.current = false;
			if ( redirectTimerRef.current !== null ) {
				window.clearTimeout( redirectTimerRef.current );
			}
			if ( copiedTimerRef.current !== null ) {
				window.clearTimeout( copiedTimerRef.current );
			}
		};
	}, [] );

	useEffect( () => {
		if ( ! isComplete ) {
			return;
		}
		if ( popupBlocked && openDraftLinkRef.current ) {
			openDraftLinkRef.current.focus();
		} else if ( openInNewTab && closeButtonRef.current ) {
			closeButtonRef.current.focus();
		}
	}, [ isComplete, popupBlocked, openInNewTab ] );

	const copyDraftLink = async () => {
		if ( ! createdEditUrl || ! navigator.clipboard?.writeText ) {
			return;
		}
		try {
			await navigator.clipboard.writeText( createdEditUrl );
			if ( mountedRef.current ) {
				setCopiedLink( true );
				if ( copiedTimerRef.current !== null ) {
					window.clearTimeout( copiedTimerRef.current );
				}
				copiedTimerRef.current = window.setTimeout( () => {
					if ( mountedRef.current ) {
						setCopiedLink( false );
					}
				}, 2000 );
			}
		} catch ( e ) {
			// Clipboard write is optional; the link itself stays clickable.
		}
	};

	const submit = async () => {
		if ( busy || isComplete ) {
			return;
		}
		const copyTitle = title.trim();
		if ( ! copyTitle ) {
			setError(
				__(
					'Please enter a title for the copy.',
					'clone-post-unsaved-changes'
				)
			);
			const input = titleWrapRef.current?.querySelector( 'input' );
			input?.focus();
			return;
		}

		// Pre-open a blank tab synchronously inside the submit gesture so
		// popup blockers do not block opening the draft after fetch resolves.
		const preopenedTab = preopenDraftTab( openInNewTab );

		setBusy( true );
		setError( '' );
		setPopupBlocked( false );
		setCopiedLink( false );
		setPref( PREF_KEYS.skipModal, dontAsk );
		setPref( PREF_KEYS.openInNewTab, openInNewTab );

		try {
			const editor = select( 'core/editor' ) as unknown as {
				getEditedPostAttribute?: ( attr: string ) => unknown;
			};
			const postType = String(
				editor?.getEditedPostAttribute?.( 'type' ) || 'post'
			);
			const taxonomies = await resolveTaxonomiesForPostType( postType );
			const nextRequest = buildDraftRequest( copyTitle, taxonomies );
			// Reuse the complete first payload when retrying identical edits.
			// The server's request ID then makes a lost response safe to retry
			// without creating a second draft.
			const request =
				pendingRequest &&
				pendingRequest.source_id === nextRequest.source_id &&
				pendingRequest.copy_title === nextRequest.copy_title &&
				deepEqual( pendingRequest.edited, nextRequest.edited )
					? pendingRequest
					: nextRequest;
			if ( mountedRef.current ) {
				setPendingRequest( request );
			}

			const newPost = await createDraftCopy( request );
			if ( ! mountedRef.current ) {
				closePreopenedDraftTab( preopenedTab );
				return;
			}

			setCreatedEditUrl( newPost.edit_url );
			setIsComplete( true );
			setBusy( false );

			if ( openInNewTab ) {
				const opened = openDraft(
					newPost.edit_url,
					true,
					preopenedTab
				);
				if ( ! opened ) {
					setPopupBlocked( true );
				}
			} else {
				redirectTimerRef.current = window.setTimeout(
					() => redirectToEditor( newPost.edit_url ),
					350
				);
			}
		} catch ( err ) {
			closePreopenedDraftTab( preopenedTab );
			if ( ! mountedRef.current ) {
				return;
			}
			if ( isDeterministicClientError( err ) ) {
				setPendingRequest( null );
			}
			// Keep the modal open so the user can retry / adjust the title.
			setError( errorMessage( err ) );
			setBusy( false );
		}
	};

	const handleSubmit = ( event: FormEvent< HTMLFormElement > ) => {
		event.preventDefault();
		submit();
	};

	let submitLabel = __( 'Create draft', 'clone-post-unsaved-changes' );
	if ( busy ) {
		submitLabel = __( 'Creating…', 'clone-post-unsaved-changes' );
	} else if ( isComplete ) {
		submitLabel = openInNewTab
			? __( 'Draft created', 'clone-post-unsaved-changes' )
			: __( 'Opening…', 'clone-post-unsaved-changes' );
	}

	let successMessage = __(
		'Draft created. Opening it now…',
		'clone-post-unsaved-changes'
	);
	if ( openInNewTab ) {
		successMessage = popupBlocked
			? __(
					'Draft created. Your browser blocked opening a new tab.',
					'clone-post-unsaved-changes'
			  )
			: __(
					'Draft created and opened in a new tab.',
					'clone-post-unsaved-changes'
			  );
	}

	return (
		<Modal
			title={ __( 'Save As', 'clone-post-unsaved-changes' ) }
			onRequestClose={ busy ? () => undefined : onClose }
			isDismissible={ ! busy }
			shouldCloseOnEsc={ ! busy }
			shouldCloseOnClickOutside={ ! busy }
			focusOnMount={ false }
		>
			<form onSubmit={ handleSubmit } noValidate>
				{ error && (
					<div style={ { marginBottom: '12px' } }>
						<Notice status="error" isDismissible={ false }>
							{ sprintf(
								// translators: %s: the error message returned by the server.
								__(
									'Could not create the copy: %s',
									'clone-post-unsaved-changes'
								),
								error
							) }
						</Notice>
					</div>
				) }
				{ ! isComplete && nonInheritedFields.length > 0 && (
					<div style={ { marginBottom: '12px' } }>
						<Notice status="warning" isDismissible={ false }>
							{ sprintf(
								// translators: %s: comma-separated list of core publishing fields (e.g. slug, publish date).
								__(
									'Unsaved changes to %s will not be copied because new drafts start with fresh publishing settings.',
									'clone-post-unsaved-changes'
								),
								nonInheritedFields.join( ', ' )
							) }
						</Notice>
					</div>
				) }
				{ ! isComplete && hasNonPostChanges && (
					<div style={ { marginBottom: '12px' } }>
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Edits to synced patterns or template parts are saved globally and will not be isolated to this draft.',
								'clone-post-unsaved-changes'
							) }
						</Notice>
					</div>
				) }
				{ isComplete && (
					<div style={ { marginBottom: '12px' } }>
						<Notice status="success" isDismissible={ false }>
							{ successMessage }{ ' ' }
							{ createdEditUrl && (
								<>
									<a
										ref={ openDraftLinkRef }
										href={ createdEditUrl }
										target={
											openInNewTab ? '_blank' : undefined
										}
										rel={
											openInNewTab
												? 'noopener noreferrer'
												: undefined
										}
									>
										{ __(
											'Open draft',
											'clone-post-unsaved-changes'
										) }
									</a>
									{ typeof navigator !== 'undefined' &&
										typeof navigator.clipboard
											?.writeText === 'function' && (
											<>
												{ ' · ' }
												<Button
													variant="link"
													onClick={ copyDraftLink }
												>
													{ copiedLink
														? __(
																'Copied!',
																'clone-post-unsaved-changes'
														  )
														: __(
																'Copy link',
																'clone-post-unsaved-changes'
														  ) }
												</Button>
											</>
										) }
								</>
							) }
						</Notice>
					</div>
				) }
				<div ref={ titleWrapRef }>
					<TextControl
						label={ __(
							'Title for the copy',
							'clone-post-unsaved-changes'
						) }
						value={ title }
						onChange={ ( next ) => {
							setTitle( next );
							if ( error ) {
								setError( '' );
							}
						} }
						readOnly={ busy || isComplete }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</div>
				<div style={ { marginTop: '16px' } }>
					<CheckboxControl
						label={ __(
							'Open new draft in a new tab',
							'clone-post-unsaved-changes'
						) }
						help={ __(
							'Keep this editor tab and its unsaved changes open.',
							'clone-post-unsaved-changes'
						) }
						checked={ openInNewTab }
						onChange={ setOpenInNewTab }
						disabled={ busy || isComplete }
						__nextHasNoMarginBottom
					/>
				</div>
				<div style={ { marginTop: '12px' } }>
					<CheckboxControl
						label={ __(
							"Don't ask next time",
							'clone-post-unsaved-changes'
						) }
						help={ __(
							'You can reopen this dialog by Ctrl/⌘-clicking the “Save As” button.',
							'clone-post-unsaved-changes'
						) }
						checked={ dontAsk }
						onChange={ setDontAsk }
						disabled={ busy || isComplete }
						__nextHasNoMarginBottom
					/>
				</div>
				<div style={ { marginTop: '16px' } }>
					<CheckboxControl
						label={ __(
							'Hide the toolbar button',
							'clone-post-unsaved-changes'
						) }
						checked={ hideToolbar }
						onChange={ onToggleToolbar }
						disabled={ busy }
						__nextHasNoMarginBottom
					/>
				</div>
				<div style={ { marginTop: '12px' } }>
					<CheckboxControl
						label={ __(
							'Hide the sidebar button',
							'clone-post-unsaved-changes'
						) }
						help={ __(
							'The “Save As” item in the ⋮ menu and Command Palette always stay available.',
							'clone-post-unsaved-changes'
						) }
						checked={ hideSidebar }
						onChange={ onToggleSidebar }
						disabled={ busy }
						__nextHasNoMarginBottom
					/>
				</div>
				<Flex
					justify="flex-end"
					gap={ 3 }
					style={ { marginTop: '24px' } }
				>
					<Button
						ref={ closeButtonRef }
						variant="tertiary"
						onClick={ onClose }
						disabled={ busy }
					>
						{ isComplete
							? __( 'Close', 'clone-post-unsaved-changes' )
							: __( 'Cancel', 'clone-post-unsaved-changes' ) }
					</Button>
					<Button
						type="submit"
						variant="primary"
						isBusy={ busy }
						disabled={ isComplete }
						aria-disabled={ busy || ! title.trim() || undefined }
						__next40pxDefaultSize
					>
						{ submitLabel }
					</Button>
				</Flex>
			</form>
		</Modal>
	);
};
