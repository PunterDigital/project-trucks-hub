import { expect, logIn, test } from './fixtures';

// #7458: the Steam profile link shows on a driver's page only after they switch it on.
test('a driver chooses whether their page links to their Steam profile', async ({
    page,
    browser,
}) => {
    const guest = await (await browser.newContext()).newPage();
    const link = guest.getByRole('link', { name: 'Steam profile' });
    const showsSteam = async () => {
        const response = await guest.goto('/drivers/steve-steam');
        await expect(
            guest.getByText('Steve Steam', { exact: true }).first(),
        ).toBeVisible();

        return (await response!.text()).includes('76561198000000042');
    };

    expect(await showsSteam()).toBe(false);
    await expect(link).toHaveCount(0);

    await logIn(page, 'steve@example.com');
    await page.goto('/settings/profile');
    const toggle = page.getByRole('checkbox', {
        name: 'Show my Steam profile',
    });
    await expect(toggle).not.toBeChecked();
    await toggle.check();
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('Profile updated.')).toBeVisible();

    expect(await showsSteam()).toBe(true);
    await expect(link).toHaveAttribute(
        'href',
        'https://steamcommunity.com/profiles/76561198000000042',
    );

    await page.reload();
    await expect(toggle).toBeChecked();
    await toggle.uncheck();
    await page.locator('[data-test="update-profile-button"]').click();
    await expect(page.getByText('Profile updated.')).toBeVisible();

    expect(await showsSteam()).toBe(false);
    await expect(link).toHaveCount(0);
    await guest.context().close();
});

test('the switch is only there with a Steam account linked', async ({
    page,
}) => {
    await logIn(page, 'erin@example.com');
    await page.goto('/settings/profile');
    await expect(page.locator('[data-test="show-on-map"]')).toBeVisible();
    await expect(page.locator('[data-test="show-steam-profile"]')).toHaveCount(
        0,
    );
});
