import { expect, logIn, test } from './fixtures';

// A message from the server ("Saved", "Confirm it's you") is shown once, whatever page it
// arrives on (#8904). Each layout has its own toaster: `app.ts` loads the layouts itself, so the
// toaster is always there before the message.
const toasts = '[data-sonner-toast]';

test('a message that comes with the first page after logging in is shown', async ({
    page,
}) => {
    // Nothing in the app redirects to a message straight from the login form without Steam, so
    // the answer to the form (the dashboard, after the redirect) gets one here.
    await page.route('**/login', async (route) => {
        if (route.request().method() !== 'POST') {
            return route.fallback();
        }

        const response = await route.fetch();
        const body = await response.json();
        await route.fulfill({
            response,
            json: {
                ...body,
                flash: { toast: { type: 'info', message: 'Just logged in' } },
            },
        });
    });

    await logIn(page, 'steve@example.com');
    await expect(page.locator(toasts)).toHaveText(['Just logged in']);
});

test('a message that waits for a full page load is shown once', async ({
    page,
}) => {
    await logIn(page, 'steve@example.com');

    // Saves the profile without following the redirect: the message waits in the session.
    const cookies = await page.context().cookies();
    const token = cookies.find((cookie) => cookie.name === 'XSRF-TOKEN');
    const saved = await page.request.patch('/settings/profile', {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(token!.value) },
        form: {
            name: 'Steve Steam',
            username: 'steve-steam',
            email: 'steve@example.com',
        },
        maxRedirects: 0,
    });
    expect(saved.status()).toBe(302);
    expect(saved.headers().location).toContain('/settings/profile');

    await page.goto('/settings/profile');
    await expect(page.locator(toasts)).toHaveText(['Profile updated.']);

    await page.reload();
    await expect(page.getByLabel('Email address')).toBeVisible();
    await expect(page.locator(toasts)).toHaveCount(0);
});

test('the confirm page says why it asks', async ({ page }) => {
    await logIn(page, 'steve@example.com');
    await page.goto('/settings/profile');
    await page.getByLabel('Email address').fill('steve-new@example.com');
    await page.getByRole('button', { name: 'Save' }).click();

    await expect(page).toHaveURL(/\/user\/confirm-password$/);
    await expect(page.locator(toasts)).toHaveText([
        'Confirm it’s you, then change your email address again.',
    ]);
});
