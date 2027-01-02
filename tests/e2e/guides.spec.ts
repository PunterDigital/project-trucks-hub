import { expect, test } from './fixtures';

// Help guides (#5151): reachable from the sidebar footer, each with the short answer, the
// steps, an FAQ that matches its FAQPage data, and links to the download page and sign-up.
test('a guest finds a guide from the footer and reads it', async ({ page }) => {
    await page.goto('/');
    await page
        .locator('[data-test="legal-links"]')
        .getByRole('link', { name: 'Guides' })
        .click();
    await expect(page).toHaveURL(/\/guides$/);

    const list = page.locator('[data-test="guide-list"]');
    await expect(list.getByRole('link')).toHaveCount(7);
    await list
        .getByRole('link', { name: /How to start or join a virtual trucking/ })
        .click();
    await expect(page).toHaveURL(/\/guides\/start-or-join-a-vtc$/);

    await expect(
        page.getByRole('heading', {
            level: 1,
            name: /start or join a virtual/,
        }),
    ).toBeVisible();
    await expect(page.locator('[data-test="guide-answer"]')).toContainText(
        'New company',
    );
    await expect(page.locator('[data-test="guide-body"]')).toContainText(
        'Send application',
    );

    // The FAQ on the page is the one in the structured data. Blade prints that on a full
    // load (what a crawler gets), so read the server's HTML: an Inertia visit keeps the head.
    const faq = page.locator('[data-test="guide-faq"] h3');
    const html = await (await page.request.get(page.url())).text();
    const blocks = [
        ...html.matchAll(
            /<script type="application\/ld\+json">(.*?)<\/script>/gs,
        ),
    ];
    const data = JSON.parse(blocks[1][1]);
    expect(data['@type']).toBe('FAQPage');
    expect(await faq.allTextContents()).toEqual(
        data.mainEntity.map((q: { name: string }) => q.name),
    );

    const cta = page.locator('[data-test="guide-cta"]');
    await expect(
        cta.getByRole('link', { name: 'Create an account' }),
    ).toHaveAttribute('href', /\/register$/);
    await cta.getByRole('link', { name: 'Get ProjectTrucks' }).click();
    await expect(page).toHaveURL(/\/download$/);
});

test('links inside a guide lead to other guides and the Hub pages', async ({
    page,
}) => {
    await page.goto('/guides/ets2-leaderboards');
    await page
        .locator('[data-test="guide-body"]')
        .getByRole('link', { name: 'Leaderboards' })
        .click();
    await expect(page).toHaveURL(/\/leaderboards$/);

    await page.goto('/guides/ets2-leaderboards');
    await page
        .getByRole('navigation', { name: 'More guides' })
        .getByRole('link', { name: /telemetry plugin/ })
        .click();
    await expect(page).toHaveURL(/\/guides\/ets2-telemetry-plugin$/);
    await expect(page.locator('[data-test="guide-body"]')).toContainText(
        'scs-telemetry.dll',
    );
});

test('the VTC rules guide: jump to the template, copy it, and read it on a phone', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.setViewportSize({ width: 360, height: 740 });
    await page.goto('/guides/vtc-rules');

    await page.getByRole('link', { name: 'Copy the 10 rules' }).click();
    await expect(page).toHaveURL(/#the-template$/);
    await expect(
        page.getByRole('heading', { name: 'The template' }),
    ).toBeInViewport();

    const button = page.locator('[data-test="guide-copy"]');
    await button.click();
    await expect(button).toHaveText('Copied');
    const copied = await page.evaluate(() => navigator.clipboard.readText());
    expect(copied.replaceAll('\r', '')).toContain(
        'Last changed: [date]\n\n1. Be decent in chat',
    );

    // Every picture loads, and nothing is wider than the phone.
    const pictures = page.locator('[data-test="guide-body"] figure img');
    await expect(pictures).toHaveCount(4);
    for (const picture of await pictures.all()) {
        await picture.scrollIntoViewIfNeeded();
        await expect
            .poll(() =>
                picture.evaluate((i: HTMLImageElement) => i.naturalWidth),
            )
            .toBe(2400);
    }
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth - window.innerWidth,
        ),
    ).toBeLessThanOrEqual(0);
});

test('an unknown guide is a 404', async ({ page }) => {
    const response = await page.request.get('/guides/no-such-guide');
    expect(response.status()).toBe(404);
});
