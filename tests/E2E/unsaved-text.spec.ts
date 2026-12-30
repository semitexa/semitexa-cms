import { expect, type Frame, type Page, type Route, test } from '@playwright/test';

/**
 * tk-cms-refused-save-loses-the-text, tk-cms-save-answered-by-another-page: what an author typed is
 * theirs until it is stored. tk-cms-page-older-than-the-record: and what somebody else stored is theirs.
 *
 * The page stays where it is while it is saved, whatever answers. It says that it holds something
 * unsaved until the record has it, and so an OS window with that page asks before it closes. The records
 * are the demo's (src/modules/CmsDemo): an article has a required rich text, whose hidden input no
 * browser asks for, and a page has blocks.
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
const GOING = 'Saving… (told)';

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

/** A file for the first cover there is. What it holds is not read: the answer to the upload is the test's. */
const pick = (page: Page, mimeType: string): Promise<void> =>
    page.locator('.cover__file').first().setInputFiles({ name: 'cover', mimeType, buffer: Buffer.from('x') });

/** A picture for the text, as one dropped there. */
const drop = (page: Page): Promise<void> => parts(page).text.evaluate((el) => {
    (el as HTMLElement & { editor: { insertFile(file: File): void } }).editor
        .insertFile(new File(['x'], 'a.png', { type: 'image/png' }));
});

/** What the page sends to be stored, as the server reads it. */
function sentBy(page: Page): Record<string, string>[] {
    const saves: Record<string, string>[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith('/os/app/cms/save')) saves.push(Object.fromEntries(new URLSearchParams(request.postData() ?? '')));
    });

    return saves;
}

/** The answers to `address` wait until the function given back is called, once for each. */
async function held(page: Page, address: string, answer: (route: Route) => Promise<void>): Promise<() => Promise<void>> {
    const waiting: (() => void)[] = [];
    await page.route(address, async (route) => {
        await new Promise<void>((done) => { waiting.push(done); });
        await answer(route);
    });

    return async () => {
        await expect.poll(() => waiting.length).toBeGreaterThan(0);
        waiting.shift()!();
    };
}

/** The article `ref` as this test starts from it: stored, without a picture, and nothing on its page is unsaved. */
async function stored(at: Page | Frame, ref: string): Promise<void> {
    await open(at, ref);
    await parts(at).title.fill('Old title');
    await write(at, '<div>Old text</div>');
    await at.locator('.cover__clear').evaluate((el: HTMLButtonElement) => el.click());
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

        // Refused is not saved, also where nothing was changed.
        await page.route('**/os/app/cms/save', async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, body: (await response.text()).replace(' data-editor', '$& data-unsaved') });
        });
        await save.click();
        await expect.poll(state).toBe(HELD);
    });

    test('comes back from a save that was pressed before the script of the page had come', async ({ page }) => {
        const { title, save, notice, state } = parts(page);
        const late = '**/js/content-shell.js*';
        await page.route(late, (route) => route.abort());
        await open(page, 'demo:article:e2e-no-script');
        await title.fill('New title');
        await write(page, '');
        await page.unroute(late);
        await Promise.all([page.waitForNavigation(), save.click()]);

        await expect(notice).toHaveText('Fill in the field “Текст”.');
        await expect(title).toHaveValue('New title');
        await expect.poll(state).toBe(HELD);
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

    /** tk-cms-newer-attributes-of-a-block-are-dropped: `justify` came back as `left`, and an attribute not at all. */
    test('keeps what a newer version said of a block while its words are changed here', async ({ page }) => {
        const ref = 'demo:page:e2e-newer-attributes';
        const newer = { kind: 'text', payload: '<div>Hi</div>', layout: { align: 'justify', size: 'small', columns: 2 }, notes: {} };
        const { save, notice, title } = parts(page);
        await open(page, ref);
        await title.fill('Newer');
        await page.evaluate((text) => {
            document.querySelector('[data-blocks]')?.removeAttribute('data-blocks');
            document.querySelector<HTMLInputElement>('input[name="body"]')!.value = text;
        }, JSON.stringify({ format: 'semitexa.cms.blocks/v1', blocks: [newer] }));
        await save.click();
        await expect(notice).toHaveText('Saved.');

        await page.goto('about:blank');
        await open(page, ref);
        const align = page.locator('[data-block] [data-block-align]');
        await expect(align.locator('option:checked')).toHaveText('As it is');
        const sent = sentBy(page);
        const blocks = (at: number): unknown => JSON.parse(sent[at].body).blocks;
        await write(page, '<div>Changed here</div>');
        await save.click();
        await expect.poll(() => sent.length).toBe(1);
        expect(blocks(0)).toEqual([{ ...newer, payload: '<div>Changed here</div>' }]);

        await expect(notice).toHaveText('Saved.');
        await expect(align.locator('option:checked')).toHaveText('As it is');
        await align.selectOption('center');
        await save.click();
        await expect.poll(() => sent.length).toBe(2);
        expect(blocks(1), 'the author chose another one, and that one only').toEqual([{
            ...newer, payload: '<div>Changed here</div>', layout: { ...newer.layout, align: 'center' },
        }]);
    });

    /** Review of #36: names every object has already, a number JavaScript rounds, and a layout that is no list of choices. */
    test('sends back what it does not know as it was written', async ({ page }) => {
        const ref = 'demo:page:e2e-names-and-numbers';
        const beyond = '"sourceId":9007199254740993,"ratio":2.0,"7":"seven","toString":"label","__proto__":{"alt":{}}';
        const inside = '"constructor":"grid","width":12345678901234567';
        const block = (words: string, layout: string) => `{"kind":"text","payload":"<div>${words}</div>","layout":${layout},${beyond}}`;
        // Nothing in it by the names known here, so it was taken for an empty block and left out.
        const gallery = '{"kind":"image","payload":"","layout":{"align":"left","size":"full"},"alt":"The front","gallery":["asset-1"]}';
        const page1 = (first: string, second: string) => `{"format":"semitexa.cms.blocks/v1","blocks":[${first},${second},${gallery}],"theme":{"dark":{}},${beyond}}`;
        // The order of the names is nobody's to keep: only what stands under them.
        const said = (body: string) => JSON.parse(body, (_, value, context?: { source?: string }) => (typeof value === 'number' ? context?.source : value));
        const { save, notice, title } = parts(page);
        await open(page, ref);
        await title.fill('Names');
        await page.evaluate((text) => {
            document.querySelector('[data-blocks]')?.removeAttribute('data-blocks');
            document.querySelector<HTMLInputElement>('input[name="body"]')!.value = text;
        }, page1(block('One', `{"align":"left","size":"full",${inside}}`), block('Two', '"wide"')));
        await save.click();
        await expect(notice).toHaveText('Saved.');

        await page.goto('about:blank');
        await open(page, ref);
        const sent = sentBy(page);
        const second = page.locator('[data-block]').nth(1);
        await expect(second.locator('option:checked')).toHaveText(['As it is', 'As it is']);
        await page.locator('[data-block]').first().locator('[data-block-align]').selectOption('right');
        await save.click();
        await expect.poll(() => sent.length).toBe(1);
        expect(said(sent[0].body)).toEqual(said(page1(block('One', `{"align":"right","size":"full",${inside}}`), block('Two', '"wide"'))));
        expect(sent[0].body).toContain('"__proto__":{"alt":{}}');
        await expect(page.locator('[data-block-why]:visible'), 'nothing of it is left out').toHaveCount(0);

        await expect(notice).toHaveText('Saved.');
        await second.locator('[data-block-size]').selectOption('small');
        await save.click();
        await expect.poll(() => sent.length).toBe(2);
        expect(said(sent[1].body).blocks[1].layout, 'one was chosen here, and the other is what is drawn').toEqual({ align: 'left', size: 'small' });
    });

    /** tk-cms-edits-of-an-unreadable-page-are-dropped: it had an editor, the save dropped what was done in it, and the page said Saved. */
    test('cannot be typed over a text the editor does not read, and the rest of the page is saved', async ({ page }) => {
        const ref = 'demo:page:e2e-unreadable';
        const newer = '{"format":"semitexa.cms.blocks/v1","blocks":[{"kind":"video","payload":"<div>Hi & bye</div>","src":"/v/1"}]}';
        const { title, save, notice, state } = parts(page);
        await open(page, ref);
        await title.fill('Before');
        // As a newer console would have stored it.
        await page.evaluate((text) => {
            document.querySelector('[data-blocks]')?.removeAttribute('data-blocks');
            document.querySelector<HTMLInputElement>('input[name="body"]')!.value = text;
        }, newer);
        await save.click();
        await expect(notice).toHaveText('Saved.');

        await page.goto('about:blank');
        await open(page, ref);
        await expect(page.locator('.blocks__kept')).toContainText('This text cannot be edited here');
        await expect(page.locator('trix-editor, [data-block], [data-block-add]'), 'nothing to work on in vain').toHaveCount(0);
        await page.getByText('Show what is stored').click();
        await expect(page.locator('.blocks__stored')).toHaveText(newer);
        await title.fill('After');
        await expect.poll(state).toBe(HELD);
        const sent = sentBy(page);
        await save.click();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        expect(sent.map(({ title: name, body }) => [name, body])).toEqual([['After', newer]]);
        await open(page, ref);
        await expect(title).toHaveValue('After');
        await expect(page.locator('input[name="body"]')).toHaveValue(newer);
    });

    test('is a description whose block has no image to be stored with', async ({ page }) => {
        const ref = 'demo:page:e2e-no-image';
        const { title, save, notice, state } = parts(page);
        const blocks = page.locator('[data-block]');
        const why = blocks.locator('[data-block-why]');
        const image = page.locator('[data-block-add="image"]');
        const but = 'Saved. An image block that has no image was not saved: choose one for it, or remove the block.';
        const saves = sentBy(page);
        let refused = false;
        const arrive = await held(page, '**/os/app/cms/media', (route) => refused
            ? route.fulfill({ status: 422, contentType: 'application/json', body: '{"error":"Too large."}' })
            : route.fulfill({ status: 200, contentType: 'application/json', body: '{"assetId":"e2e-picture","url":"/e2e-picture.png"}' }));
        await open(page, ref);
        while (await blocks.count() > 0) await blocks.first().locator('[data-block-remove]').click();
        await title.fill('Goes on');

        // Nothing in it is nothing to lose.
        await image.click();
        await save.click();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');

        await blocks.locator('[data-block-alt]').fill('The front of the museum');
        await blocks.locator('[data-block-alt]').blur();
        await expect(why, 'it is still being filled in').toBeHidden();
        await save.click();
        await expect(why).toHaveText('This block is not saved: it has no image. Choose one, or remove the block.');
        await expect(notice).toHaveText(but);
        await expect(notice).toHaveClass('notice notice--warn');
        await expect.poll(state).toBe(HELD);
        expect(saves.at(-1)).toMatchObject({ title: 'Goes on', body: '' });

        await blocks.locator('[data-block-alt]').fill('The front of the museum in 1912');
        await blocks.locator('[data-block-alt]').blur();
        await expect(why, 'it is as true as before').toBeVisible();

        // Not while an image is on its way to it, and again when that one did not come.
        refused = true;
        await pick(page, 'image/png');
        await expect(why).toBeHidden();
        await blocks.locator('[data-block-alt]').fill('The front of the museum');
        await blocks.locator('[data-block-alt]').blur();
        await expect(why).toBeHidden();
        await arrive();
        await expect(blocks.locator('.cover__err')).toHaveText('Too large.');
        await expect(why).toBeVisible();
        refused = false;

        // Pressed while the image is on its way, Save waits for it, and nothing is missing.
        await blocks.locator('[data-block-alt]').fill('');
        await blocks.locator('[data-block-alt]').blur();
        await expect(why).toBeHidden();
        await blocks.locator('[data-block-alt]').fill('The front of the museum');
        await pick(page, 'image/png');
        await save.click();
        await expect.poll(state).toBe(GOING);
        await expect(why).toBeHidden();
        await arrive();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        expect(saves.at(-1)!.body).toContain('The front of the museum');

        // Taken off again, and put back: the block stops saying it then, and not at the next save.
        await blocks.locator('.cover__clear').click();
        await save.click();
        await expect(why).toBeVisible();
        await expect(notice).toHaveText(but);
        await pick(page, 'image/png');
        await arrive();
        await expect(why).toBeHidden();
        await blocks.locator('[data-block-remove]').click();
        await save.click();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
    });

    test('is still in the editor when something else answers than the editor, which says why', async ({ page }) => {
        await page.clock.install();
        await stored(page, 'demo:article:e2e-no-answer');
        const { title, text, save, notice, state } = parts(page);
        const saves = sentBy(page);
        const said = async (why: string): Promise<void> => {
            await expect(notice).toHaveText(why);
            await expect(notice).toHaveAttribute('role', 'alert');
            await expect(notice).toHaveClass('notice notice--bad');
            expect(await state()).toBe(HELD);
            await expect(title).toHaveValue('New title');
            await expect(text).toHaveText('An hour of writing');
        };
        const noAnswer = 'The site gave no proper answer, so this text may not be saved. It is still on this page: check your connection and press Save again.';
        await title.fill('New title');
        await write(page, '<div>An hour of writing</div>');
        for (const [answer, why] of [
            [(route: Route) => route.fulfill({ status: 502, contentType: 'text/html', body: '<h1>Bad gateway</h1>' }), noAnswer],
            [(route: Route) => route.fulfill({ status: 413 }), 'Not saved (413). The text is still on this page: try again, or copy it.'],
            [(route: Route) => route.fulfill({ contentType: 'text/html', body: '<form>Who are you?</form>' }), noAnswer],
            [(route: Route) => route.fulfill({ status: 409 }), 'Not saved (409). The text is still on this page: try again, or copy it.'],
            // The editor's page as it is when somebody opens it, and one that has not come whole.
            [(route: Route) => route.fulfill({ contentType: 'text/html', body: '<form data-editor><div class="body"></div></form>' }), noAnswer],
            [(route: Route) => route.fulfill({ contentType: 'text/html', body: '<form data-editor><p class="notice">Saved.</p></form>' }), noAnswer],
            [(route: Route) => route.abort(), noAnswer],
        ] as const) {
            await page.route('**/os/app/cms/save', answer, { times: 1 });
            // Pressed twice, it does not go again by itself: the author reads why first.
            await save.evaluate((el: HTMLButtonElement) => { el.click(); el.click(); });
            await said(why);
        }
        expect(saves).toHaveLength(7);

        // Nobody waits longer than a minute.
        await page.route('**/os/app/cms/save', () => {}, { times: 1 });
        await save.click();
        await expect.poll(state).toBe(GOING);
        await page.clock.fastForward(59_000);
        expect(await state()).toBe(GOING);
        await page.clock.fastForward(1_000);
        await said(noAnswer);

        // The record went, and is there again.
        const ref = page.locator('input[name="ref"]');
        await ref.evaluate((el: HTMLInputElement) => { el.value = 'demo:nothing:here'; });
        await save.click();
        await said('Not saved: there is no such record any more. The text is still on this page: copy it.');
        await ref.evaluate((el: HTMLInputElement) => { el.value = 'demo:article:e2e-no-answer'; });

        // The session ended, and there is a new one from another tab: this page saves with that.
        await page.context().clearCookies();
        await save.click();
        await said('Not saved: you are signed out. Sign in again in another tab, then press Save here: the text is still on this page.');
        await signIn(await page.context().newPage());
        const token = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')!.value;
        await page.route('**/os/app/cms/media', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: '{"assetId":"","error":"No room."}' }));
        page.on('dialog', (dialog) => dialog.dismiss());
        for (const put of [() => pick(page, 'image/png'), () => drop(page)]) {
            const upload = page.waitForRequest('**/os/app/cms/media');
            await put();
            expect((await upload).postData()).toContain(decodeURIComponent(token));
        }
        await expect(text.locator('figure')).toHaveCount(0);
        await save.click();
        await expect(notice).toHaveText('Saved.');
        expect(await state()).toBe('Saved');
        await open(page, 'demo:article:e2e-no-answer');
        await expect(title).toHaveValue('New title');
        await expect(text).toHaveText('An hour of writing');
    });

    test('is what was typed while a save was on its way, and Save pressed then sends that after it', async ({ page }) => {
        await stored(page, 'demo:article:e2e-typed-meanwhile');
        const { title, save, notice, state } = parts(page);
        const saves = sentBy(page);
        const answer = await held(page, '**/os/app/cms/save', (route) => route.continue());
        const titles = () => saves.map((save) => save.title);
        await title.fill('First');
        await save.click();
        await expect.poll(state).toBe(GOING);
        await title.fill('Second');
        await expect.poll(state).toBe(HELD);
        // What the page said of the save before goes, so that the next answer is seen.
        await notice.evaluate((el) => el.remove());
        await answer();
        await expect(notice).toHaveText('Saved.');
        await expect(title).toHaveValue('Second');
        expect(await state()).toBe(HELD);

        await save.click();
        await title.fill('Third');
        for (let times = 0; times < 2; times++) await page.keyboard.press('Control+s');
        await expect.poll(state).toBe(GOING);
        expect(titles()).toEqual(['First', 'Second']);
        await answer();
        await expect.poll(titles).toEqual(['First', 'Second', 'Third']);
        // Twice with nothing typed between is once, and does not send what is typed later.
        await save.click();
        await answer();
        await expect.poll(state).toBe('Saved');
        await expect(title).toHaveValue('Third');
        await title.fill('Fourth');
        expect(await state()).toBe(HELD);
        expect(titles()).toHaveLength(3);
        await save.click();
        await answer();
        await expect.poll(state).toBe('Saved');
        await open(page, 'demo:article:e2e-typed-meanwhile');
        await expect(title).toHaveValue('Fourth');
    });

    test('stays as it was typed where the record says the same, however that is written', async ({ page }) => {
        await stored(page, 'demo:article:e2e-same');
        const { text, state } = parts(page);
        const link = page.locator('.top__acts a');
        const description = page.locator('textarea[name="seo[description]"]');
        const saves = sentBy(page);
        await page.locator('.top__acts [data-act="props"]').click();
        await description.fill('One\nTwo');
        await write(page, '<div>One<br>a = b &amp;&nbsp;c <a href="https://example.test/?a=1&amp;b=2">there</a></div>');
        await text.click();
        await page.keyboard.press('Control+End');
        await page.keyboard.type('!'); // one key: the editor takes back what was typed within the same five seconds of the clock
        await expect(page.locator('input[name="body"]')).toHaveValue(/!/); // it tells of the key on the next frame, and no hand is faster
        await page.route('**/os/app/cms/save', async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, body: (await response.text()).replace('<span class="top__acts">', '$&<a class="ghost" href="/new-address">View</a>') });
        }, { times: 1 });
        await page.keyboard.press('Control+s');
        await expect.poll(state).toBe('Saved');
        expect(saves.map((save) => save['seo[description]']), 'its lines end as in a form that is posted').toEqual(['One\r\nTwo']);
        await expect(link).toHaveAttribute('href', '/new-address');

        // The same field is still there, and so is the way back in it.
        await page.keyboard.press('Control+z');
        await expect(text).not.toContainText('!');
        await expect(text).toContainText('a = b');
        expect(await state()).toBe(HELD);
        await page.keyboard.press('Control+s');
        await expect.poll(state).toBe('Saved');
        await expect(link).toHaveCount(0);
    });

    /** A key into the text and Ctrl+S in one task: no frame comes in between. */
    const typedAndSaved = (page: Page): Promise<string | undefined> => parts(page).text.evaluate((el) => {
        document.execCommand('insertText', false, '!');
        el.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true }));

        return document.querySelector<HTMLInputElement>('input[name="body"]')?.value;
    });

    test('takes the key along that was pressed right before Ctrl+S', async ({ page }) => {
        const ref = 'demo:article:e2e-last-key';
        await stored(page, ref);
        const { text, state } = parts(page);
        const saves = sentBy(page);
        await write(page, '<div>One</div>');
        await text.click();
        await page.keyboard.press('Control+End');
        expect(await typedAndSaved(page), 'the text has not told of the key yet').not.toContain('!');
        await expect.poll(state).toBe('Saved');
        expect(saves.map((save) => save.body)).toEqual([expect.stringContaining('One!')]);
        await open(page, ref);
        await expect(text).toContainText('One!');
    });

    test('is not saved by a Ctrl+S after which the picture turned out not to have arrived', async ({ page }) => {
        await stored(page, 'demo:article:e2e-key-and-refusal');
        const { text, state } = parts(page);
        const saves = sentBy(page);
        await write(page, '<div>One</div>');
        await text.click();
        // content-editor.js tells the form of a picture on its way into the text. All in one task: no frame comes in between.
        await text.evaluate((el) => {
            const tell = (by: number, failed: boolean): unknown => document.querySelector('form[data-editor]')?.dispatchEvent(new CustomEvent('cms:upload', { detail: { by, failed } }));
            tell(1, false);
            el.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true }));
            tell(-1, true);
        });
        await page.waitForTimeout(400);
        expect(saves).toHaveLength(0);
        expect(await state()).toBe(HELD);

        await page.keyboard.press('Control+s');
        await expect.poll(state).toBe('Saved');
        expect(saves).toHaveLength(1);
    });

    test('is sent from a tab that is left at once, and is drawn no more', async ({ page }) => {
        await stored(page, 'demo:article:e2e-left-tab');
        const { text, state } = parts(page);
        const saves = sentBy(page);
        await write(page, '<div>One</div>');
        await text.click();
        await page.evaluate(() => { window.requestAnimationFrame = () => 1; });
        await typedAndSaved(page);
        await expect.poll(state).toBe('Saved');
        expect(saves).toHaveLength(1);
    });

    test('gives way to what the record has made of it, with the caret where it was', async ({ page }) => {
        const ref = 'demo:article:e2e-in-place';
        await stored(page, ref);
        await expect(page).toHaveTitle('Old title');
        const { title, text, state } = parts(page);
        const canvas = page.locator('.canvas');
        const day = page.locator('input[name="starts_on"]');
        /** The demo's record takes the blank off a title. */
        const saving = async (words: string, place: () => Promise<void>): Promise<void> => {
            await title.fill(`${words} `);
            await place();
            await page.keyboard.press('Control+s');
            await expect(title).toHaveValue(words);
            expect(await state()).toBe('Saved');
        };
        await page.locator('.top__acts [data-act="props"]').click();
        await saving('In the title', () => title.evaluate((el: HTMLInputElement) => { el.setSelectionRange(3, 6, 'backward'); }));
        await expect(title).toBeFocused();
        expect(await title.evaluate((el: HTMLInputElement) => [el.selectionStart, el.selectionEnd, el.selectionDirection])).toEqual([3, 6, 'backward']);
        await expect(page).toHaveTitle('In the title');

        await write(page, `<div>One, three${'<br>and'.repeat(90)}</div>`);
        await saving('In the text', () => text.evaluate((el) => {
            el.focus();
            (el as HTMLElement & { editor: { setSelectedRange(range: [number, number]): void } }).editor.setSelectedRange([4, 4]);
        }));
        await page.keyboard.type(' two,');
        await expect(text).toContainText('One, two, three');
        expect(await state()).toBe(HELD);

        await saving('Far down, in no field', () => canvas.evaluate((el) => { el.scrollTop = 500; (document.activeElement as HTMLElement).blur(); }));
        expect(await canvas.evaluate((el) => el.scrollTop)).toBe(500);
        // A file dialog that was closed again keeps nothing where it is.
        const opens = page.waitForEvent('filechooser');
        await page.locator('.cover__pick').click();
        await opens;
        await page.locator('.cover__file').dispatchEvent('cancel');
        await saving('In a date', () => day.focus());
        await expect(day).toBeFocused();

        // Whose the description is said to be, where the fields stay and where they are put in anew.
        const description = page.locator('.seo__field', { has: page.locator('[name="seo[description]"]') });
        for (const [words, mine, name] of [['', 0, 'One'], ['Mine', 1, 'One'], ['Mine', 1, 'Two '], ['', 0, 'Two']] as const) {
            await title.fill(name);
            await description.locator('textarea').fill(words);
            await page.keyboard.press('Control+s');
            await expect(title).toHaveValue(name.trim());
            await expect(description.locator('.tag--mine')).toHaveCount(mine);
            await expect(description.locator('textarea')).toHaveValue(words);
            await expect.poll(state).toBe('Saved');
        }

        // A title is no markup: what differs in it only for the eye differs.
        await page.route('**/os/app/cms/save', async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, body: (await response.text()).replaceAll('&lt;b &gt;', '&lt;b&gt;') });
        }, { times: 1 });
        await title.fill('What <b > is for');
        await page.keyboard.press('Control+s');
        await expect(title).toHaveValue('What <b> is for');

        // In another field it would write into that one.
        await page.route('**/os/app/cms/save', async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, body: (await response.text()).replace('<main class="canvas">', '$&<input>') });
        }, { times: 1 });
        await saving('With one more field', () => title.focus());
        await expect(page.locator('.body :focus')).toHaveCount(0);

        await open(page, ref);
        await expect(text).toContainText('One, two, three');
    });

    test('is a picture picked while a save was on its way, whatever the record has made of the rest', async ({ page }) => {
        await stored(page, 'demo:article:e2e-picked-meanwhile');
        const { title, save, notice, state } = parts(page);
        const cover = page.locator('input[name="cover"]');
        const saves = sentBy(page);
        const answer = await held(page, '**/os/app/cms/save', (route) => route.continue());
        const arrive = await held(page, '**/os/app/cms/media', (route) =>
            route.fulfill({ status: 200, contentType: 'application/json', body: '{"assetId":"e2e-picture","url":"/e2e-picture.png"}' }));
        await title.fill('New title ');
        await save.click();
        await pick(page, 'image/png');
        await save.click();
        await notice.evaluate((el) => el.remove());
        await answer();
        await expect(notice).toHaveText('Saved.');
        expect(await state()).toBe(GOING);
        // Save has waited for both.
        await arrive();
        await answer();
        await expect.poll(state).toBe('Saved');
        expect(saves.map((save) => save.cover)).toEqual(['', 'e2e-picture']);
        await expect(title).toHaveValue('New title');
        await expect(cover).toHaveValue('e2e-picture');
    });

    for (const [where, ref, button] of [
        ['for the cover', 'demo:article:e2e-chosen-late', '.cover__pick'],
        ['into the text', 'demo:article:e2e-chosen-late-in-text', '[data-trix-action="attachFiles"]'],
    ]) {
        test(`is a picture ${where} whose file was still being chosen when a save was answered`, async ({ page }) => {
            await stored(page, ref);
            const { title, save, notice, state } = parts(page);
            const saves = sentBy(page);
            const answer = await held(page, '**/os/app/cms/save', (route) => route.continue());
            await page.route('**/os/app/cms/media', (route) =>
                route.fulfill({ status: 200, contentType: 'application/json', body: '{"assetId":"e2e-picture","url":"/e2e-picture.png"}' }));
            await page.locator('.top__acts [data-act="props"]').click();
            await title.fill('New title ');
            await save.click();
            const opens = page.waitForEvent('filechooser');
            await page.locator(button).click();
            const chooser = await opens;
            await notice.evaluate((el) => el.remove());
            await answer();
            await expect(notice).toHaveText('Saved.');
            await chooser.setFiles({ name: 'a.png', mimeType: 'image/png', buffer: Buffer.from('x') });
            await expect.poll(state).toBe(HELD);
            const before = page.locator('.body[data-before]');
            await page.locator('.body').evaluate((body: HTMLElement) => { body.dataset.before = ''; });
            await title.fill('Newer title ');
            await save.click();
            await answer();
            await expect.poll(state).toBe('Saved');
            expect(saves.map((sent) => `${sent.cover} ${sent.body}`.includes('e2e-picture'))).toEqual([false, true]);
            await expect(title).toHaveValue('Newer title');
            await expect(before, 'nothing is being chosen any more: the page shows what is stored').toHaveCount(0);
        });
    }

    for (const [where, put, inPlace] of [
        ['for the cover', (page: Page) => pick(page, 'image/png'), true],
        ['into the text', drop, false],
    ] as const) {
        test(`stays unsaved when Save was pressed over a picture ${where} that then did not arrive`, async ({ page }) => {
            await stored(page, `demo:article:e2e-picture-${where.replaceAll(' ', '-')}`);
            const { title, text, save, state } = parts(page);
            const alerts: string[] = [];
            const saves = sentBy(page);
            page.on('dialog', async (dialog) => { alerts.push(dialog.message()); await dialog.dismiss(); });
            const fail = await held(page, '**/os/app/cms/media', (route) =>
                route.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"No room."}' }));
            const upload = page.waitForRequest('**/os/app/cms/media');
            await put(page);
            await upload;
            await title.fill('New title');
            await expect.poll(state).toBe(HELD);
            await save.click();
            expect(await state(), 'it waits for the picture').toBe(GOING);
            await fail();
            await expect(page.locator('.cover__err')).toHaveText(inPlace ? 'No room.' : '');
            await expect.poll(() => alerts).toEqual(inPlace ? [] : ['No room.']);
            await expect.poll(state).toBe(HELD);
            await expect(text.locator('figure')).toHaveCount(0);
            expect(saves, 'without the picture it was not sent').toEqual([]);

            await save.click();
            await expect.poll(state, 'Save is held no longer').toBe('Saved');
            await expect(title).toHaveValue('New title');
        });
    }

    for (const [where, ref, put] of [
        ['for the cover', 'demo:article:e2e-arrives', (page: Page) => pick(page, 'image/png')],
        ['into the text', 'demo:article:e2e-arrives-in-text', drop],
        ['in a block', 'demo:page:e2e-arrives', async (page: Page) => {
            await page.locator('[data-block-add="image"]').click();
            await pick(page, 'image/png');
        }],
    ] as const) {
        test(`is saved with a picture ${where} that Save had to wait for`, async ({ page }) => {
            await open(page, ref);
            const { title, save, state } = parts(page);
            const saves = sentBy(page);
            const arrive = await held(page, '**/os/app/cms/media', (route) =>
                route.fulfill({ status: 200, contentType: 'application/json', body: '{"assetId":"e2e-picture","url":"/e2e-picture.png"}' }));
            await title.fill('With a picture');
            if (ref.startsWith('demo:article:')) await write(page, '<div>Text</div>');
            await put(page);
            await save.click();
            await expect.poll(state).toBe(GOING);
            await arrive();
            await expect.poll(state).toBe('Saved');
            expect(saves).toHaveLength(1);
            expect(where === 'for the cover' ? saves[0].cover : saves[0].body).toContain('e2e-picture');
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
        await expect.poll(state, 'on its way it is as much to lose as a word').toBe(GOING);
        expect(await browserAsks()).toBe(true);
        await page.clock.fastForward(120_000);
        await expect(page.locator('.cover__err')).toHaveText('The upload is taking too long. Try again.');
        await expect.poll(state).toBe('Saved');
        expect(await browserAsks()).toBe(false);

        // Nor is a text stored that is on its way, whatever becomes of a picture meanwhile.
        silent = false;
        const arrive = await held(page, '**/os/app/cms/save', (route) => route.continue());
        await title.fill('New title');
        expect(await state()).toBe(HELD);
        for (let times = 0; times < 2; times++) await save.click();
        await pick(page, 'image/png');
        await expect(page.locator('.cover__err')).toHaveText('No room.');
        expect(await state()).toBe(GOING);
        expect(await browserAsks()).toBe(true);
        await arrive();
        await expect.poll(state).toBe('Saved');
        await expect(title).toHaveValue('New title');
        expect(await browserAsks()).toBe(false);
    });

    test('is asked about by the window it stands in, until it is stored', async ({ page }) => {
        const windows = page.locator('#wm-layer .os-win');
        const question = page.locator('dialog.os-question');
        await page.goto('/os', { waitUntil: 'domcontentloaded' });
        // The apps are in Focus, wherever the OS opens. With the assistant off there is nothing else, and no tab.
        await expect(page.locator('.os-topbar')).toBeVisible({ timeout: 10_000 });
        const focus = page.locator('.os-modebtn[data-mode="focus"]');
        if (await focus.count() > 0) await focus.click();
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

test.describe('what was saved from another page since this one was opened', () => {
    test.beforeEach(({ page }) => signIn(page));

    async function savedFrom(other: Page, words: string): Promise<void> {
        await write(other, `<div>${words}</div>`);
        await Promise.all([other.waitForResponse('**/os/app/cms/save'), parts(other).save.click()]);
        await expect.poll(parts(other).state).toBe('Saved');
    }

    const asked = (page: Page) => ({
        there: parts(page).notice.locator('dd'),
        mine: parts(page).notice.getByRole('button', { name: 'Replace with mine' }),
    });
    const CHANGED = 'Not saved: the record has changed since you opened this page (Текст). What you typed is still here.';

    test('stays in the record until the author has seen it and puts theirs in its place', async ({ page, context }) => {
        const ref = 'demo:article:e2e-older-page';
        await stored(page, ref);
        const other = await context.newPage();
        await open(other, ref);
        await savedFrom(other, 'Theirs');

        const { title, text, save, notice, state } = parts(page);
        const { there, mine } = asked(page);
        await title.fill('My title');
        await write(page, '<div>Mine</div>');
        await save.click();
        await expect(notice).toContainText(CHANGED);
        await expect(there).toBeHidden();
        await notice.locator('summary').click();
        await expect(there).toBeVisible();
        await expect(there).toHaveText('Theirs');
        await expect(title).toHaveValue('My title');
        await expect(text).toHaveText('Mine');
        await expect.poll(state).toBe(HELD);

        // Save alone says the same again. And a yes is one to what the author was told of.
        await save.click();
        await expect(there).toBeHidden();
        await expect(there).toHaveText('Theirs');
        await savedFrom(other, 'Theirs, later');
        await mine.click();
        await expect(there).toHaveText('Theirs, later');
        await expect.poll(state).toBe(HELD);

        // Nor is it one to the next save, when its own is refused for another reason.
        await write(page, '');
        await mine.click();
        await expect(notice).toHaveText('Fill in the field “Текст”.');
        await write(page, '<div>Mine</div>');
        await save.click();
        await expect(there).toHaveText('Theirs, later');
        await expect.poll(state).toBe(HELD);

        // Pressed again for what was typed meanwhile, that goes too, though the button is gone by then.
        const answer = await held(page, '**/os/app/cms/save', (route) => route.continue());
        await mine.click();
        await title.fill('My title, longer');
        await mine.click();
        await expect.poll(state).toBe(GOING);
        await answer();
        await answer();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        await page.unroute('**/os/app/cms/save');

        // From then on it is this page the record was saved from last.
        await title.fill('My second title');
        await Promise.all([page.waitForResponse('**/os/app/cms/save'), save.click()]);
        await expect.poll(state).toBe('Saved');
        await open(page, ref);
        await expect(title).toHaveValue('My second title');
        await expect(text).toHaveText('Mine');
    });

    /**
     * The next save of `page` is stored, and before the record is looked at for the answer the `other` page has stored
     * its own too: what comes back is a page of the record as it is then, with the marks of what was stored from here.
     * One field it does not have, as where the metadata could not be read again. It waits for the function given back.
     */
    async function overtaken(page: Page, other: Page, ref: string, theirs: () => Promise<void>): Promise<() => Promise<void>> {
        await parts(page).notice.evaluate((el) => el.remove()); // what an earlier save said
        const release = await held(page, '**/os/app/cms/save', async (route) => {
            const own = / data-own="[^"]+"/.exec(await (await route.fetch()).text())![0];
            await open(other, ref);
            await theirs();
            await Promise.all([other.waitForResponse('**/os/app/cms/save'), parts(other).save.click()]);
            await expect.poll(parts(other).state).toBe('Saved');
            const now = await (await page.request.get(editorOf(ref))).text();
            await route.fulfill({
                contentType: 'text/html; charset=UTF-8',
                body: now.replace(/(name="_shown" value="[^"]*")/, `$1${own}`).replace(' name="seo[title]"', '').replace('</header>', '$&<p class="notice notice--ok">Saved.</p>'),
            });
        });

        return async () => {
            await release();
            await expect(parts(page).notice).toHaveText('Saved.');
            await page.unroute('**/os/app/cms/save');
        };
    }

    test('is news also when it came in between a save and its answer, and this page was typed on', async ({ page, context }) => {
        const ref = 'demo:article:e2e-overtaken';
        await stored(page, ref);
        const other = await context.newPage();
        const { title, text, save, notice, state } = parts(page);
        const answer = await overtaken(page, other, ref, () => write(other, '<div>Theirs</div>'));
        await write(page, '<div>Mine</div>');
        await save.click();
        await title.fill('My title');
        await answer();
        await expect.poll(state).toBe(HELD);
        await expect(text).toHaveText('Mine');

        await save.click();
        await expect(notice).toContainText(CHANGED);
        await expect(asked(page).there).toHaveText('Theirs');
        await expect(title).toHaveValue('My title');
        await expect(text).toHaveText('Mine');
        await expect.poll(state).toBe(HELD);
        await open(other, ref);
        await expect(parts(other).text).toHaveText('Theirs');
        await expect(parts(other).title).toHaveValue('Old title');
    });

    test('is on this page too when it is in a field that was left alone here', async ({ page, context }) => {
        const ref = 'demo:article:e2e-overtaken-day';
        await stored(page, ref);
        const other = await context.newPage();
        const { title, text, save, notice, state } = parts(page);
        const day = (at: Page) => at.locator('input[type="date"]').first();
        const choose = (at: Page, value: string) => day(at).evaluate((el: HTMLInputElement, chosen) => {
            el.value = chosen;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }, value);
        const [theirs, later] = (await day(page).inputValue()) === '2026-12-24' ? ['2026-12-22', '2026-12-23'] : ['2026-12-24', '2026-12-25'];
        const answer = await overtaken(page, other, ref, () => choose(other, theirs));
        await title.fill('My title');
        await save.click();
        await title.fill('My title, longer');
        await answer();
        await expect.poll(state).toBe(HELD);
        await expect(title).toHaveValue('My title, longer');
        await expect(day(page)).toHaveValue(theirs);
        await expect(page.locator('[name="seo[title]"]')).toHaveValue('');

        // Seen here, it may be changed as any other.
        await choose(page, later);
        await Promise.all([page.waitForResponse('**/os/app/cms/save'), save.click()]);
        await expect.poll(state).toBe('Saved');
        await expect(notice).toHaveText('Saved.');
        await open(page, ref);
        await expect(title).toHaveValue('My title, longer');
        await expect(text).toHaveText('Old text');
        await expect(day(page)).toHaveValue(later);
    });

    test('is gone over when the author said so while a picture was on its way', async ({ page, context }) => {
        const ref = 'demo:article:e2e-older-page-picture';
        await stored(page, ref);
        const other = await context.newPage();
        await open(other, ref);
        await savedFrom(other, 'Theirs');

        const { title, text, save, notice, state } = parts(page);
        await title.fill('My title');
        await save.click();
        await expect(notice).toContainText(CHANGED);
        const { mine } = asked(page);
        let came = '{"assetId":"","error":"No room."}';
        const arrive = await held(page, '**/os/app/cms/media', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: came }));
        await pick(page, 'image/png');
        await mine.click();
        await expect.poll(state).toBe(GOING);
        await arrive();
        await expect(page.locator('.cover__err')).toHaveText('No room.');
        await expect.poll(state).toBe(HELD);

        // That yes went with the picture. Save asks again.
        await Promise.all([page.waitForResponse('**/os/app/cms/save'), save.click()]);
        await expect(notice).toContainText(CHANGED);
        await expect.poll(state).toBe(HELD);
        came = '{"assetId":"e2e-picture","url":"/e2e-picture.png"}';
        await pick(page, 'image/png');
        await mine.click();
        await expect.poll(state).toBe(GOING);
        await arrive();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
        await open(page, ref);
        await expect(title).toHaveValue('My title');
        await expect(text).toHaveText('Old text');
    });

    test('is no question of a page, nor of an answer, that does not say what the text is based on', async ({ page }) => {
        const { title, save, notice, state } = parts(page);
        const says = 'input[name="_shown"]';
        await stored(page, 'demo:article:e2e-older-server');
        await page.route('**/os/app/cms/save', async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, body: (await response.text()).replace(/<input[^>]* name="_shown"[^>]*>/, '') });
        }, { times: 1 });
        const next = async (words: string): Promise<void> => {
            await title.fill(words);
            await Promise.all([page.waitForResponse('**/os/app/cms/save'), save.click()]);
            await expect.poll(state).toBe('Saved');
            await expect(notice).toHaveText('Saved.');
        };
        await next('Second title');
        await next('Third title');
        await page.locator(says).evaluate((el) => el.remove());
        await next('Fourth title');
        await expect(page.locator(says)).toHaveCount(0);
    });

    test('is saved over by nobody where the browser does not say which button was pressed, and what was typed goes', async ({ page }) => {
        await stored(page, 'demo:article:e2e-older-browser');
        const { title, notice, state } = parts(page);
        const submit = () => page.locator('form').evaluate((form: HTMLFormElement) => form.requestSubmit());
        const answer = await held(page, '**/os/app/cms/save', (route) => route.continue());
        await title.fill('My title');
        await submit();
        await title.fill('My title, longer');
        await submit();
        await expect.poll(state).toBe(GOING);
        await answer();
        await answer();
        await expect(notice).toHaveText('Saved.');
        await expect.poll(state).toBe('Saved');
    });

    test('is told of by the page alone too, before its script has come', async ({ page, context }) => {
        const ref = 'demo:article:e2e-older-page-no-script';
        await stored(page, ref);
        await page.route('**/js/content-shell.js*', (route) => route.abort());
        await open(page, ref);
        const other = await context.newPage();
        await open(other, ref);
        await savedFrom(other, 'Theirs');

        const { title, text, save, notice } = parts(page);
        const { there, mine } = asked(page);
        await title.fill('My title');
        await Promise.all([page.waitForNavigation(), save.click()]);
        await expect(notice).toContainText(CHANGED);
        await expect(there).toHaveText('Theirs');
        await Promise.all([page.waitForNavigation(), mine.click()]);
        await expect(notice).toHaveText('Saved.');
        await expect(title).toHaveValue('My title');
        await expect(text).toHaveText('Old text');
    });
});
