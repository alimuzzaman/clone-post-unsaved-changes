/**
 * Injects a container element into the editor header toolbar and returns it so a
 * React portal can render into it. Uses a MutationObserver with an O(1)
 * connected fast-path and requestAnimationFrame coalescing so the slot mounts
 * promptly and reattaches if Gutenberg remounts `.editor-header__settings`
 * without adding querySelector overhead while typing in blocks.
 */
import { useState, useEffect } from '@wordpress/element';

const HEADER_SELECTOR = '.editor-header__settings';
const SLOT_CLASS = 'clone-post-unsaved-changes__toolbar-slot';

export const useToolbarSlot = ( enabled: boolean ): HTMLElement | null => {
	const [ slot, setSlot ] = useState< HTMLElement | null >( null );

	useEffect( () => {
		if ( ! enabled ) {
			setSlot( null );
			return undefined;
		}

		let node: HTMLElement | null = null;
		let cancelled = false;
		let frameId: number | null = null;

		const ensureAttached = (): void => {
			frameId = null;
			if ( cancelled ) {
				return;
			}
			if ( node && node.isConnected ) {
				return;
			}
			const settings = document.querySelector( HEADER_SELECTOR );
			if ( ! settings ) {
				if ( node ) {
					node.remove();
					node = null;
					setSlot( null );
				}
				return;
			}

			// Clean up any stale slot node inside the header before creating a new one.
			node?.remove();
			const existing = settings.querySelector(
				`:scope > .${ SLOT_CLASS }`
			);
			existing?.remove();

			node = document.createElement( 'div' );
			node.className = SLOT_CLASS;
			node.style.display = 'flex';
			node.style.alignItems = 'center';
			settings.prepend( node ); // sit before the native Save/Publish buttons
			setSlot( node );
		};

		const scheduleCheck = (): void => {
			if ( cancelled || ( node && node.isConnected ) ) {
				return;
			}
			if ( typeof window.requestAnimationFrame === 'function' ) {
				if ( frameId === null ) {
					frameId = window.requestAnimationFrame( ensureAttached );
				}
			} else {
				ensureAttached();
			}
		};

		ensureAttached();

		const observer =
			typeof MutationObserver !== 'undefined' && document.body
				? new MutationObserver( scheduleCheck )
				: null;

		observer?.observe( document.body, {
			childList: true,
			subtree: true,
		} );

		return () => {
			cancelled = true;
			if (
				frameId !== null &&
				typeof window.cancelAnimationFrame === 'function'
			) {
				window.cancelAnimationFrame( frameId );
			}
			observer?.disconnect();
			node?.remove();
			setSlot( null );
		};
	}, [ enabled ] );

	return slot;
};
