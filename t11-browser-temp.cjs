const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(
    path.join(
        process.env.TEMP,
        'codex-t11-review/node_modules/playwright-core',
    ),
);
const baseURL = 'http://127.0.0.1:38712';
const fields = [
    'preferred_calendar_code',
    'preferred_numbering_system_code',
    'preferred_time_zone',
];
const password = 'Temporary-T11-Test!';
const profile = '/settings/profile';
const button = '[data-test="update-profile-button"]';

(async () => {
    const browser = await chromium.launch({
        executablePath:
            'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        headless: true,
    });
    const context = await browser.newContext({
        baseURL,
        viewport: { width: 1440, height: 900 },
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const select = (field) => page.locator('#' + field);
    async function values(expected) {
        await select(fields[0]).waitFor();
        assert.deepEqual(
            await Promise.all(
                fields.map((field) => select(field).inputValue()),
            ),
            expected,
        );
    }
    async function post(url, data) {
        const cookie = (await context.cookies()).find(
            (cookie) => cookie.name === 'XSRF-TOKEN',
        );
        return page.request.post(url, {
            form: data,
            headers: {
                'X-XSRF-TOKEN': decodeURIComponent(cookie.value),
                Referer: page.url(),
            },
            maxRedirects: 0,
        });
    }
    async function login(username) {
        await page.goto('/login');
        await page.locator('[name=email]').fill(username);
        await page.locator('[name=password]').fill(password);
        await Promise.all([
            page.waitForURL((url) => !url.pathname.endsWith('/login')),
            page.locator('[data-test=login-button]').click(),
        ]);
        await page.goto(profile);
    }
    async function save(valuesToSave, inject) {
        for (const [index, field] of fields.entries())
            await select(field).selectOption(valuesToSave[index]);
        const profileRequest = /\/settings\/profile(?:\?.*)?$/;
        if (inject)
            await page.route(profileRequest, async (route) => {
                const request = route.request();
                if (!['POST', 'PATCH'].includes(request.method()))
                    return route.fallback();
                const data = Object.fromEntries(
                    await page
                        .locator(button)
                        .evaluate((button) => [...new FormData(button.form)]),
                );
                await route.continue({
                    headers: {
                        ...request.headers(),
                        'content-type': 'application/x-www-form-urlencoded',
                    },
                    postData: new URLSearchParams({
                        ...data,
                        ...inject,
                    }).toString(),
                });
            });
        const response = page.waitForResponse(
            (response) =>
                ['POST', 'PATCH'].includes(response.request().method()) &&
                profileRequest.test(response.url()),
        );
        await page.locator(button).click();
        assert.ok([302, 303].includes((await response).status()));
        await page.waitForFunction(
            (selector) => !document.querySelector(selector)?.disabled,
            button,
        );
        if (inject) await page.unroute(profileRequest);
    }
    try {
        await page.goto(profile);
        assert.ok(page.url().endsWith('/login'));
        const guest = await post(profile, {
            _method: 'PATCH',
            preferred_calendar_code: 'persian',
        });
        assert.match(guest.headers().location, /\/login$/);
        await login('t11-tester');
        await save(['', '', '']);
        await page.reload();
        await values(['', '', '']);
        const choices = [
            ['en', 'ltr', ['persian', 'arabext', 'Asia/Kabul']],
            ['fa-AF', 'rtl', ['gregory', 'latn', 'UTC']],
            ['ps-AF', 'rtl', ['persian', 'arabext', 'Asia/Kabul']],
        ];
        let current = ['', '', ''];
        for (const [locale, direction, next] of choices) {
            const catalog =
                locale === 'en' ? {} : require('./lang/' + locale + '.json');
            assert.ok(
                [302, 303].includes(
                    (await post('/locale', { locale })).status(),
                ),
            );
            await page.reload();
            await values(current);
            assert.equal(
                await page.locator('html').getAttribute('dir'),
                direction,
            );
            assert.equal(
                await page.locator('html').getAttribute('lang'),
                locale,
            );
            assert.equal(
                await page
                    .getByRole('heading', {
                        name: catalog.Profile ?? 'Profile',
                        exact: true,
                    })
                    .textContent(),
                catalog.Profile ?? 'Profile',
            );
            const previewBefore = await page
                .locator('p:has(bdi)')
                .textContent();
            for (const [index, field] of fields.entries()) {
                const label = [
                    'Preferred calendar',
                    'Preferred digits',
                    'Preferred time zone',
                ][index];
                assert.equal(
                    await page
                        .locator('label[for=' + field + ']')
                        .textContent(),
                    catalog[label] ?? label,
                );
                assert.equal(
                    await select(field)
                        .locator('option[value=""]')
                        .textContent(),
                    catalog['Use default'] ?? 'Use default',
                );
                assert.ok((await select(field).locator('option').count()) > 5);
            }
            for (const width of [1440, 375]) {
                await page.setViewportSize({ width, height: 900 });
                assert.ok(
                    await page.evaluate(
                        () =>
                            document.documentElement.scrollWidth <= innerWidth,
                    ),
                );
                for (const field of fields) {
                    await select(field).scrollIntoViewIfNeeded();
                    const box = await select(field).boundingBox();
                    assert.ok(
                        box && box.x >= -1 && box.x + box.width <= width + 1,
                        field + ' fits ' + width,
                    );
                }
                await page.screenshot({
                    path: path.join(
                        process.env.TEMP,
                        'codex-t11-review',
                        locale + '-' + width + '.png',
                    ),
                });
            }
            await save(next);
            assert.notEqual(
                await page.locator('p:has(bdi)').textContent(),
                previewBefore,
            );
            await page.reload();
            await values(next);
            current = next;
            await save(
                next,
                Object.fromEntries(
                    fields.map((field) => [field, 'unsupported-test-value']),
                ),
            );
            for (const label of [
                'Preferred calendar',
                'Preferred digits',
                'Preferred time zone',
            ]) {
                const template =
                    catalog['Choose a supported value for :attribute.'] ??
                    'Choose a supported value for :attribute.';
                await page
                    .getByText(
                        template.replace(':attribute', catalog[label] ?? label),
                        { exact: true },
                    )
                    .waitFor();
            }
            await page.reload();
            await values(current);
            console.log(
                locale +
                    ': labels/options, saved/reloaded, invalid rejected, desktop/mobile bounds passed',
            );
        }
        assert.ok([302, 303].includes((await post('/logout', {})).status()));
        await page.goto(profile);
        assert.ok(page.url().endsWith('/login'));
        await login('t11-tester');
        await values(current);
        await save(current, {
            id: 2,
            user_id: 2,
            preferred_calendar_code: 'gregory',
        });
        await page.reload();
        await values(['gregory', current[1], current[2]]);
        await save(['', '', '']);
        await page.reload();
        await values(['', '', '']);
        assert.ok([302, 303].includes((await post('/logout', {})).status()));
        await login('t11-other');
        await values(['gregory', '', 'UTC']);
        assert.deepEqual(errors, []);
        console.log(
            'Guest denial, logout/login persistence, nullable clearing, cross-account isolation and no page errors passed',
        );
    } finally {
        await browser.close();
    }
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
