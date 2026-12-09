/**
 * Smart copy-title builder that avoids stacked "(Copy) (Copy)" suffixes.
 */
import { __, sprintf } from '@wordpress/i18n';

const escapeRegex = ( value: string ): string =>
	value.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

/**
 * Derive a clean default title for a draft copy:
 * - "Hello"          -> "Hello (Copy)"
 * - "Hello (Copy)"   -> "Hello (Copy 2)"
 * - "Hello (Copy 2)" -> "Hello (Copy 3)"
 * - "Hello（Copy）"   -> "Hello (Copy 2)"
 * - ""               -> "(Copy)"
 *
 * @param currentTitle Current post title.
 */
export const buildCopyTitle = ( currentTitle: string ): string => {
	const trimmed = currentTitle.trim();
	if ( ! trimmed ) {
		return __( '(Copy)', 'clone-post-unsaved-changes' );
	}

	const copyWord = __( 'Copy', 'clone-post-unsaved-changes' );
	const escapedWord = escapeRegex( copyWord );
	const numberedPattern = new RegExp(
		`^(.*?)\\s*[\\(（]${ escapedWord }(?:\\s+(\\d+))?[\\)）]$`,
		'iu'
	);
	const match = trimmed.match( numberedPattern );

	if ( match ) {
		const baseTitle = match[ 1 ].trim();
		const parsed = match[ 2 ] ? Number( match[ 2 ] ) : 1;
		const nextNumber = parsed >= 1 ? parsed + 1 : 2;
		if ( ! baseTitle ) {
			return sprintf(
				/* translators: %d: copy sequence number, starting at 2. */
				__( '(Copy %d)', 'clone-post-unsaved-changes' ),
				nextNumber
			);
		}
		return sprintf(
			/* translators: 1: original post title, 2: copy sequence number starting at 2. */
			__( '%1$s (Copy %2$d)', 'clone-post-unsaved-changes' ),
			baseTitle,
			nextNumber
		);
	}

	return sprintf(
		/* translators: %s: the original post title. */
		__( '%s (Copy)', 'clone-post-unsaved-changes' ),
		trimmed
	);
};
