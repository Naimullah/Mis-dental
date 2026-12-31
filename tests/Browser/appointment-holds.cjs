const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(
    process.env.PLAYWRIGHT_CORE_PATH || 'playwright-core',
);

const data = JSON.parse(fs.readFileSync(0, 'utf8'));

async function signIn(browser, email) {
    const page = await browser.newPage({
        baseURL: data.origin,
        timezoneId: 'UTC',
    });
    page.setDefaultTimeout(10000);
    await page.route('**/*', (route) =>
        new URL(route.request().url()).origin === data.origin
            ? route.continue()
            : route.abort(),
    );
    page.on('response', (res) => {
        if (res.status() >= 400 && res.status() !== 403) {
            console.error(res.status(), new URL(res.url()).pathname);
        }
    });
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(data.password);
    await page.locator('[data-test="login-button"]').click();
    await page.waitForURL((url) => url.pathname !== '/login');
    await page.goto(data.path);
    return page;
}

async function run(browser) {
    const page = await signIn(browser, data.email);
    const main = page.locator('main.module-index');
    const dialog = page.getByRole('dialog');
    const button = (name) => main.getByRole('button', { name, exact: true });
    const select = (name, id) =>
        dialog.locator('[name="' + name + '"]').selectOption(String(id));

    async function act(name, conflict = false) {
        await button(name).click();
        if (name === 'New hold') {
            await select('patient_id', data.patient);
            await select('dentist_id', data.dentist);
            await select('room_id', data.room);
            await dialog
                .locator('[name="starts_at_local"]')
                .fill(data.day + 'T08:00');
        } else if (name === 'Convert to appointment') {
            await select('clinic_service_id', data.service);
        }
        await dialog.locator('button[type="submit"]').click();
        if (conflict) {
            await dialog
                .getByRole('alert')
                .getByText('This time is not free for the dentist.')
                .waitFor();
            await dialog.getByRole('button', { name: 'Cancel' }).click();
        }
        await dialog.waitFor({ state: 'detached' });
    }

    await act('New hold');
    await page.reload();
    await button('Convert to appointment').waitFor();
    assert.equal((await page.content()).includes('hold_token'), false);
    const otherSession = await signIn(browser, data.email);
    await otherSession.getByRole('button', { name: 'Release hold' }).waitFor();
    assert.equal(
        await otherSession
            .getByRole('button', { name: 'Convert to appointment' })
            .count(),
        0,
    );
    await otherSession.close();
    await act('New hold', true);
    await act('Release hold');
    await act('Archive');
    await main.locator('[name="status"]').selectOption('archived');
    await button('Apply').click();
    await act('Restore');
    await page.goto(data.path);
    await act('New hold');
    await act('Convert to appointment');
    await main
        .getByText('Converted', { exact: true })
        .filter({ visible: true })
        .waitFor();
    await act('New hold', true);

    for (const [locale, label] of [
        ['fa-AF', 'دری'],
        ['ps-AF', 'پښتو'],
    ]) {
        await page
            .locator('[data-slot="select-trigger"][aria-label]:visible')
            .first()
            .click();
        await page.getByRole('option', { name: label }).click();
        await page
            .locator(
                'html[lang="' +
                    locale +
                    '"][dir="rtl"] main.module-index[dir="rtl"]',
            )
            .waitFor();
        assert.equal(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth,
            ),
            true,
        );
    }
    const denied = await signIn(browser, data.denied);
    await denied.getByText('You do not have access to this page.').waitFor();
    assert.equal((await denied.content()).includes('PT-000001'), false);
}

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.CHROME_PATH,
    });
    try {
        await run(browser);
    } finally {
        await browser.close();
    }
})().catch((error) => {
    console.error(error.message.replaceAll(data.password, '[redacted]'));
    process.exitCode = 1;
});
