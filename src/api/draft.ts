/**
 * REST client for the server-owned draft clone endpoint.
 */
import { __, sprintf } from '@wordpress/i18n';
import { dispatch, select } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import {
	buildDraftRequest,
	deepEqual,
	getNonInheritedDirtyFields,
	resolveTaxonomiesForPostType,
} from './payload';
import { getPref, PREF_KEYS } from '../preferences';
import type { DraftRequest, DraftResponse } from '../types';

let pendingQuickCopyRequest: DraftRequest | null = null;
let quickCopyInFlight = false;
const quickCopyListeners = new Set< ( busy: boolean ) => void >();

const setQuickCopyBusy = ( busy: boolean ): void => {
	quickCopyInFlight = busy;
	for ( const listener of quickCopyListeners ) {
		listener( busy );
	}
};

export const isQuickCopyBusy = (): boolean => quickCopyInFlight;

export const subscribeQuickCopyBusy = (
	listener: ( busy: boolean ) => void
): ( () => void ) => {
	quickCopyListeners.add( listener );
	return () => {
		quickCopyListeners.delete( listener );
	};
};

// Creates a draft through the plugin endpoint. The request UUID means a caller
// can safely retry the identical payload after a transport failure.
export const createDraftCopy = async (
	request: string | DraftRequest
): Promise< DraftResponse > => {
	const payload =
		typeof request === 'string' ? buildDraftRequest( request ) : request;
	const newPost = await apiFetch< DraftResponse >( {
		path: '/clone-post-unsaved-changes/v1/drafts',
		method: 'POST',
		data: payload,
	} );

	if ( ! newPost || ! newPost.id || ! newPost.edit_url ) {
		throw new Error(
			__(
				'No draft edit link was returned by the server.',
				'clone-post-unsaved-changes'
			)
		);
	}
	return newPost;
};

export const redirectToEditor = ( editUrl: string ): void => {
	window.location.href = editUrl;
};

/**
 * Synchronously reserve a new browser tab inside a user gesture before
 * awaiting the REST response so Safari/Firefox/Chrome popup blockers do not
 * block `openInNewTab`.
 *
 * @param openInNewTab Whether to reserve a new browser tab.
 */
export const preopenDraftTab = ( openInNewTab: boolean ): Window | null => {
	if ( ! openInNewTab ) {
		return null;
	}
	try {
		const tab = window.open( '', '_blank' );
		if ( tab ) {
			tab.opener = null;
			tab.document.title = __(
				'Creating draft…',
				'clone-post-unsaved-changes'
			);
		}
		return tab;
	} catch ( e ) {
		return null;
	}
};

/**
 * Close a pre-opened draft tab if the request fails before receiving a URL.
 *
 * @param tab Pre-opened window reference or null.
 */
export const closePreopenedDraftTab = ( tab: Window | null ): void => {
	if ( tab && ! tab.closed ) {
		try {
			tab.close();
		} catch ( e ) {
			// Ignore cross-origin / closed window errors.
		}
	}
};

/**
 * Open the new draft either in a pre-opened/new tab (avoiding beforeunload
 * prompts on the source post) or by navigating the current window.
 *
 * Returns true when opened/redirected, or false if a popup blocker blocked the
 * new-tab call.
 *
 * @param editUrl      URL of the created draft editor screen.
 * @param openInNewTab Whether to open the draft in a new browser tab.
 * @param preopenedTab Optional tab pre-opened synchronously before fetch.
 */
export const openDraft = (
	editUrl: string,
	openInNewTab: boolean,
	preopenedTab: Window | null = null
): boolean => {
	if ( openInNewTab ) {
		if ( preopenedTab && ! preopenedTab.closed ) {
			preopenedTab.location.replace( editUrl );
			return true;
		}
		const opened = window.open( editUrl, '_blank', 'noopener,noreferrer' );
		return null !== opened;
	}
	redirectToEditor( editUrl );
	return true;
};

// Abandon a failed skip-modal request when the user reopens the dialog.
export const resetQuickCopyRequest = (): void => {
	pendingQuickCopyRequest = null;
};

export const isDeterministicClientError = ( err: unknown ): boolean => {
	if ( ! err || typeof err !== 'object' ) {
		return false;
	}
	if ( typeof Response !== 'undefined' && err instanceof Response ) {
		return err.status >= 400 && err.status < 500;
	}
	if ( 'data' in err ) {
		const data = ( err as { data?: { status?: unknown } } ).data;
		if (
			data &&
			typeof data.status === 'number' &&
			data.status >= 400 &&
			data.status < 500
		) {
			return true;
		}
	}
	return false;
};

export const errorMessage = ( err: unknown ): string => {
	if ( typeof Response !== 'undefined' && err instanceof Response ) {
		const statusLabel = `HTTP ${ err.status } ${ err.statusText }`.trim();
		return (
			statusLabel || __( 'Unknown error', 'clone-post-unsaved-changes' )
		);
	}
	if ( err && typeof err === 'object' && 'message' in err ) {
		const { message } = err as { message?: unknown };
		if ( typeof message === 'string' && message ) {
			return message;
		}
	}
	return __( 'Unknown error', 'clone-post-unsaved-changes' );
};

// Copy straight away (used when the user opted out of the dialog), surfacing any
// endpoint or preflight failure as an editor snackbar notice. Keep the complete
// request after a transport/5xx failure so clicking Save As again with identical
// edits reuses the same request_id and cannot create a duplicate draft.
export const quickCopy = async ( title: string ): Promise< void > => {
	if ( quickCopyInFlight ) {
		return;
	}

	const openInNewTab = getPref( PREF_KEYS.openInNewTab );
	const preopenedTab = preopenDraftTab( openInNewTab );
	setQuickCopyBusy( true );

	let request: DraftRequest;
	try {
		const editor = select( 'core/editor' ) as unknown as {
			getEditedPostAttribute?: ( attr: string ) => unknown;
		};
		const postType = String(
			editor?.getEditedPostAttribute?.( 'type' ) || 'post'
		);
		const taxonomies = await resolveTaxonomiesForPostType( postType );
		const nextRequest = buildDraftRequest( title, taxonomies );
		if (
			pendingQuickCopyRequest &&
			pendingQuickCopyRequest.source_id === nextRequest.source_id &&
			pendingQuickCopyRequest.copy_title === nextRequest.copy_title &&
			deepEqual( pendingQuickCopyRequest.edited, nextRequest.edited )
		) {
			request = pendingQuickCopyRequest;
		} else {
			request = nextRequest;
			pendingQuickCopyRequest = request;
		}
	} catch ( err ) {
		closePreopenedDraftTab( preopenedTab );
		pendingQuickCopyRequest = null;
		setQuickCopyBusy( false );
		( dispatch( 'core/notices' ) as any ).createErrorNotice(
			sprintf(
				// translators: %s: the error message returned by the server.
				__( 'Save As failed: %s', 'clone-post-unsaved-changes' ),
				errorMessage( err )
			),
			{ type: 'snackbar' }
		);
		return;
	}

	try {
		const newPost = await createDraftCopy( request );
		pendingQuickCopyRequest = null;
		setQuickCopyBusy( false );

		const skippedFields = getNonInheritedDirtyFields();
		const skippedNote =
			skippedFields.length > 0
				? ' ' +
				  sprintf(
						/* translators: %s: comma-separated list of core publishing fields (e.g. slug, publish date). */
						__( '(Skipped %s.)', 'clone-post-unsaved-changes' ),
						skippedFields.join( ', ' )
				  )
				: '';

		if ( openInNewTab ) {
			const opened = openDraft( newPost.edit_url, true, preopenedTab );
			const baseText = opened
				? __(
						'Draft created and opened in a new tab.',
						'clone-post-unsaved-changes'
				  )
				: __(
						'Draft created. Your browser blocked the new tab.',
						'clone-post-unsaved-changes'
				  );
			( dispatch( 'core/notices' ) as any ).createSuccessNotice(
				baseText + skippedNote,
				{
					type: 'snackbar',
					actions: [
						{
							label: __(
								'Open draft',
								'clone-post-unsaved-changes'
							),
							onClick: () =>
								window.open(
									newPost.edit_url,
									'_blank',
									'noopener,noreferrer'
								),
						},
					],
				}
			);
			return;
		}

		( dispatch( 'core/notices' ) as any ).createSuccessNotice(
			__(
				'Draft created. Opening it now…',
				'clone-post-unsaved-changes'
			) + skippedNote,
			{
				type: 'snackbar',
				actions: [
					{
						label: __( 'Open draft', 'clone-post-unsaved-changes' ),
						url: newPost.edit_url,
					},
				],
			}
		);
		window.setTimeout( () => redirectToEditor( newPost.edit_url ), 350 );
	} catch ( err ) {
		closePreopenedDraftTab( preopenedTab );
		if ( isDeterministicClientError( err ) ) {
			pendingQuickCopyRequest = null;
		}
		setQuickCopyBusy( false );
		( dispatch( 'core/notices' ) as any ).createErrorNotice(
			sprintf(
				// translators: %s: the error message returned by the server.
				__( 'Save As failed: %s', 'clone-post-unsaved-changes' ),
				errorMessage( err )
			),
			{ type: 'snackbar' }
		);
	}
};
