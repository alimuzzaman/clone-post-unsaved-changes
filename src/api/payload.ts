/**
 * Build the constrained block-editor overlay accepted by the clone endpoint.
 */
import { __, sprintf } from '@wordpress/i18n';
import { resolveSelect, select } from '@wordpress/data';
import type {
	DraftRequest,
	EditedPostOverlay,
	TaxonomyOverlay,
} from '../types';

export interface RestTaxonomy {
	rest_base?: string;
	name: string;
	visibility?: {
		show_in_rest?: boolean;
	};
}

type EditorStore = {
	getCurrentPostId: () => number;
	getCurrentPostAttribute?: ( attribute: string ) => unknown;
	getEditedPostAttribute: ( attribute: string ) => unknown;
	getEditedPostContent: () => string;
	getPostEdits: () => Record< string, unknown >;
};

type CoreStore = {
	getTaxonomies?: (
		query?: Record< string, string >
	) => RestTaxonomy[] | null;
	getPostType?: ( slug: string ) =>
		| {
				taxonomies?: string[];
		  }
		| undefined;
};

const supportedFields = new Set( [
	'title',
	'content',
	'excerpt',
	'featured_media',
	'comment_status',
	'ping_status',
	'format',
	'sticky',
	'template',
	'parent',
	'menu_order',
	'meta',
] );

// WordPress 7.1's iframe editor includes these transient editor-state keys in
// getPostEdits() while a block is being edited. They are not REST post
// attributes; content is read through getEditedPostContent() below instead.
const internalEditorFields = new Set( [ 'selection', 'blocks' ] );

// Core publishing attributes that Save As intentionally resets on every new
// draft (fresh slug, draft status, no password/date, current user as author).
const nonInheritedCoreFields = new Set( [
	'slug',
	'date',
	'date_gmt',
	'status',
	'author',
	'password',
	'generated_slug',
	'permalink_template',
] );

const EXCLUDED_TAXONOMIES = new Set( [ 'post_format', 'post_translations' ] );

const stringAttributes = new Set<
	keyof Omit< EditedPostOverlay, 'title' | 'content' | 'taxonomies' | 'meta' >
>( [ 'excerpt', 'comment_status', 'ping_status', 'format', 'template' ] );

const isPlainObject = ( value: unknown ): value is Record< string, unknown > =>
	typeof value === 'object' && value !== null && ! Array.isArray( value );

/**
 * Key-order-independent recursive equality check for JSON-like editor data.
 *
 * @param a First value.
 * @param b Second value.
 */
export const deepEqual = ( a: unknown, b: unknown ): boolean => {
	if ( Object.is( a, b ) ) {
		return true;
	}
	if (
		typeof a !== 'object' ||
		typeof b !== 'object' ||
		a === null ||
		b === null
	) {
		return false;
	}
	if ( Array.isArray( a ) || Array.isArray( b ) ) {
		if ( ! Array.isArray( a ) || ! Array.isArray( b ) ) {
			return false;
		}
		if ( a.length !== b.length ) {
			return false;
		}
		for ( let i = 0; i < a.length; i++ ) {
			if ( ! deepEqual( a[ i ], b[ i ] ) ) {
				return false;
			}
		}
		return true;
	}

	const keysA = Object.keys( a as Record< string, unknown > );
	const keysB = Object.keys( b as Record< string, unknown > );
	if ( keysA.length !== keysB.length ) {
		return false;
	}
	for ( const key of keysA ) {
		if ( ! Object.prototype.hasOwnProperty.call( b, key ) ) {
			return false;
		}
		if (
			! deepEqual(
				( a as Record< string, unknown > )[ key ],
				( b as Record< string, unknown > )[ key ]
			)
		) {
			return false;
		}
	}
	return true;
};

const normalizeStringAttribute = ( value: unknown ): string | undefined => {
	if ( typeof value === 'string' ) {
		return value;
	}
	if ( isPlainObject( value ) && typeof value.raw === 'string' ) {
		return value.raw;
	}
	return undefined;
};

const extractChangedMeta = (
	postEdits: Record< string, unknown >,
	savedMetaRaw: unknown
): Record< string, unknown > | undefined => {
	if ( ! Object.prototype.hasOwnProperty.call( postEdits, 'meta' ) ) {
		return undefined;
	}
	const editedMeta = postEdits.meta;
	if ( ! isPlainObject( editedMeta ) ) {
		return undefined;
	}
	const savedMeta = isPlainObject( savedMetaRaw ) ? savedMetaRaw : {};

	const changed: Record< string, unknown > = {};
	for ( const [ key, value ] of Object.entries( editedMeta ) ) {
		const hadSaved = Object.prototype.hasOwnProperty.call( savedMeta, key );
		if ( undefined === value ) {
			// Preserve explicit meta removals across JSON serialization.
			if ( hadSaved && null !== savedMeta[ key ] ) {
				changed[ key ] = null;
			}
			continue;
		}
		if ( ! hadSaved || ! deepEqual( value, savedMeta[ key ] ) ) {
			changed[ key ] = value;
		}
	}

	return Object.keys( changed ).length > 0 ? changed : undefined;
};

const requestId = (): string => {
	if ( typeof crypto !== 'undefined' && crypto.randomUUID ) {
		return crypto.randomUUID();
	}

	// This branch is only for older browser engines. It preserves the UUID shape
	// required by the server while modern WordPress browsers use randomUUID().
	const hex = (): string =>
		Math.floor( Math.random() * 0x100000000 )
			.toString( 16 )
			.padStart( 8, '0' );
	return `${ hex() }-${ hex().slice( 0, 4 ) }-4${ hex().slice( 0, 3 ) }-${ (
		8 + Math.floor( Math.random() * 4 )
	).toString( 16 ) }${ hex().slice( 0, 3 ) }-${ hex() }${ hex().slice(
		0,
		4
	) }`;
};

const fallbackTaxonomiesForPostType = ( postType: string ): RestTaxonomy[] => {
	const core = select( 'core' ) as unknown as CoreStore | undefined;
	const fallbackRestBases: Record< string, string > = {
		category: 'categories',
		post_tag: 'tags',
	};
	return ( core?.getPostType?.( postType )?.taxonomies || [] )
		.filter( ( name ) => ! EXCLUDED_TAXONOMIES.has( name ) )
		.map( ( name ) => ( {
			name,
			rest_base: fallbackRestBases[ name ] || name,
		} ) );
};

/**
 * Resolve REST taxonomies for a post type via `resolveSelect( 'core' )` when
 * `core.getTaxonomies()` has not hydrated yet so custom taxonomies with custom
 * `rest_base` slugs are recognized reliably.
 *
 * @param postType Active post type slug.
 */
export const resolveTaxonomiesForPostType = async (
	postType: string
): Promise< RestTaxonomy[] > => {
	const core = select( 'core' ) as unknown as CoreStore | undefined;
	const cached = core?.getTaxonomies?.( { type: postType } );
	if ( Array.isArray( cached ) ) {
		return cached;
	}

	try {
		const resolver = resolveSelect( 'core' ) as unknown as
			| {
					getTaxonomies?: (
						query?: Record< string, string >
					) => Promise< RestTaxonomy[] | null >;
			  }
			| undefined;
		const resolved = await resolver?.getTaxonomies?.( { type: postType } );
		if ( Array.isArray( resolved ) ) {
			return resolved;
		}
	} catch ( e ) {
		// Fall back to post type taxonomy list.
	}

	return fallbackTaxonomiesForPostType( postType );
};

/**
 * Return human-readable names of dirty core publishing fields that Save As
 * intentionally resets on every new draft (slug, date, status, author, password).
 */
export const getNonInheritedDirtyFields = (): string[] => {
	const editor = select( 'core/editor' ) as unknown as
		| EditorStore
		| undefined;
	const postEdits = editor?.getPostEdits?.() || {};
	const labels: Record< string, string > = {
		slug: __( 'slug', 'clone-post-unsaved-changes' ),
		generated_slug: __( 'slug', 'clone-post-unsaved-changes' ),
		permalink_template: __( 'slug', 'clone-post-unsaved-changes' ),
		date: __( 'publish date', 'clone-post-unsaved-changes' ),
		date_gmt: __( 'publish date', 'clone-post-unsaved-changes' ),
		status: __( 'status', 'clone-post-unsaved-changes' ),
		author: __( 'author', 'clone-post-unsaved-changes' ),
		password: __( 'password', 'clone-post-unsaved-changes' ),
	};

	const found = new Set< string >();
	for ( const field of Object.keys( postEdits ) ) {
		if ( nonInheritedCoreFields.has( field ) ) {
			found.add( labels[ field ] || field );
		}
	}
	return Array.from( found );
};

/**
 * Throws before making a request when another dirty field would be lost.
 *
 * @param copyTitle          Title selected for the new draft.
 * @param resolvedTaxonomies Optional pre-resolved taxonomies for the post type.
 */
export const buildDraftRequest = (
	copyTitle: string,
	resolvedTaxonomies?: RestTaxonomy[]
): DraftRequest => {
	const editor = select( 'core/editor' ) as unknown as EditorStore;
	const postType = String(
		editor.getEditedPostAttribute( 'type' ) || 'post'
	);
	const core = select( 'core' ) as unknown as CoreStore | undefined;
	const storeTaxonomies =
		resolvedTaxonomies || core?.getTaxonomies?.( { type: postType } );
	const taxonomies = (
		Array.isArray( storeTaxonomies )
			? storeTaxonomies
			: fallbackTaxonomiesForPostType( postType )
	).filter( ( taxonomy ) => ! EXCLUDED_TAXONOMIES.has( taxonomy.name ) );

	const postEdits = editor.getPostEdits() || {};
	const taxonomyBases = new Set(
		taxonomies.map( ( taxonomy ) => taxonomy.rest_base || taxonomy.name )
	);

	const unsupportedFields: string[] = [];
	for ( const field of Object.keys( postEdits ) ) {
		if (
			! supportedFields.has( field ) &&
			! taxonomyBases.has( field ) &&
			! internalEditorFields.has( field ) &&
			! nonInheritedCoreFields.has( field )
		) {
			unsupportedFields.push( field );
		}
	}

	if ( unsupportedFields.length > 0 ) {
		throw new Error(
			sprintf(
				/* translators: %s: comma-separated list of unsaved post field names. */
				__(
					'This post has unsaved fields that Save As cannot safely copy: %s.',
					'clone-post-unsaved-changes'
				),
				unsupportedFields.join( ', ' )
			)
		);
	}

	const taxonomyOverlay: TaxonomyOverlay = {};
	for ( const taxonomy of taxonomies ) {
		const restBase = taxonomy.rest_base || taxonomy.name;
		const value = editor.getEditedPostAttribute( restBase );
		if ( Array.isArray( value ) ) {
			taxonomyOverlay[ restBase ] = value;
		}
	}

	const overlay: EditedPostOverlay = {
		title: copyTitle,
		content: editor.getEditedPostContent(),
		taxonomies: taxonomyOverlay,
	};

	const optionalAttributes: Array<
		keyof Omit<
			EditedPostOverlay,
			'title' | 'content' | 'taxonomies' | 'meta'
		>
	> = [
		'excerpt',
		'featured_media',
		'comment_status',
		'ping_status',
		'format',
		'template',
		'parent',
		'menu_order',
	];

	if ( 'post' === postType ) {
		optionalAttributes.push( 'sticky' );
	}

	for ( const attr of optionalAttributes ) {
		const rawValue = editor.getEditedPostAttribute( attr );
		if ( undefined === rawValue ) {
			continue;
		}
		if ( stringAttributes.has( attr ) ) {
			const normalized = normalizeStringAttribute( rawValue );
			if ( undefined !== normalized ) {
				overlay[ attr ] = normalized;
			}
			continue;
		}
		overlay[ attr ] = rawValue;
	}

	const changedMeta = extractChangedMeta(
		postEdits,
		editor.getCurrentPostAttribute?.( 'meta' )
	);
	if ( changedMeta ) {
		overlay.meta = changedMeta;
	}

	return {
		source_id: editor.getCurrentPostId(),
		request_id: requestId(),
		copy_title: copyTitle,
		editor: 'block',
		edited: overlay,
	};
};
