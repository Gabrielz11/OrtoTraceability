import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { loadEnv } from 'vite';

const fixture = () => JSON.parse(readFileSync('tests/Browser/.tmp/fixture.json', 'utf8'));

// O build é feito antes do teste, com ou sem a chave. Lê a variável como o Vite lê no build:
// a do processo tem prioridade sobre a do .env.
const hasKey = Boolean(loadEnv('production', process.cwd(), 'VITE_').VITE_REVERB_APP_KEY);

function collectErrors(page) {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    return errors;
}

test(`kiosk lista os materiais ${hasKey ? 'com' : 'sem'} a chave do Reverb`, async ({ page }) => {
    const { kioskUrl, materials } = fixture();
    const errors = collectErrors(page);

    await page.goto(kioskUrl);

    expect(materials.length).toBeGreaterThan(0);

    for (const name of materials) {
        await expect(page.locator('tbody').getByText(name)).toBeVisible();
    }

    expect(await page.evaluate(() => Boolean(window.Echo))).toBe(hasKey);
    expect(errors).toEqual([]);
});

test('layout principal inicia o Alpine e troca de aba', async ({ page }) => {
    const { surgeryId } = fixture();
    const errors = collectErrors(page);

    await page.goto('/login');
    await page.locator('#email').fill('admin@demo.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type="submit"]').last().click();
    await expect(page).toHaveURL(/127\.0\.0\.1:8099\/?$/);

    await page.goto(`/surgeries/${surgeryId}`);
    await page.getByRole('button', { name: /Autoriza/ }).first().click();
    await expect(page.getByText(/guia/i).first()).toBeVisible();
    expect(errors).toEqual([]);
});
