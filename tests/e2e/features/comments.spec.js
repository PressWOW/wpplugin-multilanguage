const { expect, gotoSite, test, visitOk } = require( '../utils/site' );
const fx = require( '../utils/fixtures' );

const { LANGUAGES: L } = fx;

test.describe( 'multilingual comments', () => {
	test( 'submits isolated frontend comments with language feeds and filters edit-comments.php rows and status counts', async ( {
		admin,
		page,
		requestUtils: r,
	} ) => {
		await fx.setup( r, [ L.EN, L.DE ], { postTypes: [ 'post' ] } );
		const pair = await fx.pair(
			r,
			'English thread',
			'German thread',
			'english-thread',
			'german-thread'
		);
		const enComment = 'English frontend discussion note';
		const deComment = 'Deutscher Frontend-Kommentar';
		const body = page.locator( 'body' );

		await gotoSite( page, '/en/english-thread/' );
		await expect( page.locator( '#commentform' ) ).toBeVisible();
		await page.locator( '#comment' ).fill( enComment );
		await Promise.all( [
			page.waitForNavigation(),
			page.locator( '#submit' ).click(),
		] );
		await expect( body ).toContainText( enComment );

		await gotoSite( page, '/de/german-thread/' );
		await expect( page.locator( '#commentform' ) ).toBeVisible();
		await expect( body ).not.toContainText( enComment );
		await page.locator( '#comment' ).fill( deComment );
		await Promise.all( [
			page.waitForNavigation(),
			page.locator( '#submit' ).click(),
		] );
		await expect( body ).toContainText( deComment );
		await expect( body ).not.toContainText( enComment );

		await gotoSite( page, '/en/english-thread/' );
		await expect( body ).toContainText( enComment );
		await expect( body ).not.toContainText( deComment );

		await visitOk( page, '/de/comments/feed/' );
		const feedBody = await body.textContent();
		expect( feedBody ).toContain( deComment );
		expect( feedBody ).not.toContain( enComment );

		const enExtra = await fx.createFixtures( r, 'comments', {
			count: 1,
			post_id: pair.sourceId,
			status: '1',
		} );
		const dePending = await fx.createFixtures( r, 'comments', {
			count: 1,
			post_id: pair.targetId,
			status: '0',
		} );

		await admin.visitAdminPage( 'edit-comments.php' );
		await expect(
			page.getByRole( 'columnheader', { name: 'Language' } ).first()
		).toBeVisible();
		await expect(
			page.locator(
				`#comment-${ dePending.ids[ 0 ] } .column-pwmlang_language`
			)
		).toContainText( 'Deutsch' );
		const expectCounts = async ( counts ) => {
			for ( const [ c, n ] of counts ) {
				await expect(
					page.locator( `.subsubsub .${ c } .count` )
				).toHaveText( n );
			}
		};
		await expectCounts( [
			[ 'all', '(4)' ],
			[ 'approved', '(3)' ],
			[ 'moderated', '(1)' ],
		] );

		await fx.selectAdminLanguage( page, 'de' );
		await expect(
			page.locator( `#comment-${ dePending.ids[ 0 ] }` )
		).toBeVisible();
		await expect(
			page.locator( `#comment-${ enExtra.ids[ 0 ] }` )
		).toHaveCount( 0 );
		await expectCounts( [
			[ 'all', '(2)' ],
			[ 'approved', '(1)' ],
			[ 'moderated', '(1)' ],
		] );

		await fx.selectAdminLanguage( page, 'all' );
		await expect( page.locator( '.subsubsub .all .count' ) ).toHaveText(
			'(4)'
		);
	} );
} );
