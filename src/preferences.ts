/**
 * User preferences synced through WordPress's core/preferences store when
 * available, with localStorage fallback and one-time migration without
 * cross-user leakage on shared browsers.
 */
import { dispatch, select, useSelect } from '@wordpress/data';

const PREF_SCOPE = 'clone-post-unsaved-changes';

export const PREF_KEYS = {
	skipModal: 'clonePostUnsavedChangesSkipModal',
	hideToolbar: 'clonePostUnsavedChangesHideToolbar',
	hideSidebar: 'clonePostUnsavedChangesHideSidebar',
	openInNewTab: 'clonePostUnsavedChangesOpenInNewTab',
} as const;

export type PrefKey = ( typeof PREF_KEYS )[ keyof typeof PREF_KEYS ];

const STORE_NAMES: Record< PrefKey, string > = {
	[ PREF_KEYS.skipModal ]: 'skipModal',
	[ PREF_KEYS.hideToolbar ]: 'hideToolbar',
	[ PREF_KEYS.hideSidebar ]: 'hideSidebar',
	[ PREF_KEYS.openInNewTab ]: 'openInNewTab',
};

type PreferencesSelect = {
	get?: ( scope: string, name: string ) => unknown;
};

type PreferencesDispatch = {
	set?: ( scope: string, name: string, value: unknown ) => void;
};

const readLocalStorage = ( key: PrefKey ): boolean | null => {
	try {
		if ( typeof window === 'undefined' || ! window.localStorage ) {
			return null;
		}
		const stored = window.localStorage.getItem( key );
		return stored === null ? null : stored === '1';
	} catch ( e ) {
		return null;
	}
};

const writeLocalStorage = ( key: PrefKey, value: boolean ): void => {
	try {
		if ( typeof window === 'undefined' || ! window.localStorage ) {
			return;
		}
		window.localStorage.setItem( key, value ? '1' : '0' );
	} catch ( e ) {
		// Ignore (private mode / storage disabled).
	}
};

const removeLocalStorage = ( key: PrefKey ): void => {
	try {
		if ( typeof window === 'undefined' || ! window.localStorage ) {
			return;
		}
		window.localStorage.removeItem( key );
	} catch ( e ) {
		// Ignore (private mode / storage disabled).
	}
};

/**
 * Pure read of a preference from core/preferences with localStorage fallback.
 * Never dispatches side effects during render.
 *
 * @param key          Preference key.
 * @param defaultValue Default value when unset.
 */
export const getPref = ( key: PrefKey, defaultValue = false ): boolean => {
	const name = STORE_NAMES[ key ];

	try {
		const prefStore = select( 'core/preferences' ) as unknown as
			| PreferencesSelect
			| undefined;
		const stored = prefStore?.get?.( PREF_SCOPE, name );
		if ( typeof stored === 'boolean' ) {
			return stored;
		}
	} catch ( e ) {
		// Fall through to localStorage / default.
	}

	const localValue = readLocalStorage( key );
	return localValue === null ? defaultValue : localValue;
};

/**
 * Reactive hook subscribed to core/preferences so hydrated user preferences
 * and external updates reflect immediately without render-time side effects.
 *
 * @param key          Preference key.
 * @param defaultValue Default value when unset.
 */
export const usePref = ( key: PrefKey, defaultValue = false ): boolean => {
	const name = STORE_NAMES[ key ];

	return useSelect(
		( sel: ( store: string ) => unknown ) => {
			try {
				const prefStore = sel( 'core/preferences' ) as
					| PreferencesSelect
					| undefined;
				const stored = prefStore?.get?.( PREF_SCOPE, name );
				if ( typeof stored === 'boolean' ) {
					return stored;
				}
			} catch ( e ) {
				// Fall through to localStorage / default.
			}

			const localValue = readLocalStorage( key );
			return localValue === null ? defaultValue : localValue;
		},
		[ key, name, defaultValue ]
	);
};

/**
 * Persist a preference to core/preferences when available (clearing any stale
 * origin-scoped localStorage key so preferences do not bleed between users),
 * falling back to localStorage only when core/preferences is unavailable.
 *
 * @param key   Preference key.
 * @param value Boolean preference value.
 */
export const setPref = ( key: PrefKey, value: boolean ): void => {
	const name = STORE_NAMES[ key ];

	try {
		const prefDispatch = dispatch( 'core/preferences' ) as unknown as
			| PreferencesDispatch
			| undefined;
		if ( typeof prefDispatch?.set === 'function' ) {
			prefDispatch.set( PREF_SCOPE, name, value );
			removeLocalStorage( key );
			return;
		}
	} catch ( e ) {
		// Fall through to localStorage fallback.
	}

	writeLocalStorage( key, value );
};

/**
 * One-time migration from legacy localStorage entries into core/preferences.
 * Removes migrated localStorage keys so shared browsers do not leak settings to
 * subsequent logged-in users. Safe to invoke inside a React useEffect.
 */
export const migrateLegacyPreferences = (): void => {
	try {
		const prefStore = select( 'core/preferences' ) as unknown as
			| PreferencesSelect
			| undefined;
		const prefDispatch = dispatch( 'core/preferences' ) as unknown as
			| PreferencesDispatch
			| undefined;
		if ( ! prefStore?.get || ! prefDispatch?.set ) {
			return;
		}

		for ( const key of Object.values( PREF_KEYS ) ) {
			const name = STORE_NAMES[ key ];
			const stored = prefStore.get( PREF_SCOPE, name );
			const localValue = readLocalStorage( key );
			if ( typeof stored === 'boolean' ) {
				if ( localValue !== null ) {
					removeLocalStorage( key );
				}
				continue;
			}
			if ( localValue !== null ) {
				prefDispatch.set( PREF_SCOPE, name, localValue );
				removeLocalStorage( key );
			}
		}
	} catch ( e ) {
		// Ignore when core/preferences is unavailable.
	}
};
