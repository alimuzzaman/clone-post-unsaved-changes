/* eslint-disable import/no-unresolved -- Playwright is supplied by the disposable E2E runner. */
import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page } from '@playwright/test';

const sandboxDescriptorPath = path.resolve( '.wp-env-port' );
const sandboxDescriptor = fs.existsSync( sandboxDescriptorPath )
	? ( JSON.parse( fs.readFileSync( sandboxDescriptorPath, 'utf8' ) ) as {
			baseUrl?: string;
			loginUrl?: string;
	  } )
	: undefined;
const baseURL = process.env.WP_BASE_URL || sandboxDescriptor?.baseUrl;
const storageState = process.env.WP_STORAGE_STATE;
const loginURL = process.env.WP_LOGIN_URL || sandboxDescriptor?.loginUrl;

const requestId = () => {
	if ( typeof globalThis.crypto?.randomUUID === 'function' ) {
		return globalThis.crypto.randomUUID();
	}

	const hex = () =>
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

const editorPath = ( id: string ) =>
	`/wp-admin/post.php?post=${ encodeURIComponent( id ) }&action=edit`;

async function authenticate( page: Page ) {
	if ( storageState ) {
		return;
	}
	if ( ! loginURL ) {
		test.skip(
			true,
			'Set WP_STORAGE_STATE or WP_LOGIN_URL (or provide .wp-env-port) for an authenticated fixture.'
		);
	}
	await page.goto( loginURL as string, { waitUntil: 'domcontentloaded' } );
	await page.goto( '/wp-admin/', { waitUntil: 'domcontentloaded' } );
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
}

async function wpRestNonce( page: Page ) {
	return page.evaluate( () => {
		const settings = (
			window as Window & {
				wpApiSettings?: { nonce?: string };
			}
		 ).wpApiSettings;
		return settings?.nonce || '';
	} );
}

async function assertGenericCloneBlocked(
	page: Page,
	sourceId: string,
	label: string,
	expectedCodes: string[]
) {
	await page.goto( editorPath( sourceId ), {
		waitUntil: 'domcontentloaded',
	} );
	const nonce = await wpRestNonce( page );
	if ( ! nonce ) {
		test.skip(
			true,
			'The authenticated admin page did not expose wpApiSettings.nonce.'
		);
	}

	const response = await page.request.post(
		'/wp-json/clone-post-unsaved-changes/v1/drafts',
		{
			headers: { 'X-WP-Nonce': nonce },
			data: {
				source_id: Number( sourceId ),
				request_id: requestId(),
				editor: 'block',
				copy_title: `Blocked ${ label } copy`,
				edited: {},
			},
		}
	);

	expect( response.status(), await response.text() ).toBeGreaterThanOrEqual(
		400
	);
	const body = await response.json();
	expect( expectedCodes ).toContain( body.code );
}

test.describe( 'Explicitly unsupported generic-editor boundaries', () => {
	test( 'WooCommerce products stay out of the generic block-editor clone path', async ( {
		page,
	} ) => {
		test.info().annotations.push( {
			type: 'blocked',
			description:
				'WooCommerce products use the native CRUD adapter only when edited in a block-editor context; classic Woo products return unsupported_editor and product variations return woocommerce_unsupported.',
		} );
		const sourceId = process.env.CLONE_CONTRACT_WOO_SOURCE_ID;
		if ( ! baseURL || ( ! storageState && ! loginURL ) || ! sourceId ) {
			test.skip(
				true,
				'Blocked expectation: provide an authenticated Woo fixture ID to exercise the direct rejection.'
			);
		}
		await authenticate( page );
		await assertGenericCloneBlocked( page, sourceId as string, 'woo', [
			'clone_post_unsaved_changes_unsupported_editor',
			'clone_post_unsaved_changes_woocommerce_unsupported',
		] );
	} );

	test( 'Elementor documents stay out of the generic clone endpoint', async ( {
		page,
	} ) => {
		test.info().annotations.push( {
			type: 'blocked',
			description:
				'Elementor documents require the version-pinned Elementor 4.2.x adapter and must be rejected when invoked with editor=block.',
		} );
		const sourceId = process.env.CLONE_CONTRACT_ELEMENTOR_SOURCE_ID;
		if ( ! baseURL || ( ! storageState && ! loginURL ) || ! sourceId ) {
			test.skip(
				true,
				'Blocked expectation: provide an authenticated Elementor document fixture ID to exercise the direct rejection.'
			);
		}
		await authenticate( page );
		await assertGenericCloneBlocked(
			page,
			sourceId as string,
			'elementor',
			[ 'clone_post_unsaved_changes_elementor_unsupported' ]
		);
	} );
} );
