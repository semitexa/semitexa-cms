import { expect, type Locator, test } from '@playwright/test';

/**
 * tk-cms-editor-title-and-disabled-tools-are-hard-to-see. The title was a line of large text like any heading, with no
 * sign of the cursor's field either, and a tool that is disabled was drawn at 3% of its colour: in dark it was not there.
 */
const EMAIL = process.env.CMS_E2E_EMAIL ?? 'owner@semitexa.test';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? 'walkthrough-2026';

/** How much of a tool's icon is seen: Trix draws it on ::before. */
const seen = (tool: Locator): Promise<number> => tool.evaluate((el) => Number(getComputedStyle(el).opacity) * Number(getComputedStyle(el, '::before').opacity));

for (const mode of ['light', 'dark']) {
    test(`the title is a field and a disabled tool is there to be seen, in ${mode}`, async ({ page }) => {
        await page.goto('/os/login', { waitUntil: 'domcontentloaded' });
        await page.locator('input[name="email"]').fill(EMAIL);
        await page.locator('input[name="password"]').fill(PASSWORD);
        await page.locator('form button[type="submit"], form input[type="submit"]').first().click();
        await page.waitForURL((url) => url.pathname !== '/os/login');
        await page.goto(`/os/app/cms?ref=${encodeURIComponent('demo:article:e2e-look')}`, { waitUntil: 'load' });
        await page.evaluate((mode) => document.documentElement.setAttribute('data-skin-mode', mode), mode);

        const title = page.locator('input[name="title"]');
        const looks = () => title.evaluate((el) => {
            const { borderTopWidth, borderTopColor, backgroundColor, boxShadow } = getComputedStyle(el);

            return { framed: borderTopWidth === '1px' && borderTopColor !== backgroundColor && borderTopColor !== 'rgba(0, 0, 0, 0)', ring: boxShadow !== 'none' };
        });
        expect(await looks()).toEqual({ framed: true, ring: false });
        await title.focus();
        expect(await looks()).toEqual({ framed: true, ring: true });

        const [undo, bold] = ['undo', 'bold'].map((tool) => page.locator(`.trix-button--icon-${tool}`).first());
        await expect(undo).toBeDisabled();
        await expect(bold).toBeEnabled();
        for (const hover of [false, true]) {
            if (hover) await undo.hover({ force: true });
            const [disabled, enabled] = [await seen(undo), await seen(bold)];
            expect(disabled, 'faint').toBeLessThan(enabled / 2);
            expect(disabled, 'but there').toBeGreaterThan(0.2);
        }
    });
}
