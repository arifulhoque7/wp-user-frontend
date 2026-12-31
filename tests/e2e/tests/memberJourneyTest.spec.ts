import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { faker } from '@faker-js/faker';
import { AiFormBuilderPage, aiWp } from '../pages/aiFormBuilder';
import { BasicLoginPage } from '../pages/basicLogin';
import { MemberJourneyPage } from '../pages/memberJourney';
import { PostFormSettingsPage } from '../pages/postFormSettings';
import { Users } from '../utils/testData';
import { clearSavedSession } from '../utils/authSession';
import { configureSpecFailFast } from '../utils/specFailFast';

/**
 * A subscriber (not the admin) buys a pack by bank, posts with it until it is
 * used up and cancels it. Self-contained: seeds its member, pack, coupon and
 * form, and removes them.
 *
 * @Test_Scenarios : [Member journey: subscription pack]
 * @Test_MJ0001 : A form that needs a pack is closed to a member without one
 * @Test_MJ0002 : Paying by bank gives no pack until the admin accepts it
 * @Test_MJ0003 : The accepted payment activates the pack
 * @Test_MJ0004 : The pack lets the member post, and only as often as it allows
 * @Test_MJ0005 : Cancelling ends the pack and closes the form
 * @Test_MJ0006 : A coupon lowers the total; a wrong code changes nothing (Pro)
 */

let memberContext: BrowserContext;
let adminContext: BrowserContext;
let memberPage: Page;
let adminPage: Page;
let member: MemberJourneyPage;
let seed: { user: number; pack: number; coupon: number; form: number; page: number; url: string };

const tag = faker.string.alphanumeric(6).toLowerCase();
const login = `qa_mj_${tag}`;
const password = faker.string.alphanumeric(16);
const coupon = `MJ${tag}`.toUpperCase();
const title = `MJ post ${tag}`;

/** Status and author of the member's posts of this run. */
const posts = (): string[] => JSON.parse(aiWp(['eval', `echo wp_json_encode( wp_list_pluck( get_posts( [ 'author' => ${seed.user}, 'post_status' => 'any', 'numberposts' => -1 ] ), 'post_title' ) );`], true).trim().split('\n').pop() as string);

test.beforeAll(async ({ browser }) => {
    const php = `
        $user = wp_insert_user( [ 'user_login' => '${login}', 'user_pass' => '${password}', 'user_email' => '${login}@example.test', 'role' => 'subscriber' ] );
        $pack = wp_insert_post( [ 'post_type' => 'wpuf_subscription', 'post_status' => 'publish', 'post_title' => 'MJ pack ${tag}' ] );
        foreach ( [ '_billing_amount' => '20', '_expiration_number' => '1', '_expiration_period' => 'month', '_recurring_pay' => 'no', '_post_type_name' => [ 'post' => '1' ] ] as $k => $v ) { update_post_meta( $pack, $k, $v ); }
        $coupon = wp_insert_post( [ 'post_type' => 'wpuf_coupon', 'post_status' => 'publish', 'post_title' => '${coupon}' ] );
        foreach ( [ '_code' => '${coupon}', '_type' => 'amount', '_amount' => '5', '_package' => [ 'all' ] ] as $k => $v ) { update_post_meta( $coupon, $k, $v ); }
        $form = wpuf_create_sample_form( 'MJ form ${tag}', 'wpuf_forms' );
        update_post_meta( $form, 'wpuf_form_settings', array_merge( (array) wpuf_get_form_settings( $form ), [ 'post_status' => 'publish', 'payment_options' => 'on', 'choose_payment_option' => 'force_pack_purchase' ] ) );
        $page = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'MJ form ${tag}', 'post_content' => '[wpuf_form id="' . $form . '"]' ] );
        echo wp_json_encode( [ 'user' => $user, 'pack' => $pack, 'coupon' => $coupon, 'form' => $form, 'page' => $page, 'url' => get_permalink( $page ) ] );`;
    seed = JSON.parse(aiWp(['eval', php], true).trim().split('\n').pop() as string);

    memberContext = await browser.newContext();
    adminContext = await browser.newContext();
    memberPage = await memberContext.newPage();
    adminPage = await adminContext.newPage();
    member = new MemberJourneyPage(memberPage);
    await new BasicLoginPage(memberPage).basicLogin(login, password);
    await new BasicLoginPage(adminPage).basicLogin(Users.adminUsername, Users.adminPassword);
});

test.afterAll(async () => {
    await memberContext?.close();
    await adminContext?.close();
    clearSavedSession(login);
    if (!seed) {
        return;
    }
    aiWp(['eval', `
        require_once ABSPATH . 'wp-admin/includes/user.php';
        global $wpdb;
        foreach ( get_posts( [ 'post_type' => 'wpuf_input', 'post_parent' => ${seed.form}, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) { wp_delete_post( $id, true ); }
        foreach ( [ ${seed.pack}, ${seed.coupon}, ${seed.form}, ${seed.page} ] as $id ) { wp_delete_post( $id, true ); }
        foreach ( [ 'wpuf_transaction', 'wpuf_subscribers' ] as $table ) { $wpdb->delete( $wpdb->prefix . $table, [ 'user_id' => ${seed.user} ] ); }
        wp_delete_user( ${seed.user} );`], true);
});

test.describe('Member journey: subscription pack', () => {
    configureSpecFailFast();

    test('MJ0001 : A form that needs a pack is closed to a member without one', { tag: ['@Lite', '@Subscription', '@Negative', '@Test_MJ0001'] }, async () => {
        await member.validateFormClosed(seed.url);
    });

    test('MJ0002 : Paying by bank gives no pack until the admin accepts it', { tag: ['@Lite', '@Subscription', '@Test_MJ0002'] }, async () => {
        await member.openCheckout(seed.pack);
        await member.validateTotal('$20.00');
        await member.payByBank();
        await member.validatePackActive(false);
        await member.validateFormClosed(seed.url);
    });

    test('MJ0003 : The accepted payment activates the pack', { tag: ['@Lite', '@Subscription', '@Test_MJ0003'] }, async () => {
        await new PostFormSettingsPage(adminPage).acceptPayment();
        await member.validatePackActive(true);
        await member.validateText(`MJ pack ${tag}`);
    });

    test('MJ0004 : The pack lets the member post, and only as often as it allows', { tag: ['@Lite', '@Subscription', '@Test_MJ0004'] }, async () => {
        await member.submitPost(seed.url, title);
        expect(posts()).toEqual([title]);
        await member.validateFormClosed(seed.url, 'You have used all the posts your plan allows');
    });

    test('MJ0005 : Cancelling ends the pack and closes the form', { tag: ['@Lite', '@Subscription', '@Test_MJ0005'] }, async () => {
        await member.cancelPack();
        await member.validatePackActive(false);
        await member.validateFormClosed(seed.url);
        expect(posts()).toEqual([title]);
    });

    test('MJ0006 : A coupon lowers the total; a wrong code changes nothing', { tag: ['@Pro', '@Subscription', '@Test_MJ0006'] }, async () => {
        test.skip(!new AiFormBuilderPage(memberPage).proActive(), 'Coupons are a Pro feature');
        await member.openCheckout(seed.pack);
        await member.applyCoupon('NO-SUCH-CODE');
        await member.validateText(/coupon/i);
        await member.validateTotal('$20.00');
        await member.applyCoupon(coupon);
        await member.validateText(`Coupon "${coupon}" applied`);
        await member.validateTotal('$15.00');
    });
});
