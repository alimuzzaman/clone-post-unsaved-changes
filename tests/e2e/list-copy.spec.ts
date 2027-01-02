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

async function authenticate( page: Page ) {
	if ( ! baseURL || ( ! storageState && ! loginURL ) ) {
		test.skip(
			true,
			'Set WP_BASE_URL with WP_STORAGE_STATE or WP_LOGIN_URL (or provide .wp-env-port).'
		);
	}
	if ( storageState ) {
		return;
	}
	await page.goto( loginURL as string, { waitUntil: 'domcontentloaded' } );
	await page.goto( '/wp-admin/', { waitUntil: 'domcontentloaded' } );
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
}

async function createPost( page: Page, title: string ) {
	await page.goto( '/wp-admin/post-new.php', {
		waitUntil: 'domcontentloaded',
	} );
	const nonce = await page.evaluate(
		() =>
			(
				window as Window & {
					wpApiSettings?: { nonce?: string };
				}
			 ).wpApiSettings?.nonce || ''
	);
	expect( nonce ).not.toBe( '' );
	const response = await page.request.post( '/wp-json/wp/v2/posts', {
		headers: { 'X-WP-Nonce': nonce },
		data: {
			title,
			content: `<!-- wp:paragraph --><p>${ title } body</p><!-- /wp:paragraph -->`,
			status: 'publish',
		},
	} );
	expect( response.status(), await response.text() ).toBe( 201 );
	return ( await response.json() ).id as number;
}

const listPath = ( search: string ) =>
	`/wp-admin/edit.php?post_type=post&s=${ encodeURIComponent( search ) }`;

test.describe( 'Copy to new draft on the post list', () => {
	test( 'the row action copies one post into a draft', async ( { page } ) => {
		await authenticate( page );
		const title = `List copy ${ Date.now() }`;
		const sourceId = await createPost( page, title );

		await page.goto( listPath( title ), { waitUntil: 'domcontentloaded' } );
		const row = page.locator( `#post-${ sourceId }` );
		await row.hover();
		await row.getByRole( 'link', { name: /to a new draft$/ } ).click();

		const notice = page.locator( '.notice-success' ).filter( {
			hasText: `Draft created: ${ title } (Copy).`,
		} );
		await expect( notice ).toBeVisible();
		await expect(
			notice.getByRole( 'link', { name: 'Edit draft' } )
		).toHaveAttribute( 'href', /post\.php\?post=\d+&action=edit/ );

		const copyRow = page.locator( '#the-list tr' ).filter( {
			hasText: `${ title } (Copy)`,
		} );
		await expect( copyRow ).toHaveCount( 1 );
		await expect( copyRow.locator( '.post-state' ) ).toHaveText( 'Draft' );

		// The notice is shown once.
		await page.reload( { waitUntil: 'domcontentloaded' } );
		await expect( notice ).toHaveCount( 0 );
	} );

	test( 'the "Copy and edit" row action opens the new draft', async ( {
		page,
	} ) => {
		await authenticate( page );
		const title = `Edit copy ${ Date.now() }`;
		const sourceId = await createPost( page, title );

		await page.goto( listPath( title ), { waitUntil: 'domcontentloaded' } );
		const row = page.locator( `#post-${ sourceId }` );
		await row.hover();
		await row.getByRole( 'link', { name: /and edit it$/ } ).click();

		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		const draftId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		expect( draftId ).not.toBe( sourceId );

		await page.goto( listPath( title ), { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( `#post-${ draftId }` ) ).toContainText(
			`${ title } (Copy)`
		);
	} );

	test( 'the bulk action copies every selected post', async ( { page } ) => {
		await authenticate( page );
		const stamp = `Bulk copy ${ Date.now() }`;
		const firstId = await createPost( page, `${ stamp } A` );
		const secondId = await createPost( page, `${ stamp } B` );

		await page.goto( listPath( stamp ), { waitUntil: 'domcontentloaded' } );
		await page.locator( `#cb-select-${ firstId }` ).check();
		await page.locator( `#cb-select-${ secondId }` ).check();
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( { label: 'Copy to new drafts' } );
		await page.locator( '#doaction' ).click();

		const bulkNotice = page.locator( '.notice-success' ).filter( {
			hasText: '2 drafts created.',
		} );
		await expect( bulkNotice ).toBeVisible();
		await expect(
			bulkNotice.getByRole( 'link', { name: `${ stamp } A (Copy)` } )
		).toHaveAttribute( 'href', /post\.php\?post=\d+&action=edit/ );
		await expect( bulkNotice.getByRole( 'link' ) ).toHaveCount( 2 );
		await expect(
			page.locator( '#the-list tr' ).filter( { hasText: '(Copy)' } )
		).toHaveCount( 2 );
	} );

	test( 'the admin bar link copies the viewed post and opens the draft', async ( {
		page,
	} ) => {
		await authenticate( page );
		const title = `Bar copy ${ Date.now() }`;
		const sourceId = await createPost( page, title );

		await page.goto( `/?p=${ sourceId }`, {
			waitUntil: 'domcontentloaded',
		} );
		await page
			.locator( '#wp-admin-bar-clone-post-unsaved-changes-copy > a' )
			.click();

		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		const draftId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		expect( draftId ).not.toBe( sourceId );

		await page.goto( listPath( title ), { waitUntil: 'domcontentloaded' } );
		const copyRow = page.locator( `#post-${ draftId }` );
		await expect( copyRow ).toContainText( `${ title } (Copy)` );
		await expect( copyRow.locator( '.post-state' ) ).toHaveText( 'Draft' );
		// Opening the draft directly leaves no stale list notice behind.
		await expect(
			page
				.locator( '.notice-success' )
				.filter( { hasText: 'Draft created' } )
		).toHaveCount( 0 );
	} );

	test( 'a copy link without a valid nonce is rejected', async ( {
		page,
	} ) => {
		await authenticate( page );
		const title = `Nonce copy ${ Date.now() }`;
		const sourceId = await createPost( page, title );

		const response = await page.goto(
			`/wp-admin/admin.php?action=clone_post_unsaved_changes_copy&post=${ sourceId }&_wpnonce=invalid`,
			{ waitUntil: 'domcontentloaded' }
		);
		expect( response?.status() ).toBe( 403 );

		await page.goto( listPath( title ), { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( '#the-list tr[id^="post-"]' ) ).toHaveCount(
			1
		);
	} );
} );
