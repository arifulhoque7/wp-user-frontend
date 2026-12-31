import { type Page } from '@playwright/test';

/**
 * Sign the page's context in with one POST to wp-login.php: no form, no typing.
 * True when WordPress set its login cookie. The page itself does not move.
 */
export async function wpLoginRequest( page: Page, baseUrl: string, login: string, password: string ): Promise<boolean> {
    const context = page.context();
    await context.request.post( `${ baseUrl }/wp-login.php`, {
        form: { log: login, pwd: password, rememberme: 'forever', 'wp-submit': 'Log In' },
        headers: { Origin: baseUrl, Referer: `${ baseUrl }/wp-login.php` },
        maxRedirects: 0,
    } );
    return ( await context.cookies( baseUrl ) ).some( ( cookie ) => cookie.name.startsWith( 'wordpress_logged_in_' ) );
}

/**
 * Log in and open the home page: by request, or through the form when that is refused.
 *
 * wp-login.php empties `#user_pass` about 200ms after the page loads (its
 * focus script). Under load a fill could land before that timer and be wiped,
 * so the browser's required check stopped the submit and the test waited out
 * its timeout. The password is filled once the timer has run and checked
 * right before the click.
 */
export async function wpLoginForm( page: Page, baseUrl: string, login: string, password: string ) {
    if ( await wpLoginRequest( page, baseUrl, login, password ).catch( () => false ) ) {
        await page.goto( baseUrl, { waitUntil: 'load' } );
        return;
    }

    await page.goto( `${ baseUrl }/wp-login.php`, { waitUntil: 'load' } );
    await page.waitForTimeout( 500 );

    const pass = page.locator( '#user_pass' );
    await page.locator( '#user_login' ).fill( login );
    await pass.fill( password );

    if ( ( await pass.inputValue() ) !== password ) {
        await pass.fill( password );
    }

    await Promise.all( [
        page.waitForURL( ( url ) => ! url.pathname.endsWith( '/wp-login.php' ), { timeout: 30000 } ),
        page.locator( '#wp-submit' ).click(),
    ] );
    await page.waitForLoadState( 'load' );
}
