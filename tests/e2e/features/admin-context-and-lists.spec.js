const {
	expect,
	expectLoadedFlagImages,
	siteUrl,
	test,
} = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;

test.describe( 'admin language context and list actions', () => {
	test.beforeEach( async ( { requestUtils: r } ) => {
		await fx.setup( r, [ L.EN, L.DE ], {
			postTypes: [ 'post', 'attachment', 'pwmlang_e2e_book' ],
			taxonomies: [ 'category', 'pwmlang_e2e_topic' ],
			siteConfig: { posts_per_page: 100 },
		} );
	} );

	test( 'switches admin bar context with loaded flags, keeps WP UI locale unchanged, and preserves query params', async ( {
		page,
		requestUtils: r,
	} ) => {
		const bar = page.locator( '#wp-admin-bar-pwmlang-language > .ab-item' );
		await page.goto( '/wp-admin/edit.php' );
		await expect( bar ).toContainText( 'All languages' );
		await expect(
			bar.locator( '.pwmlang-admin-bar__globe svg' )
		).toBeVisible();

		await fx.selectAdminLanguage( page, 'de' );
		await expect( bar ).toContainText( 'Deutsch' );
		await expectLoadedFlagImages(
			page,
			'#wp-admin-bar-pwmlang-language > .ab-item img[src*="/assets/flags/"]'
		);
		await expect(
			page.getByRole( 'heading', { name: 'Posts', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Screen Options' } )
		).toBeVisible();

		await page.goto( '/wp-admin/edit.php' );
		await expect( bar ).toContainText( 'Deutsch' );
		await fx.selectAdminLanguage( page, 'all' );
		await expect( bar ).toContainText( 'All languages' );

		await page.goto(
			'/wp-admin/edit-tags.php?taxonomy=pwmlang_e2e_topic&post_type=pwmlang_e2e_book'
		);
		await fx.selectAdminLanguage( page, 'de' );
		const taxUrl = new URL( page.url() );
		expect( [
			taxUrl.pathname,
			taxUrl.searchParams.get( 'taxonomy' ),
			taxUrl.searchParams.get( 'post_type' ),
		] ).toEqual( [
			'/wp-admin/edit-tags.php',
			'pwmlang_e2e_topic',
			'pwmlang_e2e_book',
		] );

		const classicId = await fx.postBy( r, '', 'Editor redirect state', '', {
			post_type: 'pwmlang_e2e_classic',
		} );
		await page.goto( `/wp-admin/post.php?post=${ classicId }&action=edit` );
		await fx.selectAdminLanguage( page, 'all' );
		const edUrl = new URL( page.url() );
		expect( [
			edUrl.pathname,
			edUrl.searchParams.get( 'post' ),
			edUrl.searchParams.get( 'action' ),
		] ).toEqual( [ '/wp-admin/post.php', String( classicId ), 'edit' ] );
	} );

	test( 'filters lists and counts, assigns new editor posts, manages list translation actions, and exposes keyboard-scroll tables', async ( {
		editor,
		page,
		requestUtils: r,
	} ) => {
		const stickyId = await fx.postBy( r, 'en', 'English sticky post', '', {
			content:
				'<!-- wp:paragraph --><p>Copied body</p><!-- /wp:paragraph -->',
			excerpt: 'Copied excerpt',
		} );
		await fx.restPost( r, `/wp/v2/posts/${ stickyId }`, { sticky: true } );
		await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'de',
			post_type: 'post',
			status: 'publish',
			title_prefix: 'German published',
		} );
		await fx.postBy( r, 'en', 'English draft', '', { status: 'draft' } );
		await fx.postBy( r, 'de', 'German draft', '', { status: 'draft' } );

		const expectCounts = async ( pairs ) => {
			for ( const [ c, n ] of pairs ) {
				await expect(
					page.locator( `.subsubsub .${ c } .count` )
				).toHaveText( n );
			}
		};
		await page.goto( '/wp-admin/edit.php' );
		await expectCounts( [
			[ 'all', '(5)' ],
			[ 'publish', '(3)' ],
			[ 'draft', '(2)' ],
			[ 'sticky', '(1)' ],
		] );

		await fx.selectAdminLanguage( page, 'de' );
		await expectCounts( [
			[ 'all', '(3)' ],
			[ 'mine', '(3)' ],
			[ 'publish', '(2)' ],
			[ 'draft', '(1)' ],
		] );
		await expect( page.locator( '.subsubsub .sticky' ) ).toHaveCount( 0 );
		const stickyLink = page.getByRole( 'link', {
			name: 'English sticky post',
			exact: true,
		} );
		await expect( stickyLink ).toHaveCount( 0 );
		await page.goto( '/wp-admin/edit.php?show_sticky=1' );
		await expect( stickyLink ).toHaveCount( 0 );

		await page.goto( '/wp-admin/post-new.php' );
		await fx.dismissWelcomeGuide( page );
		await editor.setContent(
			'<!-- wp:paragraph --><p>Context-created post</p><!-- /wp:paragraph -->'
		);
		await editor.publishPost();
		const createdId = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		const [ created, existing ] = await Promise.all( [
			fx.editGet( r, 'posts', createdId ),
			fx.editGet( r, 'posts', stickyId ),
		] );
		expect( [ created.language, existing.language ] ).toEqual( [
			'de',
			'en',
		] );

		await page.goto( '/wp-admin/edit.php?language=all' );
		await page
			.locator(
				`#post-${ stickyId } a.pwmlang-list-action--create[aria-label="Create German translation"]`
			)
			.click();
		await expect( page ).toHaveURL( /post\.php\?post=\d+&action=edit/ );
		const trId = Number( new URL( page.url() ).searchParams.get( 'post' ) );
		const copied = await fx.editGet( r, 'posts', trId );
		expect( [ copied.language, copied.status, copied.title.raw ] ).toEqual(
			[ 'de', 'draft', 'English sticky post' ]
		);
		expect( copied.content.raw ).toContain( 'Copied body' );

		await page.goto( '/wp-admin/edit.php?language=all' );
		const row = page.locator( `#post-${ stickyId }` );
		await expect(
			row.getByRole( 'link', { name: 'Edit German translation' } )
		).toHaveAttribute( 'href', new RegExp( `post=${ trId }` ) );
		await fx.restDelete( r, `/wp/v2/posts/${ trId }` );
		await page.reload();
		await expect(
			row.getByRole( 'link', { name: 'Edit German translation' } )
		).toHaveCount( 0 );
		await expect(
			row.getByRole( 'link', { name: 'Create German translation' } )
		).toHaveCount( 0 );
		await expect(
			row.getByLabel( 'German translation is unavailable' )
		).toBeVisible();

		const books = await fx.createFixtures( r, 'posts', {
			count: 2,
			language: 'en',
			post_type: 'pwmlang_e2e_book',
			title_prefix: 'Book list source',
		} );
		const trBook = await fx.createPostTranslation(
			r,
			books.ids[ 1 ],
			'de'
		);
		await page.goto(
			'/wp-admin/edit.php?post_type=pwmlang_e2e_book&language=all'
		);
		await expect(
			page.locator(
				`#post-${ books.ids[ 0 ] } .column-pwmlang_de .pwmlang-list-action`
			)
		).toHaveCount( 1 );
		const bookEdit = page.locator(
			`#post-${ books.ids[ 1 ] } .column-pwmlang_de a.pwmlang-list-action--edit`
		);
		await expect( bookEdit ).toHaveCount( 1 );
		await expect( bookEdit ).toHaveAttribute(
			'href',
			new RegExp( `post=${ trBook.id }` )
		);

		const termId = await fx.seedTerm( r, { language: 'en' } );
		await fx.createTermTranslation( r, termId, 'category', 'de' );
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=category' );
		const region = page.locator( '.pwmlang-list-table-wrap' );
		await expect( region ).toHaveAttribute( 'tabindex', '0' );
		await expect( region ).toHaveAttribute(
			'aria-label',
			/multilingual content list/i
		);
		await region.focus();
		await expect( region ).toBeFocused();
	} );

	test( 'rejects anonymous and cookie-without-nonce REST access and isolates anonymous ?language=all', async ( {
		page,
		playwright,
		requestUtils: r,
	} ) => {
		const enId = await fx.postBy( r, 'en', 'REST security English' );
		const deId = await fx.postBy( r, 'de', 'REST security German' );
		const settingsUrl = siteUrl( '/wp-json/pwmlang/v1/settings' );
		const jobsUrl = siteUrl( '/wp-json/pwmlang/v1/jobs' );

		await fx.withAnonymousRequest( playwright, async ( anon ) => {
			for ( const res of [
				await anon.get( settingsUrl ),
				await anon.post( settingsUrl, {
					data: { action: 'set_default', code: 'de' },
				} ),
				await anon.get( jobsUrl ),
			] ) {
				expect( res.status() ).toBe( 401 );
			}
			const anonPosts = await anon.get(
				siteUrl( '/wp-json/wp/v2/posts?language=all' )
			);
			expect( anonPosts.status() ).toBe( 200 );
			const ids = ( await anonPosts.json() ).map( ( i ) => i.id );
			expect( ids ).toContain( enId );
			expect( ids ).not.toContain( deId );
		} );

		expect(
			( await page.context().cookies() ).some( ( c ) =>
				c.name.startsWith( 'wordpress_logged_in_' )
			)
		).toBe( true );
		for ( const res of [
			await page.request.get( settingsUrl ),
			await page.request.post( settingsUrl, {
				data: { action: 'set_default', code: 'de' },
			} ),
			await page.request.get( jobsUrl ),
		] ) {
			expect( [ 401, 403 ] ).toContain( res.status() );
		}
	} );
} );
