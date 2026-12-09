/**
 * The editor plugin: renders the Save As affordances (header toolbar button,
 * sidebar button, always-available ⋮ menu item, and Command Palette command)
 * and owns the dialog + visibility state.
 */
import type { ComponentType, ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { dispatch, select, useSelect } from '@wordpress/data';
import {
	useState,
	useCallback,
	useEffect,
	createPortal,
} from '@wordpress/element';
import { Button, KeyboardShortcuts } from '@wordpress/components';
import { PluginPostStatusInfo, PluginMoreMenuItem } from '@wordpress/editor';
import { copy } from '@wordpress/icons';
import {
	getPref,
	setPref,
	usePref,
	migrateLegacyPreferences,
	PREF_KEYS,
} from '../preferences';
import {
	quickCopy,
	resetQuickCopyRequest,
	isQuickCopyBusy,
	subscribeQuickCopyBusy,
} from '../api/draft';
import { useToolbarSlot } from '../hooks/useToolbarSlot';
import { buildCopyTitle } from '../title';
import type { BlockEditorConfig } from '../types';
import { SaveAsModal } from './SaveAsModal';

type ClickEvent = Pick< MouseEvent, 'ctrlKey' | 'metaKey' | 'altKey' >;

type CommandsDispatch = {
	registerCommand?: ( command: {
		name: string;
		label: string;
		icon?: unknown;
		callback: ( context: { close: () => void } ) => void;
	} ) => void;
	unregisterCommand?: ( name: string ) => void;
};

type KeyboardShortcutsDispatch = {
	registerShortcut?: ( config: {
		name: string;
		category?: string;
		description: string;
		keyCombination?: {
			modifier: string;
			character: string;
		};
	} ) => void;
	unregisterShortcut?: ( name: string ) => void;
};

// WordPress's generated types for these editor slot components are incomplete
// (children typed as a DOM `Element`, or omitted entirely), so re-type them
// locally to accept React children.
const PostStatusInfo = PluginPostStatusInfo as unknown as ComponentType< {
	children?: ReactNode;
} >;
const MoreMenuItem = PluginMoreMenuItem as unknown as ComponentType< {
	icon?: unknown;
	onClick?: () => void;
	shortcut?: { display: string; ariaLabel: string };
	children?: ReactNode;
} >;

const UNSUPPORTED_POST_TYPES = new Set( [
	'attachment',
	'product_variation',
	'elementor_library',
	'wp_template',
	'wp_template_part',
	'wp_navigation',
	'wp_block',
	'wp_global_styles',
] );

const UNSUPPORTED_STATUSES = new Set( [ 'trash', 'auto-draft' ] );

const getServerConfig = (): BlockEditorConfig | undefined =>
	(
		window as Window & {
			clonePostUnsavedChangesConfig?: BlockEditorConfig;
		}
	 ).clonePostUnsavedChangesConfig;

const isApplePlatform = (): boolean =>
	typeof navigator !== 'undefined' &&
	/Mac|iPod|iPhone|iPad/i.test( navigator.platform || navigator.userAgent );

const getCurrentCopyTitle = (): string => {
	const editor = select( 'core/editor' ) as unknown as {
		getEditedPostAttribute?: ( attribute: string ) => unknown;
	};
	return buildCopyTitle(
		String( editor?.getEditedPostAttribute?.( 'title' ) || '' )
	);
};

export const SaveAsPlugin = () => {
	const [ isOpen, setIsOpen ] = useState( false );
	const [ modalDefaultTitle, setModalDefaultTitle ] = useState( '' );
	const [ quickCopying, setQuickCopying ] = useState( isQuickCopyBusy() );
	const [ isNarrowViewport, setIsNarrowViewport ] = useState( () =>
		typeof window !== 'undefined' && typeof window.matchMedia === 'function'
			? window.matchMedia( '(max-width: 600px)' ).matches
			: false
	);
	const hideToolbar = usePref( PREF_KEYS.hideToolbar );
	// The sidebar button is hidden by default (the toolbar button, ⋮ menu item,
	// and Command Palette remain); users can opt back in from the dialog.
	const hideSidebar = usePref( PREF_KEYS.hideSidebar, true );

	useEffect( () => {
		migrateLegacyPreferences();
		return subscribeQuickCopyBusy( setQuickCopying );
	}, [] );

	useEffect( () => {
		if (
			typeof window === 'undefined' ||
			typeof window.matchMedia !== 'function'
		) {
			return undefined;
		}
		const media = window.matchMedia( '(max-width: 600px)' );
		const update = () => setIsNarrowViewport( media.matches );
		update();
		media.addEventListener?.( 'change', update );
		return () => media.removeEventListener?.( 'change', update );
	}, [] );

	const toggleHideToolbar = ( hide: boolean ) => {
		setPref( PREF_KEYS.hideToolbar, hide );
	};
	const toggleHideSidebar = ( hide: boolean ) => {
		setPref( PREF_KEYS.hideSidebar, hide );
	};

	// Keep title out of useSelect so typing in the title field does not
	// re-render the entire plugin on every keystroke.
	const { canCopy, showIconLabels } = useSelect(
		( sel: ( store: string ) => any ) => {
			const editor = sel( 'core/editor' );
			if (
				! editor ||
				typeof editor.isEditedPostNew !== 'function' ||
				typeof editor.getEditedPostAttribute !== 'function'
			) {
				return { canCopy: false, showIconLabels: false };
			}

			const editorSettings = editor.getEditorSettings?.();
			const blockEditorSettings =
				sel( 'core/block-editor' )?.getSettings?.();
			if (
				editorSettings?.isPreviewMode ||
				blockEditorSettings?.isPreviewMode
			) {
				return { canCopy: false, showIconLabels: false };
			}

			const postId = Number( editor.getCurrentPostId?.() || 0 );
			const isNew = Boolean( editor.isEditedPostNew() );
			const postType = String(
				editor.getCurrentPostType?.() ||
					editor.getEditedPostAttribute( 'type' ) ||
					''
			);
			const status = String(
				editor.getEditedPostAttribute( 'status' ) || ''
			);
			const hasIconLabels = Boolean(
				sel( 'core/preferences' )?.get?.( 'core', 'showIconLabels' )
			);

			if (
				! postId ||
				isNew ||
				! postType ||
				UNSUPPORTED_POST_TYPES.has( postType ) ||
				UNSUPPORTED_STATUSES.has( status )
			) {
				return { canCopy: false, showIconLabels: hasIconLabels };
			}

			const core = sel( 'core' );
			// Pre-warm taxonomy resolution so custom taxonomy rest_base values
			// are available synchronously before Save As runs.
			core?.getTaxonomies?.( { type: postType } );

			const serverConfig = getServerConfig();
			if ( serverConfig && serverConfig.currentPostId === postId ) {
				return {
					canCopy: serverConfig.canCloneCurrentPost !== false,
					showIconLabels: hasIconLabels,
				};
			}

			const postTypeObject = core?.getPostType?.( postType );
			if ( postTypeObject && postTypeObject.viewable === false ) {
				return { canCopy: false, showIconLabels: hasIconLabels };
			}

			const canCreate = core?.canUser?.( 'create', {
				kind: 'postType',
				name: postType,
			} );
			if ( canCreate === false ) {
				return { canCopy: false, showIconLabels: hasIconLabels };
			}

			return { canCopy: true, showIconLabels: hasIconLabels };
		},
		[]
	);

	// Only inject the toolbar button on an eligible, visible-toolbar post.
	const toolbarSlot = useToolbarSlot( canCopy && ! hideToolbar );

	const openDialog = useCallback( () => {
		resetQuickCopyRequest();
		setModalDefaultTitle( getCurrentCopyTitle() );
		setIsOpen( true );
	}, [] );

	// Shared Save As trigger. Button clicks allow Ctrl/⌘/Alt-click to force the
	// dialog even when "Don't ask next time" is enabled; keyboard shortcut and
	// Command Palette respect the preference without treating shortcut modifiers
	// as a force override.
	const triggerSaveAs = useCallback(
		( forceDialog = false ) => {
			if ( isOpen || quickCopying ) {
				return;
			}
			if ( getPref( PREF_KEYS.skipModal ) && ! forceDialog ) {
				quickCopy( getCurrentCopyTitle() );
				return;
			}
			openDialog();
		},
		[ isOpen, quickCopying, openDialog ]
	);

	const handleButtonClick = useCallback(
		( event?: ClickEvent ) => {
			const force = !! (
				event &&
				( event.ctrlKey || event.metaKey || event.altKey )
			);
			triggerSaveAs( force );
		},
		[ triggerSaveAs ]
	);

	const handleShortcut = useCallback(
		( event: KeyboardEvent ) => {
			event.preventDefault();
			triggerSaveAs( false );
		},
		[ triggerSaveAs ]
	);

	// Register shortcut metadata in Gutenberg's Keyboard Shortcuts help modal.
	useEffect( () => {
		if ( ! canCopy ) {
			return undefined;
		}
		const shortcutName = 'clone-post-unsaved-changes/save-as';
		let shortcutsStore: KeyboardShortcutsDispatch | undefined;
		try {
			shortcutsStore = dispatch(
				'core/keyboard-shortcuts'
			) as unknown as KeyboardShortcutsDispatch | undefined;
			shortcutsStore?.registerShortcut?.( {
				name: shortcutName,
				category: 'global',
				description: __(
					'Save As (Clone post to draft)',
					'clone-post-unsaved-changes'
				),
				keyCombination: {
					modifier: 'primaryAlt',
					character: 's',
				},
			} );
		} catch ( e ) {
			return undefined;
		}
		return () => {
			try {
				shortcutsStore?.unregisterShortcut?.( shortcutName );
			} catch ( e ) {
				// Ignore if keyboard-shortcuts store was torn down.
			}
		};
	}, [ canCopy ] );

	// Forward mod+alt+s keystrokes from inside WP 6.6–7.1's iframed canvas.
	useEffect( () => {
		if ( ! canCopy || typeof document === 'undefined' ) {
			return undefined;
		}

		const apple = isApplePlatform();
		let attachedDoc: Document | null = null;
		let attachedIframe: HTMLIFrameElement | null = null;

		const onIframeKeyDown = ( event: KeyboardEvent ) => {
			const primary = apple
				? event.metaKey && ! event.ctrlKey
				: event.ctrlKey && ! event.metaKey;
			const isSaveAsCombo =
				primary &&
				event.altKey &&
				! event.shiftKey &&
				( event.code === 'KeyS' || event.key?.toLowerCase() === 's' );
			if ( isSaveAsCombo ) {
				event.preventDefault();
				triggerSaveAs( false );
			}
		};

		const detachDoc = () => {
			if ( attachedDoc ) {
				attachedDoc.removeEventListener( 'keydown', onIframeKeyDown );
				attachedDoc = null;
			}
		};

		const attachToIframe = () => {
			if (
				attachedDoc &&
				attachedIframe?.isConnected &&
				attachedIframe.contentDocument === attachedDoc
			) {
				return;
			}
			const iframe = document.querySelector(
				'iframe[name="editor-canvas"]'
			) as HTMLIFrameElement | null;
			if ( iframe !== attachedIframe ) {
				attachedIframe?.removeEventListener( 'load', attachToIframe );
				detachDoc();
				attachedIframe = iframe;
				attachedIframe?.addEventListener( 'load', attachToIframe );
			}
			const doc = iframe?.contentDocument || null;
			if ( doc && doc !== attachedDoc ) {
				detachDoc();
				attachedDoc = doc;
				attachedDoc.addEventListener( 'keydown', onIframeKeyDown );
			}
		};

		attachToIframe();
		const observer =
			typeof MutationObserver !== 'undefined' && document.body
				? new MutationObserver( attachToIframe )
				: null;
		observer?.observe( document.body, {
			childList: true,
			subtree: true,
		} );

		return () => {
			observer?.disconnect();
			attachedIframe?.removeEventListener( 'load', attachToIframe );
			detachDoc();
		};
	}, [ canCopy, triggerSaveAs ] );

	// Register a Command Palette entry (Ctrl/⌘ + K) on eligible posts.
	useEffect( () => {
		if ( ! canCopy ) {
			return undefined;
		}
		const commandName = 'clone-post-unsaved-changes/save-as';
		let commands: CommandsDispatch | undefined;
		try {
			commands = dispatch( 'core/commands' ) as unknown as
				| CommandsDispatch
				| undefined;
			commands?.registerCommand?.( {
				name: commandName,
				label: __(
					'Save As (Clone to draft)',
					'clone-post-unsaved-changes'
				),
				icon: copy,
				callback: ( { close } ) => {
					close();
					triggerSaveAs( false );
				},
			} );
		} catch ( e ) {
			return undefined;
		}
		return () => {
			try {
				commands?.unregisterCommand?.( commandName );
			} catch ( e ) {
				// Ignore if commands store was torn down.
			}
		};
	}, [ canCopy, triggerSaveAs ] );

	// Nothing to copy on brand-new or unsupported posts.
	if ( ! canCopy ) {
		return null;
	}

	const label = __( 'Save As', 'clone-post-unsaved-changes' );
	const apple = isApplePlatform();
	const compactToolbarIconOnly = isNarrowViewport && ! showIconLabels;

	return (
		<>
			<KeyboardShortcuts
				bindGlobal
				shortcuts={ { 'mod+alt+s': handleShortcut } }
			/>
			{ toolbarSlot &&
				createPortal(
					// Match the adjacent native "Save draft" button height and
					// collapse to icon-only on narrow mobile viewports.
					<Button
						variant="tertiary"
						size="compact"
						icon={ compactToolbarIconOnly ? copy : undefined }
						label={ compactToolbarIconOnly ? label : undefined }
						onClick={ handleButtonClick }
						isBusy={ quickCopying }
						disabled={ quickCopying }
						style={ { whiteSpace: 'nowrap' } }
					>
						{ compactToolbarIconOnly ? null : label }
					</Button>,
					toolbarSlot
				) }

			{ ! hideSidebar && (
				<PostStatusInfo>
					<Button
						variant="secondary"
						icon={ copy }
						onClick={ handleButtonClick }
						isBusy={ quickCopying }
						disabled={ quickCopying }
						__next40pxDefaultSize
						style={ {
							width: '100%',
							justifyContent: 'center',
							marginBottom: '12px',
						} }
					>
						{ label }
					</Button>
				</PostStatusInfo>
			) }

			{ /* Always available — the escape hatch back to this dialog and its
                 visibility settings, even when both buttons are hidden. */ }
			<MoreMenuItem
				icon={ copy }
				onClick={ openDialog }
				shortcut={ {
					display: apple
						? __( '⌥⌘S', 'clone-post-unsaved-changes' )
						: __( 'Ctrl+Alt+S', 'clone-post-unsaved-changes' ),
					ariaLabel: apple
						? __( 'Option Command S', 'clone-post-unsaved-changes' )
						: __( 'Control Alt S', 'clone-post-unsaved-changes' ),
				} }
			>
				{ label }
			</MoreMenuItem>

			{ isOpen && (
				<SaveAsModal
					defaultTitle={ modalDefaultTitle }
					onClose={ () => setIsOpen( false ) }
					hideToolbar={ hideToolbar }
					hideSidebar={ hideSidebar }
					onToggleToolbar={ toggleHideToolbar }
					onToggleSidebar={ toggleHideSidebar }
				/>
			) }
		</>
	);
};
