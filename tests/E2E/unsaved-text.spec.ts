import { expect, type Frame, type Page, test } from '@playwright/test';

/**
 * tk-cms-refused-save-loses-the-text: what an author typed is theirs until it is stored.
 *
 * A save the server refuses gives it back, the page says it holds something unsaved, and so an OS
 * window with that page asks before it closes. The records are the demo's (src/modules/CmsDemo): an
 * article has a required rich text, whose hidden input no browser asks for, and a page has blocks.
 */
const EMAIL = process.env.CMS_E2E_EMAIL ?? 'owner@semitexa.test';
const PASSWORD = process.env.CMS_E2E_PASSWORD ?? 'walkthrough-2026';
const editorOf = (ref: string): string => `/os/app/cms?ref=${encodeURIComponent(ref)}`;

async function signIn(page: Page): Promise<void> {
    await page.goto('/os/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[name="email"]').fill(EMAIL);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await page.locator('form button[type="submit"], form input[type="submit"]').first().click();
    await page.waitForURL((url) => url.pathname !== '/os/login');
}

const parts = (at: Page | Frame) => ({
    title: at.locator('input[name="title"]'),
    text: at.locator('trix-editor').first(),
    save: at.locator('.top__acts button[type="submit"]'),
    notice: at.locator('.notice'),
    /** What the bar says, and whether the page tells the OS the same. */
    state: async (): Promise<string> => {
        const said = await at.locator('#state').innerText();

        return `${said}${await at.locator('html[data-unsaved]').count() === 1 ? ' (told)' : ''}`;
    },
});
const HELD = 'Unsaved changes (told)';

/** The editor of `ref`, its text on screen: Trix has started and read what it is bound to. */
async function open(at: Page | Frame, ref: string): Promise<void> {
    await at.goto(editorOf(ref), { waitUntil: 'load' });
    await at.waitForFunction(() => Array.from(document.querySelectorAll('trix-editor')).every(
        (el) => (el as HTMLElement & { editor?: unknown }).editor !== undefined,
    ));
}

/** The text through the editor's own way in, as typing it would. */
async function write(at: Page | Frame, text: string): Promise<void> {
    await parts(at).text.evaluate((el, words) => {
        (el as HTMLElement & { editor: { loadHTML(html: string): void } }).editor.loadHTML(words);
    }, text);
}

/** A file for the article's cover. What it holds is not read: the answer to the upload is the test's. */
const pick = (page: Page, mimeType: string): Promise<void> =>
    page.locator('.cover__file').first().setInputFiles({ name: 'cover', mimeType, buffer: Buffer.from('x') });

/** The article `ref` as this test starts from it: stored, and nothing on its page is unsaved. */
async function stored(at: Page | Frame, ref: string): Promise<void> {
    await open(at, ref);
    await parts(at).title.fill('Old title');
    await write(at, '<div>Old text</div>');
    await parts(at).save.click();
    await expect(parts(at).notice).toHaveText('Saved.');
    await expect.poll(parts(at).state).toBe('Saved');
}

test.describe('what was typed and not stored', () => {
    test.beforeEach(({ page }) => signIn(page));

    test('comes back from a save that was refused, and can be saved then', async ({ page }) => {
        await stored(page, 'demo:article:e2e-refused');
        const { title, text, save, notice, state } = parts(page);
        await title.fill('New title');
        await write(page, '');
        await save.click();

        await expect(notice).toHaveText('Fill in the field “Текст”.');
        await expect(title).toHaveValue('New title');
        await expect.poll(state).toBe(HELD);

        await write(page, '<div>New text</div>');
        await save.click();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        await open(page, 'demo:article:e2e-refused');
        await expect(title).toHaveValue('New title');
        await expect(text).toHaveText('New text');
        expect(await state(), 'nobody has touched it').toBe('Saved');
    });

    test('is a block added, moved or taken away as much as a word', async ({ page }) => {
        const ref = 'demo:page:e2e-unsaved';
        const { title, save, notice, state } = parts(page);
        const blocks = page.locator('[data-block]');
        await open(page, ref);
        await title.fill('Two passages');
        while (await blocks.count() > 0) await blocks.first().locator('[data-block-remove]').click();
        for (const [at, words] of ['First', 'Second'].entries()) {
            await page.locator('[data-block-add="text"]').click();
            await blocks.nth(at).locator('trix-editor').click();
            await page.keyboard.type(words);
        }
        await save.click();
        await expect(notice).toHaveText('Saved.');

        for (const [button, held] of [
            [blocks.first().locator('[data-block-move="up"]'), false], // the first already
            [blocks.first().locator('[data-block-move="down"]'), true],
            [blocks.first().locator('[data-block-remove]'), true],
            [page.locator('[data-block-add="text"]'), true],
        ] as const) {
            await page.goto('about:blank');
            await open(page, ref);
            await expect(blocks.locator('trix-editor')).toHaveText(['First', 'Second']);
            expect(await state()).toBe('Saved');
            await button.click();
            await expect.poll(state).toBe(held ? HELD : 'Saved');
            // Left without the browser's question: the next round starts from what is stored.
            await page.evaluate(() => window.addEventListener('beforeunload', (e) => e.stopImmediatePropagation(), true));
        }
    });

    for (const [where, put, inPlace] of [
        ['for the cover', (page: Page) => pick(page, 'image/png'), true],
        ['into the text', (page: Page) => parts(page).text.evaluate((el) => {
            (el as HTMLElement & { editor: { insertFile(file: File): void } }).editor
                .insertFile(new File(['x'], 'a.png', { type: 'image/png' }));
        }), false],
    ] as const) {
        test(`stays unsaved when Save was pressed over a picture ${where} that then did not arrive`, async ({ page }) => {
            await stored(page, `demo:article:e2e-picture-${where.replaceAll(' ', '-')}`);
            const { title, text, save, state } = parts(page);
            const alerts: string[] = [];
            let fail = (): void => {};
            let saves = 0;
            page.on('dialog', async (dialog) => { alerts.push(dialog.message()); await dialog.dismiss(); });
            page.on('request', (request) => { saves += request.url().endsWith('/os/app/cms/save') ? 1 : 0; });
            await page.route('**/os/app/cms/media', async (route) => {
                await new Promise<void>((done) => { fail = done; });
                await route.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"No room."}' });
            });
            const upload = page.waitForRequest('**/os/app/cms/media');
            await put(page);
            await upload;
            await title.fill('New title');
            await expect.poll(state).toBe(HELD);
            await save.click();
            expect(await state(), 'nothing is being saved').toBe(HELD);
            fail();
            await expect(page.locator('.cover__err')).toHaveText(inPlace ? 'No room.' : '');
            await expect.poll(() => alerts).toEqual(inPlace ? [] : ['No room.']);
            await expect.poll(state).toBe(HELD);
            await expect(text.locator('figure')).toHaveCount(0);
            expect(saves, 'without the picture it was not sent').toBe(0);

            await save.click();
            await expect.poll(state, 'Save is held no longer').toBe('Saved');
            await expect(title).toHaveValue('New title');
        });
    }

    test('is no picture that was refused, nor is Save held by one nobody answers about', async ({ page }) => {
        await page.clock.install();
        await stored(page, 'demo:article:e2e-picture-refused');
        const { title, save, state } = parts(page);
        const browserAsks = () => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
        let silent = false;
        await page.route('**/os/app/cms/media', async (route) => {
            if (!silent) await route.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"No room."}' });
        });
        for (const [type, said] of [
            ['image/gif', 'Only images can be added: JPEG, PNG or WebP.'],
            ['image/png', 'No room.'],
        ] as const) {
            await pick(page, type);
            await expect(page.locator('.cover__err')).toHaveText(said);
            await expect.poll(state).toBe('Saved');
        }

        silent = true;
        await pick(page, 'image/png');
        await expect.poll(state, 'on its way it is as much to lose as a word').toBe('Saving… (told)');
        expect(await browserAsks()).toBe(true);
        await page.clock.fastForward(120_000);
        await expect(page.locator('.cover__err')).toHaveText('The upload is taking too long. Try again.');
        await expect.poll(state).toBe('Saved');
        expect(await browserAsks()).toBe(false);

        // Nor is a text stored that is on its way, whatever becomes of a picture meanwhile.
        silent = false;
        let arrive = (): void => {};
        const arrives = new Promise<void>((done) => { arrive = done; });
        await page.route('**/os/app/cms/save', async (route) => { await arrives; await route.continue(); }, { times: 1 });
        await title.fill('New title');
        expect(await state()).toBe(HELD);
        // In the page itself: whatever Playwright does waits for the page that comes.
        const meanwhile = await page.evaluate(async () => {
            const at = <E extends Element>(selector: string): E => document.querySelector<E>(selector)!;
            const why = at('.cover__err');
            const refused = new Promise((done) => { new MutationObserver(done).observe(why, { childList: true }); });
            const picked = new DataTransfer();
            for (let i = 0; i < 2; i++) at<HTMLButtonElement>('.top__acts button[type="submit"]').click();
            picked.items.add(new File(['x'], 'cover', { type: 'image/png' }));
            at<HTMLInputElement>('.cover__file').files = picked.files;
            at('.cover__file').dispatchEvent(new Event('change', { bubbles: true }));
            await refused;
            for (let i = 0; i < 9; i++) await null; // the script goes on after it has said why

            return [why.textContent, at('#state').textContent, document.documentElement.hasAttribute('data-unsaved')];
        });
        expect(meanwhile).toEqual(['No room.', 'Saving…', true]);
        arrive();
        await expect.poll(state).toBe('Saved');
        await expect(title).toHaveValue('New title');
    });

    test('is asked about by the window it stands in, until it is stored', async ({ page }) => {
        const windows = page.locator('#wm-layer .os-win');
        const question = page.locator('dialog.os-question');
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        await page.locator('.os-launcher-default [data-act="open-dialog"][data-skill="Content"]').first().click();
        const win = windows.filter({ has: page.locator('.os-win__title', { hasText: 'Content' }) }).last();
        await expect(win.locator('iframe')).toBeVisible({ timeout: 10_000 });
        const id = await win.getAttribute('data-id');
        const own = page.locator(`#wm-layer .os-win[data-id="${id}"]`);
        const frame = (await (await own.locator('iframe').elementHandle())!.contentFrame())!;
        await stored(frame, 'demo:article:e2e-window');
        const { title, save, notice, state } = parts(frame);
        const cross = own.locator('[data-act="dlg-close"]');

        await title.fill('New title');
        await cross.click();
        await expect(question).toContainText('Close without saving?');
        await question.getByRole('button', { name: 'Stay' }).click();
        await expect(title).toHaveValue('New title');

        // On its way it is stored nowhere yet.
        let answer = (): void => {};
        await page.route('**/os/app/cms/save', async (route) => {
            await new Promise<void>((done) => { answer = done; });
            await route.continue();
        });
        const sent = page.waitForRequest('**/os/app/cms/save');
        await save.click();
        await sent;
        await cross.click();
        await expect(question).toBeVisible();
        await question.getByRole('button', { name: 'Stay' }).click();
        answer();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        await cross.click();
        await expect(own).toHaveCount(0);
        await expect(question).toHaveCount(0);
    });
});
