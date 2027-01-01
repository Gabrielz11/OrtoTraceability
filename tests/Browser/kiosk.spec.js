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

test('guia com item do catálogo, revisão e fatura com duas linhas', async ({ page }) => {
    const { blankSurgeryId } = fixture();
    const errors = collectErrors(page);

    await page.goto('/login');
    await page.locator('#email').fill('admin@demo.com');
    await page.locator('#password').fill('password');
    await page.locator('button[type="submit"]').last().click();
    await expect(page).toHaveURL(/127\.0\.0\.1:8099\/?$/);

    await page.goto(`/surgeries/${blankSurgeryId}/authorization/create`);
    await page.locator('input[name="plano_saude"]').fill('Operadora Demo');
    await page.locator('select[name="status"]').selectOption('recebida');
    await page.getByRole('button', { name: 'Salvar Autorização' }).click();

    await page.goto(`/surgeries/${blankSurgeryId}?tab=authorization`);
    await page.locator('select[name="product_template_id"]:visible').selectOption({ index: 1 });
    await page.getByRole('button', { name: 'Adicionar item' }).click();
    await page.locator('select[name="completeness_status"]:visible').selectOption('complete');
    await page.getByRole('button', { name: 'Confirmar guia' }).click();
    await expect(page.getByText('Autorização confirmada.')).toBeVisible();

    // O formulário de revisão chega preenchido com o item da vigente.
    await page.locator('summary', { hasText: 'Criar revisão' }).click();
    await expect(page.locator('select[name="items[0][product_template_id]"]')).not.toHaveValue('');
    await page.locator('input[name="items[0][quantidade_autorizada]"]').fill('7');
    await page.locator('form:has(input[name="items[0][uom]"]) select[name="completeness_status"]').selectOption('complete');
    await page.locator('form:has(input[name="items[0][uom]"]) input[name="revision_reason"]').fill('Complemento');
    await page.getByRole('button', { name: 'Criar revisão' }).click();
    await expect(page.getByText(/Revisão 2 · Confirmada/)).toBeVisible();

    await page.goto(`/surgeries/${blankSurgeryId}?tab=evidence`);
    await page.locator('input[name="document_ref"]').fill('FAT-TELA-1');
    await page.getByRole('button', { name: /Adicionar linha/ }).click();
    for (const i of [0, 1]) {
        await page.locator(`select[name="lines[${i}][product_template_id]"]`).selectOption({ index: i + 1 });
        await page.locator(`input[name="lines[${i}][business_line_key]"]`).fill(`L${i}`);
        await page.locator(`input[name="lines[${i}][unit_price]"]`).fill('350.00');
    }
    await page.getByRole('button', { name: 'Registrar cobrança' }).click();
    await expect(page.getByText('Observação de cobrança registrada')).toBeVisible();

    await page.getByRole('link', { name: 'Corrigir fatura' }).click();
    await expect(page.locator('input[name="lines[1][business_line_key]"]')).toHaveValue('L1');
    await expect(page.locator('select[name="lines[1][product_template_id]"]')).not.toHaveValue('');
    expect(errors).toEqual([]);
});
