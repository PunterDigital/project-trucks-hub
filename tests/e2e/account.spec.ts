import { expect, logIn, test } from './fixtures';

// #7430: a new email address needs the current password. #7433: a new password can unlink apps.
test('a driver changes their password, then their email address', async ({
    page,
}) => {
    await logIn(page, 'cara-change@example.com');

    await page.goto('/settings/security');
    await page.getByLabel('Password', { exact: true }).fill('password');
    await page.locator('[data-test="confirm-password-button"]').click();
    await expect(page).toHaveURL(/\/settings\/security$/);
    await page.getByLabel('Current password').fill('password');
    await page
        .getByLabel('New password', { exact: true })
        .fill('a-new-password-123');
    await page.getByLabel('Confirm password').fill('a-new-password-123');
    await page.locator('[data-test="unlink-apps"]').check();
    await page.locator('[data-test="update-password-button"]').click();
    await expect(page.getByText('Password updated.')).toBeVisible();

    // Still signed in here.
    await page.goto('/settings/profile');
    const current = page.getByLabel('Current password');
    await expect(current).toHaveCount(0);
    await page.getByLabel('Email address').fill('cara-new@example.com');
    await current.fill('wrong');
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('The password is incorrect.')).toBeVisible();

    await current.fill('a-new-password-123');
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('Profile updated.')).toBeVisible();
    await expect(
        page.getByText('Your email address is unverified.'),
    ).toBeVisible();
    await expect(current).toHaveCount(0);
});

// #7443: a company never loses its owner without anyone noticing.
test('an owner hands the company over before deleting their account', async ({
    page,
}) => {
    await logIn(page, 'otto-handover@example.com');

    await page.goto('/settings/profile');
    const notice = page.locator('[data-test="hand-over-first"]');
    await expect(notice).toContainText('You own Handover Haulage');
    await expect(page.locator('[data-test="delete-user-button"]')).toHaveCount(
        0,
    );
    await notice.getByRole('link', { name: 'Handover Haulage' }).click();
    await expect(
        page.getByRole('heading', { name: 'Handover Haulage' }),
    ).toBeVisible();
});

test('a company with only its owner in it goes with the account', async ({
    page,
}) => {
    await logIn(page, 'olga-alone@example.com');

    await page.goto('/settings/profile');
    await page.locator('[data-test="delete-user-button"]').click();
    await expect(page.locator('[data-test="company-goes-too"]')).toHaveText(
        'Your company Solo Spedition is deleted too: you are its only member.',
    );
    await page
        .getByRole('dialog')
        .getByLabel('Password', { exact: true })
        .fill('password');
    await page.locator('[data-test="confirm-delete-user-button"]').click();
    await expect(page).toHaveURL(/\/$/);

    await page.goto('/companies?search=Solo');
    await expect(page.getByText('Solo Spedition')).toHaveCount(0);
});

// #7437: the next person at this computer can't read the last one's pages with Back.
test('after signing out, Back asks to sign in instead of showing the old page', async ({
    page,
}) => {
    await logIn(page, 'hal-history@example.com');
    await page.goto('/settings/appearance');
    // Inside the app, so the page data is in the browser's history.
    await page
        .getByRole('navigation', { name: 'Settings' })
        .getByRole('link', { name: 'Profile' })
        .click();
    await expect(page.getByLabel('Email address')).toHaveValue(
        'hal-history@example.com',
    );
    const stored = () =>
        page.evaluate(() => JSON.stringify(window.history.state));
    expect(await stored()).not.toContain('hal-history');

    await page.locator('[data-test="sidebar-menu-button"]').click();
    await page.locator('[data-test="logout-button"]').click();
    await expect(page).toHaveURL(/\/$/);

    await page.goBack();
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByText('hal-history@example.com')).toHaveCount(0);
});
