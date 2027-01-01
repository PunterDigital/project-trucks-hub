import type { Page } from '@playwright/test';
import { expect, logIn, test } from './fixtures';
import { logInWithTotp } from './totp';

// The script policy (#7437) only reports for now. The fixture fails every spec on a script it
// would have refused; this one opens the main pages and proves that such a script is noticed.
const HEADER = 'content-security-policy-report-only';

async function open(page: Page, path: string): Promise<string> {
    const response = await page.goto(path);
    expect(response!.status(), path).toBe(200);
    const policy = response!.headers()[HEADER];
    expect(policy, path).toContain("script-src 'self'");
    await page.waitForLoadState('networkidle');

    return policy;
}

test('public pages run only scripts the policy allows', async ({ page }) => {
    test.setTimeout(90_000);
    for (const path of [
        '/',
        '/leaderboards',
        '/map',
        '/download',
        '/drivers',
        '/drivers/olga',
        '/companies',
        '/companies/nordic-haulage',
        '/events',
        '/blog',
        '/blog/welcome',
        '/guides',
        '/guides/ets2-telemetry-plugin',
        '/privacy',
        '/terms',
        '/login',
        '/register',
        '/forgot-password',
    ]) {
        const policy = await open(page, path);
        expect(policy, path).toMatch(
            /^script-src 'self' 'nonce-[A-Za-z0-9]{40}'$/,
        );
    }
});

test('signed-in pages run only scripts the policy allows', async ({ page }) => {
    test.setTimeout(90_000);
    await logIn(page, 'olga@example.com');
    for (const path of [
        '/',
        '/dashboard',
        '/link',
        '/companies/nordic-haulage/edit',
        '/companies/nordic-haulage/news/create',
        '/companies/nordic-haulage/events/create',
        '/settings/profile',
        '/settings/connections',
        '/settings/devices',
        '/settings/notifications',
        '/settings/privacy',
        '/settings/appearance',
        '/settings/security',
    ]) {
        await open(page, path);
    }
});

test('admin pages run only scripts their own policy allows', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await logInWithTotp(
        page,
        'sam@example.com',
        'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
    );
    for (const path of [
        '/admin',
        '/admin/users',
        '/admin/companies',
        '/admin/jobs',
        '/admin/reports',
        '/admin/posts',
        '/admin/posts/create',
        '/admin/audit-log',
        '/admin/data-usage',
        '/admin/database',
        '/admin/queue',
        '/admin/scheduler',
        '/admin/storage',
    ]) {
        await open(page, path);
    }
});

test('the policy reports an inline script without the code, and blocks nothing yet', async ({
    page,
    consoleErrors,
}) => {
    await open(page, '/');
    const ran = await page.evaluate(() => {
        const script = document.createElement('script');
        script.textContent = 'document.documentElement.dataset.ran = "yes"';
        document.head.append(script);

        return document.documentElement.dataset.ran;
    });
    expect(ran).toBe('yes');

    await expect.poll(() => consoleErrors.length).toBe(1);
    expect(consoleErrors.splice(0)[0]).toContain(
        'Script policy: script-src-elem inline',
    );
});
