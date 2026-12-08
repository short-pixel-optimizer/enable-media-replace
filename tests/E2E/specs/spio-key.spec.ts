/**
 * The suggestion to use ShortPixel Image Optimizer's API key, in the account
 * row of the remove background, upscale and bulk screens
 * (views/shortpixel-account.php, ApiKeyManager::hasSpioKeySuggestion()).
 *
 * ShortPixel Image Optimizer is not installed on the test site. A must-use
 * plugin stands in for it: with the option `emr_e2e_spio_key` set, the plugin
 * counts as active and its controllers answer that key on an Unlimited plan
 * (tests/E2E/mu-plugins/emr-e2e-spio-stub.php); with `emr_e2e_spio_plan`
 * 'limited', not on an Unlimited plan. The suggestion asks the API nothing.
 *
 *   - the suggestion on each of the three screens, with the masked key and
 *     without the key itself anywhere in the page;
 *   - "Use this key": the request carries no key, the key is saved and the
 *     row shows it connected;
 *   - no suggestion for a key that is not on an Unlimited plan, nor without
 *     ShortPixel Image Optimizer.
 */
import { test, expect } from '../fixtures';
import { RemoveBackgroundScreen, UpscaleScreen } from '../helpers/emr';
import { BulkPage } from '../helpers/bulk-page';
import type { Page } from '@playwright/test';

const SPIO_KEY = 'SPIOKEY0123456789ABC';
const MASKED = 'SPIO************9ABC';

const suggestion = (page: Page) => page.locator('#emr-spio-key-suggestion');
const useButton = (page: Page) => page.locator('#emr-use-spio-key');

test.describe('ShortPixel Image Optimizer key suggestion', () => {
	test('remove background: the row opens with the suggestion, and "Use this key" connects the key without sending it', async ({ page, emr }) => {
		await emr.setOption('emr_e2e_spio_key', SPIO_KEY);
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		// Open although the single screens work without a key: the suggestion is meant to be seen.
		await expect(screen.account).toHaveAttribute('open', '');
		await expect(screen.account.locator('> summary')).toContainText('Free plan (10 images)');
		await expect(screen.account.locator('> summary')).toContainText('ShortPixel Image Optimizer key available');
		await expect(suggestion(page)).toBeVisible();
		await expect(suggestion(page)).toContainText('Use your ShortPixel Image Optimizer API key?');
		await expect(suggestion(page).locator('.emr-sp-suggestion-key')).toHaveText(MASKED);
		expect(await page.content(), 'the key itself is not in the page').not.toContain(SPIO_KEY);
		// Another key can still be typed.
		await expect(screen.apiKeyInput).toBeVisible();

		const posted = page.waitForRequest((r) => r.url().includes('admin-ajax.php') && (r.postData() ?? '').includes('emr_use_spio_api_key'));
		await useButton(page).click();
		expect((await posted).postData(), 'the request carries no key').not.toContain(SPIO_KEY);
		await expect(screen.apiKeyNotice).toHaveText('API key saved and verified. Bulk background removal and image upscale is unlocked.');
		await expect(screen.apiKeyNotice).toHaveClass(/notice-success/);

		// The page reloads itself: connected with that key, nothing left to suggest.
		await expect(screen.maskedKey).toHaveText(MASKED);
		await expect(screen.account).toContainText('Connected');
		await expect(suggestion(page)).toHaveCount(0);
		await expect(screen.account.locator('> summary')).not.toContainText('ShortPixel Image Optimizer key available');

		// The suggestion asked the API nothing. The save did, with the domain check, as for a
		// typed key; the key travels server to API only.
		const status = await emr.mockRequests('api-status.php');
		const forKey = status.filter((r) => (r.request as Record<string, string>).key === SPIO_KEY);
		expect(forKey.length).toBeGreaterThanOrEqual(1);
		expect(Object.keys(forKey[0].request as object), 'the first request for the key is the save').toEqual(['key', 'host', 'DomainCheck', 'Info']);
	});

	test('upscale and bulk show the same suggestion', async ({ page, emr }) => {
		await emr.setOption('emr_e2e_spio_key', SPIO_KEY);

		const upscale = new UpscaleScreen(page);
		await upscale.goto(emr.seed.attachment_id);
		await expect(upscale.account).toHaveAttribute('open', '');
		await expect(suggestion(page)).toBeVisible();
		await expect(suggestion(page).locator('.emr-sp-suggestion-key')).toHaveText(MASKED);
		await expect(useButton(page)).toHaveText('Use this key');

		const bulk = new BulkPage(page);
		await bulk.goto();
		const row = bulk.panel('dashboard').locator('details.emr-sp-account');
		await expect(row).toHaveAttribute('open', '');
		await expect(row.locator('> summary')).toContainText('Not connected');
		await expect(row.locator('> summary')).toContainText('ShortPixel Image Optimizer key available');
		await expect(suggestion(page)).toBeVisible();
		await expect(suggestion(page).locator('.emr-sp-suggestion-key')).toHaveText(MASKED);
		expect(await page.content()).not.toContain(SPIO_KEY);
	});

	test('bulk: "Use this key" unlocks the operations', async ({ page, emr }) => {
		await emr.setOption('emr_e2e_spio_key', SPIO_KEY);
		const bulk = new BulkPage(page);
		await bulk.goto();
		const start = bulk.panel('dashboard').locator('[data-operation="upscale"] [data-action="open-panel"][data-panel="selection"]');
		await expect(start).toBeDisabled();

		await useButton(page).click();

		// After the reload the key is connected and the warning is gone.
		const row = bulk.panel('dashboard').locator('details.emr-sp-account');
		await expect(row.locator('> summary')).toContainText('Connected');
		await expect(bulk.panel('dashboard').locator('.emr-bulk-alert-warning')).toHaveCount(0);
		await expect(start).toBeEnabled();
		await expect(suggestion(page)).toHaveCount(0);
	});

	test('no suggestion for a key that is not on an Unlimited plan', async ({ page, emr }) => {
		await emr.setOption('emr_e2e_spio_plan', 'limited');
		await emr.setOption('emr_e2e_spio_key', SPIO_KEY);
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		await expect(screen.account).not.toHaveAttribute('open', '');
		await expect(screen.account).toContainText('Free plan (10 images)');
		await expect(suggestion(page)).toHaveCount(0);
		await expect(useButton(page)).toHaveCount(0);
		await expect(screen.account.locator('> summary')).not.toContainText('ShortPixel Image Optimizer key available');
		expect(await emr.mockRequests('api-status.php'), 'the plan is the one ShortPixel Image Optimizer knows: no request').toEqual([]);
	});

	test('no suggestion without ShortPixel Image Optimizer', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		await expect(screen.account).not.toHaveAttribute('open', '');
		await expect(suggestion(page)).toHaveCount(0);
		const status = await emr.mockRequests('api-status.php');
		expect(status, 'no key, no request').toEqual([]);
	});
});
