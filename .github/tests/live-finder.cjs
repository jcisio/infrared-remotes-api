const assert = require('node:assert/strict');
const test = require('node:test');
const {chromium} = require('playwright');

const site = process.env.FINDER_URL ?? 'https://ir-live.jcisio.com/';

test('live finder suggests partial brands and models and opens a profile', async t => {
    const browser = await chromium.launch({channel: 'chrome'});
    t.after(() => browser.close());
    const page = await browser.newPage();
    page.setDefaultTimeout(15000);

    try {
        await page.goto(site, {waitUntil: 'domcontentloaded'});
    } catch (error) {
        const requests = await page.requests().catch(() => []);
        t.diagnostic(JSON.stringify({
            chrome: browser.version(),
            page: page.url(),
            requests: requests.map(request => ({
                url: request.url(),
                type: request.resourceType(),
                status: request.existingResponse()?.status() ?? null,
                failure: request.failure()?.errorText ?? null,
                timing: request.timing(),
            })),
        }));
        throw error;
    }
    const brand = page.getByRole('combobox', {name: 'Brand', exact: true});
    const model = page.getByRole('combobox', {name: 'Model', exact: true});

    await brand.fill('sung');
    await page.getByRole('listbox', {name: 'Brand suggestions'})
        .getByRole('option', {name: 'Samsung', exact: true}).click();
    assert.equal(await brand.inputValue(), 'Samsung');

    await model.fill('H750');
    await page.getByRole('listbox', {name: 'Model suggestions'})
        .getByRole('option', {name: /^HW-H7500 Samsung/}).click();
    const profile = page.getByRole('dialog', {name: 'HW-H7500', exact: true});
    await profile.getByText('Amplifier (19)', {exact: true}).waitFor();
    await profile.getByText(/^Archived commands \([1-9][0-9]*\)$/).waitFor();

    const search = await page.request.get(new URL('/v1/devices?brand=sung&model=H750', site).href);
    assert.ok(search.ok(), `Combined substring search returned HTTP ${search.status()}`);
    const {devices} = await search.json();
    assert.ok(devices.some(({id, brand, model}) => id === 265203 && brand === 'Samsung' && model === 'HW-H7500'));
});
