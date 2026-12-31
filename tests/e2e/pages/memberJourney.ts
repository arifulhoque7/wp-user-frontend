import { expect, type Page } from '@playwright/test';
import { Base } from './base';
import { Selectors } from './selectors';
import { Urls } from '../utils/testData';

/** An ordinary member buying, using and cancelling a subscription pack on the frontend. */
export class MemberJourneyPage extends Base {
    readonly s = Selectors.memberJourney;

    constructor(page: Page) {
        super(page);
    }

    async openCheckout(packId: number) {
        await this.page.goto(`${Urls.baseUrl}/payment/?action=wpuf_pay&type=pack&pack_id=${packId}`);
        await expect(this.page.locator(this.s.pay)).toBeVisible();
    }

    async validateTotal(total: string) {
        await expect(this.page.locator(this.s.orderTotal).first()).toHaveText(total);
    }

    async applyCoupon(code: string) {
        const open = this.page.locator(this.s.couponOpen);
        if (await open.isVisible()) {
            await open.click();
        }
        await this.page.locator(this.s.couponInput).fill(code);
        await this.page.locator(this.s.couponApply).click();
    }

    async validateText(text: string | RegExp) {
        await expect(this.page.locator(this.s.main).first()).toContainText(text);
    }

    async payByBank() {
        await this.page.locator(this.s.bankRadio).check({ force: true });
        await this.page.locator(this.s.pay).click();
        await this.page.waitForURL(/order-received/);
    }

    async validatePackActive(active: boolean) {
        await this.page.goto(`${Urls.baseUrl}/subscription/`);
        await expect(this.page.locator(this.s.main).first()).toBeVisible();
        await this.page.waitForLoadState('networkidle');
        await expect(this.page.locator(this.s.packActive)).toHaveCount(active ? 1 : 0);
    }

    /** Send the form once; the server's answer decides, not the page text. */
    async submitPost(url: string, title: string) {
        await this.page.goto(url);
        await this.page.locator(this.s.postTitle).fill(title);
        await this.page.locator(this.s.postContent).fill('Written by a paying member');
        const answer = this.page.waitForResponse((r) => /\/submissions/.test(r.url()) && r.request().method() === 'POST');
        await this.page.locator(this.s.submit).click();
        expect((await answer).status()).toBe(200);
        await this.page.waitForURL((to) => to.pathname !== new URL(url).pathname); // on to the new post
    }

    /** No open form, and the page says why. */
    async validateFormClosed(url: string, reason: string | RegExp = /subscription|pack/i) {
        await this.page.goto(url);
        await expect(this.page.locator(this.s.main).first()).toBeVisible();
        await this.page.waitForLoadState('networkidle');
        const submit = this.page.locator(this.s.submit);
        if (await submit.count()) {
            await expect(submit).toBeDisabled();
        }
        await this.validateText(reason);
    }

    async cancelPack() {
        await this.page.goto(`${Urls.baseUrl}/subscription/`);
        await this.page.locator(this.s.cancelPack).first().click();
        await expect(this.page.locator(this.s.cancelQuestion)).toBeVisible();
        await Promise.all([
            this.page.waitForResponse((r) => r.request().method() === 'POST' && r.request().isNavigationRequest()),
            this.page.locator(this.s.cancelPack).last().click(),
        ]);
    }
}
