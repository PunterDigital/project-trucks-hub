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
