/* eslint-disable import/no-unresolved -- Node built-in test runner and TS strip-types modules. */
import { beforeEach, describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { registerStore } from '@wordpress/data';
import { buildCopyTitle } from '../../../src/title.ts';
import {
	PREF_KEYS,
	getPref,
	migrateLegacyPreferences,
	setPref,
} from '../../../src/preferences.ts';
import {
	buildDraftRequest,
	deepEqual,
	getNonInheritedDirtyFields,
	resolveTaxonomiesForPostType,
} from '../../../src/api/payload.ts';

const mockState = {
	prefsEnabled: true,
	prefs: {},
	coreTaxonomies: [],
	coreTaxonomiesFromResolver: null,
	corePostTypes: {},
	postId: 42,
	postType: 'post',
	currentAttributes: {},
	editedAttributes: {},
	editedContent: '',
	postEdits: {},
};

const createMemoryStorage = ( { throwOnAccess = false } = {} ) => {
	const map = new Map();
	const assertAccessible = () => {
		if ( throwOnAccess ) {
			throw new Error( 'Storage disabled' );
		}
	};
	return {
		map,
		getItem( key ) {
			assertAccessible();
			return map.has( key ) ? map.get( key ) : null;
		},
		setItem( key, value ) {
			assertAccessible();
			map.set( key, String( value ) );
		},
		removeItem( key ) {
			assertAccessible();
			map.delete( key );
		},
		clear() {
			assertAccessible();
			map.clear();
		},
	};
};

let storage = createMemoryStorage();
globalThis.window = {
	get localStorage() {
		return storage;
	},
};

registerStore( 'core/preferences', {
	reducer: ( state = {} ) => state,
	selectors: {
		get( _state, scope, name ) {
			if ( ! mockState.prefsEnabled ) {
				throw new Error( 'core/preferences unavailable' );
			}
			return mockState.prefs[ `${ scope }:${ name }` ];
		},
	},
	actions: {
		set( scope, name, value ) {
			if ( ! mockState.prefsEnabled ) {
				throw new Error( 'core/preferences unavailable' );
			}
			mockState.prefs[ `${ scope }:${ name }` ] = value;
			return { type: 'SET', scope, name, value };
		},
	},
} );

registerStore( 'core', {
	reducer: ( state = {} ) => state,
	selectors: {
		getTaxonomies() {
			return mockState.coreTaxonomies;
		},
		getPostType( _state, slug ) {
			return mockState.corePostTypes[ slug ];
		},
	},
	actions: {
		setTaxonomies( taxonomies ) {
			mockState.coreTaxonomies = taxonomies;
			return { type: 'SET_TAXONOMIES', taxonomies };
		},
	},
	resolvers: {
		*getTaxonomies() {
			if ( mockState.coreTaxonomiesFromResolver !== null ) {
				mockState.coreTaxonomies = mockState.coreTaxonomiesFromResolver;
				return {
					type: 'SET_TAXONOMIES',
					taxonomies: mockState.coreTaxonomiesFromResolver,
				};
			}
			return undefined;
		},
	},
} );

registerStore( 'core/editor', {
	reducer: ( state = {} ) => state,
	selectors: {
		getCurrentPostId() {
			return mockState.postId;
		},
		getCurrentPostAttribute( _state, attribute ) {
			return mockState.currentAttributes[ attribute ];
		},
		getEditedPostAttribute( _state, attribute ) {
			if ( attribute === 'type' ) {
				return mockState.postType;
			}
			return Object.prototype.hasOwnProperty.call(
				mockState.editedAttributes,
				attribute
			)
				? mockState.editedAttributes[ attribute ]
				: mockState.currentAttributes[ attribute ];
		},
		getEditedPostContent() {
			return mockState.editedContent;
		},
		getPostEdits() {
			return mockState.postEdits;
		},
	},
} );

beforeEach( () => {
	mockState.prefsEnabled = true;
	mockState.prefs = {};
	mockState.coreTaxonomies = [
		{ name: 'category', rest_base: 'categories' },
		{ name: 'post_tag', rest_base: 'tags' },
		{ name: 'post_format', rest_base: 'formats' },
	];
	mockState.coreTaxonomiesFromResolver = null;
	mockState.corePostTypes = {
		post: { taxonomies: [ 'category', 'post_tag', 'post_format' ] },
		page: { taxonomies: [] },
	};
	mockState.postId = 42;
	mockState.postType = 'post';
	mockState.currentAttributes = {
		excerpt: 'Saved excerpt',
		featured_media: 10,
		comment_status: 'open',
		ping_status: 'closed',
		format: 'standard',
		template: '',
		parent: 0,
		menu_order: 0,
		sticky: false,
		meta: {},
	};
	mockState.editedAttributes = {};
	mockState.editedContent =
		'<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->';
	mockState.postEdits = {};
	storage = createMemoryStorage();
} );

describe( 'buildCopyTitle', () => {
	it( 'handles empty and whitespace titles', () => {
		assert.equal( buildCopyTitle( '' ), '(Copy)' );
		assert.equal( buildCopyTitle( '   \t\n  ' ), '(Copy)' );
	} );

	it( 'appends and increments copy counters cleanly', () => {
		assert.equal( buildCopyTitle( 'Hello World' ), 'Hello World (Copy)' );
		assert.equal(
			buildCopyTitle( 'Hello World (Copy)' ),
			'Hello World (Copy 2)'
		);
		assert.equal(
			buildCopyTitle( 'Hello World (Copy 2)' ),
			'Hello World (Copy 3)'
		);
		assert.equal( buildCopyTitle( '(Copy)' ), '(Copy 2)' );
		assert.equal( buildCopyTitle( '(Copy 4)' ), '(Copy 5)' );
	} );

	it( 'handles case-insensitive suffixes, full-width CJK parentheses, Copy 0 clamp, and regex metacharacters', () => {
		assert.equal(
			buildCopyTitle( 'Newsletter (copy)' ),
			'Newsletter (Copy 2)'
		);
		assert.equal(
			buildCopyTitle( 'Release Notes（Copy）' ),
			'Release Notes (Copy 2)'
		);
		assert.equal(
			buildCopyTitle( 'Release Notes（Copy 2）' ),
			'Release Notes (Copy 3)'
		);
		assert.equal(
			buildCopyTitle( 'Edge Case (Copy 0)' ),
			'Edge Case (Copy 2)'
		);
		assert.equal(
			buildCopyTitle( 'Q&A [v1.0] (Special) + $100?' ),
			'Q&A [v1.0] (Special) + $100? (Copy)'
		);
	} );
} );

describe( 'deepEqual', () => {
	it( 'handles primitives, NaN, arrays, null, and key-order-independent objects', () => {
		assert.equal( deepEqual( 1, 1 ), true );
		assert.equal( deepEqual( Number.NaN, Number.NaN ), true );
		assert.equal( deepEqual( null, {} ), false );
		assert.equal( deepEqual( [ 1, 2 ], [ 1, 2, 3 ] ), false );
		assert.equal(
			deepEqual(
				{ a: 1, b: { y: 2, x: [ 1, { k: 'v', j: true } ] } },
				{ b: { x: [ 1, { j: true, k: 'v' } ], y: 2 }, a: 1 }
			),
			true
		);
		assert.equal( deepEqual( { a: 1, b: 2 }, { a: 1, c: 2 } ), false );
	} );
} );

describe( 'payload builder and field inspection', () => {
	it( 'resolves cached taxonomies, uses resolveSelect when uncached, and falls back gracefully', async () => {
		const cached = await resolveTaxonomiesForPostType( 'post' );
		assert.equal( cached.length, 3 );

		mockState.coreTaxonomies = null;
		mockState.corePostTypes.book = { taxonomies: [ 'genre' ] };
		mockState.coreTaxonomiesFromResolver = [
			{ name: 'genre', rest_base: 'genres' },
		];
		const resolved = await resolveTaxonomiesForPostType( 'book' );
		assert.deepEqual(
			resolved.map( ( t ) => t.rest_base ),
			[ 'genres' ]
		);

		mockState.coreTaxonomies = null;
		mockState.coreTaxonomiesFromResolver = null;
		const fallback = await resolveTaxonomiesForPostType( 'page' );
		assert.deepEqual( fallback, [] );
	} );

	it( 'reports non-inherited core dirty fields without failing on supported fields', () => {
		mockState.postEdits = {
			title: 'Changed',
			slug: 'custom-slug',
			generated_slug: 'custom-slug',
			date: '2026-01-01T00:00:00',
			status: 'pending',
			author: 5,
			password: 'secret',
		};
		assert.deepEqual( getNonInheritedDirtyFields(), [
			'slug',
			'publish date',
			'status',
			'author',
			'password',
		] );
	} );

	it( 'builds draft payload, unwraps raw objects, filters sticky by post type, maps custom taxonomies, and diffs meta', () => {
		mockState.postType = 'post';
		mockState.coreTaxonomies = [
			{ name: 'category', rest_base: 'categories' },
			{ name: 'genre', rest_base: 'genres' },
			{ name: 'post_translations', rest_base: 'post_translations' },
		];
		mockState.currentAttributes = {
			...mockState.currentAttributes,
			excerpt: { raw: 'Saved {raw} excerpt' },
			sticky: true,
			categories: [ 3 ],
			genres: [ 8 ],
			post_translations: [ 99 ],
			meta: {
				unchanged_scalar: 'same',
				unchanged_nested: { b: 2, a: 1 },
				removed_key: 'will remove',
				changed_key: 'old',
			},
		};
		mockState.editedAttributes = {
			meta: {
				unchanged_scalar: 'same',
				unchanged_nested: { a: 1, b: 2 },
				removed_key: undefined,
				changed_key: 'new',
				added_key: 'added',
			},
		};
		mockState.postEdits = {
			title: 'Copy title',
			content: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			blocks: [],
			selection: {},
			genres: [ 8, 9 ],
			meta: mockState.editedAttributes.meta,
		};
		mockState.editedAttributes.genres = [ 8, 9 ];

		const payload = buildDraftRequest( 'Copy title' );
		assert.equal( payload.source_id, 42 );
		assert.equal( payload.editor, 'block' );
		assert.equal( payload.copy_title, 'Copy title' );
		assert.equal( payload.edited.excerpt, 'Saved {raw} excerpt' );
		assert.equal( payload.edited.sticky, true );
		assert.deepEqual( payload.edited.taxonomies, {
			categories: [ 3 ],
			genres: [ 8, 9 ],
		} );
		assert.deepEqual( payload.edited.meta, {
			removed_key: null,
			changed_key: 'new',
			added_key: 'added',
		} );

		// Sticky must be omitted on non-post types like page.
		mockState.postType = 'page';
		mockState.postEdits = { title: 'Page Copy' };
		const pagePayload = buildDraftRequest( 'Page Copy' );
		assert.equal(
			Object.prototype.hasOwnProperty.call(
				pagePayload.edited,
				'sticky'
			),
			false
		);
	} );

	it( 'throws an error listing unsupported dirty fields', () => {
		mockState.postEdits = {
			title: 'Ok',
			unsupported_field_one: 'x',
			unsupported_field_two: 'y',
		};
		assert.throws(
			() => buildDraftRequest( 'Copy' ),
			/unsupported_field_one, unsupported_field_two/
		);
	} );
} );

describe( 'preferences store and legacy migration', () => {
	it( 'writes to core/preferences and clears legacy localStorage key', () => {
		storage.setItem( PREF_KEYS.skipModal, '1' );
		setPref( PREF_KEYS.skipModal, true );
		assert.equal( getPref( PREF_KEYS.skipModal, false ), true );
		assert.equal(
			mockState.prefs[ 'clone-post-unsaved-changes:skipModal' ],
			true
		);
		assert.equal( storage.getItem( PREF_KEYS.skipModal ), null );
	} );

	it( 'migrates unset core/preferences keys once without overwriting existing booleans', () => {
		storage.setItem( PREF_KEYS.skipModal, '1' );
		storage.setItem( PREF_KEYS.openInNewTab, '1' );
		mockState.prefs[ 'clone-post-unsaved-changes:openInNewTab' ] = false;

		migrateLegacyPreferences();

		assert.equal(
			mockState.prefs[ 'clone-post-unsaved-changes:skipModal' ],
			true
		);
		assert.equal(
			mockState.prefs[ 'clone-post-unsaved-changes:openInNewTab' ],
			false
		);
		assert.equal( storage.getItem( PREF_KEYS.skipModal ), null );
		assert.equal( storage.getItem( PREF_KEYS.openInNewTab ), null );
	} );

	it( 'falls back to localStorage when core/preferences is unavailable and survives storage errors', () => {
		mockState.prefsEnabled = false;
		setPref( PREF_KEYS.hideToolbar, true );
		assert.equal( storage.getItem( PREF_KEYS.hideToolbar ), '1' );
		assert.equal( getPref( PREF_KEYS.hideToolbar, false ), true );

		storage = createMemoryStorage( { throwOnAccess: true } );
		assert.equal( getPref( PREF_KEYS.hideToolbar, false ), false );
		assert.doesNotThrow( () => setPref( PREF_KEYS.hideToolbar, true ) );
		assert.doesNotThrow( () => migrateLegacyPreferences() );
	} );
} );
