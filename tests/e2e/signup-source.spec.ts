import type { BrowserContext, Page } from '@playwright/test';
import { expect, test } from './fixtures';
import { logInWithTotp } from './totp';

// #8704: the label of a link we post (`?from=test_01`) goes along in the page's own links and
// the sign-up form, and nowhere else. Steam's part is covered by SignupSourceTest (Steam is off
// here).
const SAM_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const QUESTION = 'How did you hear about us? (optional)';

/** What the browser keeps: the names, as Inertia's own history key is random. No value may hold a label. */
async function kept(context: BrowserContext, page: Page) {
    const values = await page.evaluate(() =>
        JSON.stringify([
            Object.entries(localStorage),
            Object.entries(sessionStorage),
        ]),
    );
    expect(values).not.toContain('test_01');

    return {
        cookies: (await context.cookies()).map((c) => c.name).sort(),
        storage: await page.evaluate(() => [
            Object.keys(localStorage),
            Object.keys(sessionStorage),
        ]),
    };
}

async function fillSignUp(page: Page, username: string): Promise<void> {
    await page.getByLabel('Username').fill(username);
    await page.getByLabel('Email address').fill(`${username}@example.com`);
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.getByLabel('Confirm password').fill('password');
}

test('a label goes from the home page to the account, and staff see it', async ({
    page,
    context,
    browser,
}) => {
    test.setTimeout(90_000);
    const plain = await browser.newContext();
    const plainPage = await plain.newPage();
    for (const path of ['/', '/download', '/register']) {
        await plainPage.goto(path);
    }
    const withoutLabel = await kept(plain, plainPage);
    await plain.close();

    await page.goto('/?from=test_01');
    // Every link to the three pages carries it, in the menu too.
    const plainLinks = await page.$$eval('a[href]', (links) =>
        links
            .map((a) => new URL((a as HTMLAnchorElement).href))
            .filter(
                (u) =>
                    u.origin === location.origin &&
                    ['/', '/download', '/register'].includes(u.pathname) &&
                    u.searchParams.get('from') !== 'test_01',
            )
            .map(String),
    );
    expect(plainLinks).toEqual([]);

    await page.locator('a[href*="/download?from=test_01"]').first().click();
    await expect(page).toHaveURL(/\/download\?from=test_01$/);
    await page.goto('/register?from=test_01');
    expect(await kept(context, page)).toEqual(withoutLabel);

    // The label is still there after an error.
    await page.getByLabel('Name', { exact: true }).fill('Testy Link');
    await fillSignUp(page, 'testy-link');
    await page.getByLabel('Confirm password').fill('something else');
    await page.locator('[data-test="register-user-button"]').click();
    await expect(page.getByText(/password.*match/i).first()).toBeVisible();
    await expect(page).toHaveURL(/\/register\?from=test_01$/);
    await expect(page.locator('input[name="from"]')).toHaveValue('test_01');

    await fillSignUp(page, 'testy-link');
    await page.locator('[data-test="register-user-button"]').click();
    await expect(page.getByRole('heading', { name: QUESTION })).toBeVisible();
    await page.getByLabel('AI assistant').check();
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page).toHaveURL(/\/(dashboard|email\/verify|verify-email)$/);

    const staff = await browser.newPage();
    await logInWithTotp(staff, 'sam@example.com', SAM_SECRET);
    await staff.goto('/admin/sign-ups');
    await expect(
        staff.getByRole('heading', { name: 'Sign-ups' }),
    ).toBeVisible();
    const row = staff.locator('.fi-ta-row').filter({ hasText: 'Testy Link' });
    await expect(async () => {
        await staff.mouse.wheel(0, 3000);
        await expect(row).toBeVisible({ timeout: 1000 });
    }).toPass();
    await expect(row).toContainText('test_01');
    await expect(row).toContainText('AI assistant');
    for (const group of ['All accounts', 'Suspected bots', 'Real drivers']) {
        await expect(staff.getByRole('heading', { name: group })).toHaveCount(
            1,
        );
    }
    await staff.close();
});

test('signing up without a label works, and so does Skip', async ({ page }) => {
    await page.goto('/register?from=made_up');
    await expect(page.locator('input[name="from"]')).toHaveCount(0);
    await page.getByLabel('Name', { exact: true }).fill('Plain Pat');
    await fillSignUp(page, 'plain-pat');
    await page.locator('[data-test="register-user-button"]').click();

    await expect(page.getByRole('heading', { name: QUESTION })).toBeVisible();
    await page.getByRole('button', { name: 'Skip' }).click();
    await expect(page).toHaveURL(/\/(dashboard|email\/verify|verify-email)$/);
});
