/**
 * The remove-background journeys (views/prepare-remove-background.php,
 * js/remove_bg.js, the emr_* AJAX handlers, Api, ApiKeyManager and
 * RemoveBackGroundViewController::loadPost()), against the mock API:
 *   - the screen: previews, background type, colour, opacity;
 *   - the API key box: save, wrong key, non-Unlimited key, remove;
 *   - Preview: the AJAX call, the /f/ result rendered in the preview;
 *   - Replace: the success screen and the replaced file;
 *   - the replace screen's "remove the background after replacing" option;
 *   - the quota-exceeded (free) and plan-expired (keyed) notices;
 *   - the `background` feature off: no entry points, the URL refused.
 */
import { test, expect } from '../fixtures';
import { RemoveBackgroundScreen, ReplaceScreen, SuccessScreen, emrUrls } from '../helpers/emr';
import { expectSuccessThenRedirect, fetchBytes, submitReplace } from '../helpers/journeys';
import { EditAttachment, MediaList } from '../helpers/media-list';
import type { Page } from '@playwright/test';

const KEY = 'E2EKEY0123456789ABCD';

/** Click Preview and wait for the emr_remove_background answer. */
async function preview(page: Page, screen: RemoveBackgroundScreen): Promise<Record<string, unknown>> {
	const answer = page.waitForResponse(
		(r) => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('action=emr_remove_background') === true,
	);
	await screen.previewButton.click();
	const response = await answer;
	expect(response.status()).toBe(200);
	return (await response.json()) as Record<string, unknown>;
}

test.describe('Remove background', () => {
	test('the screen shows the previews and the background options', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const original = screen.originalPreview.locator('img');
		await expect(original).toBeVisible();
		await expect(original).toHaveAttribute('src', /\/emr-seed(-\d+x\d+)?\.jpg/);
		await expect
			.poll(() => original.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0), { message: 'the original preview loads' })
			.toBe(true);
		await expect(screen.resultImage).toHaveCount(0);
		await expect(screen.form.locator('input[name="ID"]')).toHaveValue(String(emr.seed.attachment_id));
		await expect(screen.form.locator('input[name="key"]')).toHaveCount(0); // nothing of the preview is stored; the apply step requests again
		await expect(screen.replaceButton).toBeDisabled();
		await expect(screen.replaceInsteadLink).toHaveAttribute('href', /action=media_replace.*_wpnonce=/);

		// Defaults: transparent, white, fully opaque; the solid options hidden with the `hidden` attribute PHP renders, no inline style.
		await expect(screen.backgroundType('transparent')).toBeChecked();
		await expect(page.locator('#solid_selecter')).toBeHidden();
		await expect(page.locator('#solid_selecter')).toHaveAttribute('hidden', '');
		await expect(page.locator('#solid_selecter')).not.toHaveAttribute('style', /display/);
		await expect(screen.notice).toHaveAttribute('hidden', '');
		await screen.backgroundType('solid').check();
		await expect(page.locator('#solid_selecter')).toBeVisible();
		await expect(page.locator('#solid_selecter')).not.toHaveAttribute('hidden', '');
		await expect(screen.colorPicker).toHaveValue('#ffffff');
		await expect(screen.transparency).toHaveValue('100');

		await screen.colorPicker.fill('#ff0000');
		await expect(page.locator('#color_range')).toHaveText('#ff0000');
		await expect(screen.color).toHaveValue('#ff0000');
		await screen.transparency.fill('40');
		await expect(page.locator('#transparency_range')).toHaveText('40');

		await screen.backgroundType('transparent').check();
		await expect(page.locator('#solid_selecter')).toBeHidden();
	});

	test('Cancel goes back to the page the screen was opened from, through the shared history-back link', async ({ page, emr }) => {
		const list = new MediaList(page);
		await list.goto();
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.cancelButton).toHaveText('Cancel');
		await expect(screen.cancelButton).toHaveAttribute('href', /\/wp-admin\/upload\.php$/); // the fallback without scripts
		await expect(screen.cancelButton).not.toHaveAttribute('onclick', /.*/);

		await Promise.all([page.waitForURL(/upload\.php\?mode=list/), screen.cancelButton.click()]);

		await expect(page.locator('table.wp-list-table.media')).toBeVisible();
	});

	test('API key: a valid Unlimited key is saved, then removed', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.account).toContainText('Free plan (10 images)');
		await expect(screen.account).not.toHaveAttribute('open', '');

		await screen.openAccount();
		await screen.apiKeyInput.fill(KEY);
		await screen.apiKeySave.click();
		await expect(screen.apiKeyNotice).toHaveText('API key saved and verified. Bulk background removal and image upscale is unlocked.');
		await expect(screen.apiKeyNotice).toHaveClass(/notice-success/);
		// The page reloads itself; the connected-key card replaces the form.
		await expect(screen.maskedKey).toHaveText('E2EK************ABCD');
		await expect(screen.account).toContainText('Connected');
		await expect(screen.account).toContainText('1,000 AI credits left');
		await expect(screen.account).toContainText('AI credits: 1,000 of 1,000 left this month');
		expect((await emr.getOption<string>('emr_shortpixel_api_key')).value).toBe(KEY);

		page.once('dialog', (dialog) => {
			expect(dialog.type()).toBe('confirm');
			expect(dialog.message()).toBe('Remove the API key? Background removal and image upscale go back to the Free plan (10 images).');
			void dialog.accept();
		});
		await screen.openAccount();
		await screen.removeKey.click();
		await expect(screen.apiKeyNotice).toHaveText('API key removed.');
		// Reloaded: the form for a new key is back.
		await expect(screen.apiKeySave).toHaveText('Activate');
		await expect(screen.maskedKey).toHaveCount(0);
		expect((await emr.getOption('emr_shortpixel_api_key')).exists).toBe(false);
	});

	test('API key: a wrong key and a key without the Unlimited plan are refused with their messages', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		await emr.mock({ apiStatusCode: -401, apiStatusMessage: 'Wrong API Key' });
		await screen.openAccount();
		await screen.apiKeyInput.fill(KEY);
		await screen.apiKeySave.click();
		await expect(screen.apiKeyNotice).toHaveText('The API key is not correct. Please try again.');
		await expect(screen.apiKeyNotice).toHaveClass(/notice-error/);
		await expect(screen.apiKeySave).toBeEnabled();
		expect((await emr.getOption('emr_shortpixel_api_key')).exists).toBe(false);

		await emr.mock({ apiStatusCode: 2, unlimited: 'false' });
		await screen.apiKeySave.click();
		await expect(screen.apiKeyNotice).toContainText('to Unlimited or Unlimited AI to unlock background removal and image upscale with it.');
		await expect(screen.apiKeyNotice.getByRole('link', { name: 'upgrade' })).toHaveAttribute('href', 'https://shortpixel.com/pricing?utm_source=plugin&utm_medium=emr&utm_campaign=emr_upgrade_unlimited');
		expect((await emr.getOption('emr_shortpixel_api_key')).exists).toBe(false);

		// A too-short key never reaches the API.
		await screen.apiKeyInput.fill('SHORT');
		await screen.apiKeySave.click();
		await expect(screen.apiKeyNotice).toHaveText('The API key must be exactly 20 characters.');
		expect((await emr.mockRequests('api-status.php')).length).toBe(2);
	});

	test('Preview shows the API result and enables Replace', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await screen.backgroundType('solid').check();
		await screen.colorPicker.fill('#ff0000');
		await screen.transparency.fill('40');

		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		expect(answer.image).toMatch(/^https:\/\/api\.shortpixel\.com\/f\/[0-9a-f]+-lossless\.jpg\?ts=\d+$/);

		await expect(screen.resultImage).toHaveAttribute('src', answer.image as string);
		await expect
			.poll(() => screen.resultImage.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth === 50), {
				message: 'the result image (test-image.jpg, 50x50) renders',
			})
			.toBe(true);
		await expect(screen.resultPreview).toHaveClass(/is_image/);
		await expect(screen.replaceButton).toBeEnabled();
		// The same settings give the same result: Preview waits for a changed option.
		await expect(screen.previewButton).toBeDisabled();
		await expect(screen.badBackgroundLink).toHaveAttribute('href', /^mailto:support@shortpixel\.com\?.*bg_remove:#ff000040/);
		await expect(screen.badBackgroundLink).toBeVisible();
		await expect(screen.badBackgroundLink).toHaveText('Report a bad result');

		// Free path: the reducer got the source URL and the colour with the alpha suffix.
		const calls = await emr.mockRequests('free-reducer.php');
		expect(calls.length).toBe(1);
		expect(calls[0].request).toMatchObject({ bg_remove: '#ff000040', lossy: 0 });
		expect(decodeURIComponent(String((calls[0].request?.urllist as string[])[0]))).toBe(emr.seed.attachment_url);
		// The options are remembered for the next visit.
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.backgroundType('solid')).toBeChecked();
		await expect(screen.colorPicker).toHaveValue('#ff0000');
		await expect(screen.transparency).toHaveValue('40');
	});

	test('the buttons under the previews are on screen without scrolling and act as the ones at the end of the form', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(id);

		// On screen at the size of a small laptop window, with the hint about the settings below.
		await page.setViewportSize({ width: 1366, height: 650 });
		await expect(screen.topPreviewButton).toBeInViewport({ ratio: 1 });
		await expect(screen.topReplaceButton).toBeInViewport({ ratio: 1 });
		await expect(screen.topCancelButton).toBeInViewport({ ratio: 1 });
		await expect(screen.topActions.locator('.emr-preview-actions-hint')).toBeInViewport({ ratio: 1 });
		await expect(screen.topActions.locator('.emr-preview-actions-hint')).toHaveText(
			'There are more settings lower on this page. It is worth checking them before you replace the image.',
		);
		await expect(screen.previewButton, 'the set at the end of the form needs scrolling').not.toBeInViewport();
		expect(await page.evaluate(() => window.scrollY)).toBe(0);

		// Both sets start alike.
		await expect(screen.topPreviewButton).toBeEnabled();
		await expect(screen.topReplaceButton).toBeDisabled();
		await expect(screen.replaceButton).toBeDisabled();
		await expect(screen.topCancelButton).toHaveAttribute('href', /\/wp-admin\/upload\.php$/);

		// Preview from the first set: one request, and both sets follow.
		const answer = page.waitForResponse(
			(r) => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('action=emr_remove_background') === true,
		);
		await screen.topPreviewButton.click();
		expect(((await (await answer).json()) as Record<string, unknown>).success).toBe(true);
		await expect(screen.resultImage).toBeVisible();
		await expect(screen.topReplaceButton).toBeEnabled();
		await expect(screen.replaceButton).toBeEnabled();
		await expect(screen.topPreviewButton).toBeDisabled();
		await expect(screen.previewButton).toBeDisabled();
		expect((await emr.mockRequests('free-reducer.php')).length).toBe(1);

		// A changed option invalidates the preview in both sets.
		await screen.backgroundType('solid').check();
		await expect(screen.topPreviewButton).toBeEnabled();
		await expect(screen.previewButton).toBeEnabled();
		await expect(screen.topReplaceButton).toBeDisabled();
		await expect(screen.replaceButton).toBeDisabled();

		// Preview from the set at the end of the form, Replace from the first one: it submits the form.
		const second = page.waitForResponse(
			(r) => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('action=emr_remove_background') === true,
		);
		await screen.previewButton.click();
		await second;
		await expect(screen.topReplaceButton).toBeEnabled();
		await Promise.all([page.waitForURL(/action=do_background_replace/), screen.topReplaceButton.click()]);
		await expectSuccessThenRedirect(page, id);
		const after = await emr.attachment(id);
		expect(after.metadata && after.metadata.width, 'the attachment holds the result (test-image.jpg, 50x50)').toBe(50);
	});

	test('Replace after a preview replaces the image with the result', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(id);
		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		await expect(screen.replaceButton).toBeEnabled();

		await Promise.all([page.waitForURL(/action=do_background_replace/), screen.replaceButton.click()]);
		await expectSuccessThenRedirect(page, id);

		const after = await emr.attachment(id);
		expect(after.file).toBe(before.file);
		expect(after.file_exists).toBe(true);
		expect(after.metadata && after.metadata.width).toBe(50);
		expect(after.metadata && after.metadata.height).toBe(50);
		expect(after.metadata).not.toEqual(before.metadata);
		// The served file is the mock's result (tests/fixtures/test-image.jpg).
		const served = await fetchBytes(page.request, after.url);
		const result = await fetchBytes(page.request, `${new URL(after.url).origin}/wp-content/plugins/enable-media-replace/tests/fixtures/test-image.jpg`);
		expect(result.status).toBe(200);
		expect(served.body.equals(result.body), 'the attachment holds the downloaded result').toBe(true);
		expect((await emr.mockRequests('/f/')).length, 'the result was downloaded from the API').toBeGreaterThan(0);
		await expect(new EditAttachment(page).thumbnailsBox).toBeAttached();
	});

	test('Transparent PNG: marked as new, never the default, and a JPG becomes a PNG whose links are rewritten', async ({ page, emr }) => {
		const upload = await emr.uploadGenerated(400, 300, { format: 'jpg', as: 'emr-png-option.jpg', title: 'PNG option' });
		expect(upload.file).toMatch(/emr-png-option\.jpg$/);
		const post = await emr.createPost({ content: `<img src="${upload.url}">` });
		await emr.mock({ resultFixture: 'codeispoetry.png' });
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(upload.id);

		// The default stays "Transparent (white for JPG)"; the new option is offered, unchecked, with the NEW! badge and its explanation.
		await expect(screen.backgroundType('transparent')).toBeChecked();
		const option = page.locator('.emr-option-transparent-png');
		await expect(screen.backgroundType('transparent_png')).not.toBeChecked();
		await expect(option.locator('label')).toContainText('Transparent PNG');
		await expect(option.locator('img.emr-option-new')).toBeVisible();
		await expect(option.locator('img.emr-option-new')).toHaveAttribute('alt', 'New');
		await expect(option.locator('.howto')).toHaveText(
			'The result is a PNG image with a transparent background. A JPG image is converted to PNG, so its file name and URLs change; the links to it on your site are updated.',
		);

		await screen.backgroundType('transparent_png').check();
		await expect(page.locator('#solid_selecter')).toBeHidden();
		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		expect(answer.image).toMatch(/\.png\?ts=\d+$/);
		const calls = await emr.mockRequests('free-reducer.php');
		expect(calls.length).toBe(1);
		expect(calls[0].request).toMatchObject({ bg_remove: '1', bg_remove_format: 'auto' });

		await Promise.all([page.waitForURL(/action=do_background_replace/), screen.replaceButton.click()]);
		await expectSuccessThenRedirect(page, upload.id);

		const after = await emr.attachment(upload.id);
		expect(after.file).toBe(upload.file.replace(/\.jpg$/, '.png'));
		expect(after.file_exists).toBe(true);
		expect(after.mime).toBe('image/png');
		expect(after.url).toBe(upload.url.replace(/\.jpg$/, '.png'));
		expect(after.title).toBe('PNG option');
		expect((await emr.postContent(post.id)).content).toBe(`<img src="${after.url}">`);
		const applied = await emr.mockRequests('free-reducer.php');
		expect(applied.length).toBe(2);
		expect(applied[1].request).toMatchObject({ bg_remove: '1', bg_remove_format: 'auto' });
	});

	test('the default Transparent option sends no bg_remove_format', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.backgroundType('transparent')).toBeChecked();

		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		const calls = await emr.mockRequests('free-reducer.php');
		expect(calls.length).toBe(1);
		expect(calls[0].request).toMatchObject({ bg_remove: '1' });
		expect(calls[0].request).not.toHaveProperty('bg_remove_format');
	});

	test('quota exceeded on the free plan: a dismissible notice, no preview', async ({ page, emr }) => {
		await emr.mock({ quotaExceeded: true });
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const answer = await preview(page, screen);
		expect(answer.success).toBe(false);
		expect(answer.quota_exceeded).toBe(true);

		await expect(screen.notice).toBeVisible();
		await expect(screen.notice).toContainText(
			'Enable Media Replace: The Free plan limit is reached. Add an API key from a ShortPixel Unlimited plan (shortpixel.com/pricing) to continue removing backgrounds.',
		);
		await expect(screen.resultImage).toHaveCount(0);
		await expect(screen.resultError).toHaveCount(0);
		await expect(screen.replaceButton).toBeDisabled();
		await expect(screen.previewButton).toBeEnabled();

		await screen.notice.locator('.notice-dismiss').click();
		await expect(screen.notice).toBeHidden();
	});

	test('plan expired with a stored key: the renew notice, no reducer call', async ({ page, emr }) => {
		await emr.setApiKey(KEY);
		await emr.mock({ unlimited: 'false' });
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.maskedKey).toHaveText('E2EK************ABCD');
		// The page load already asked api-status for the AI credits of the account row.
		const statusCallsBefore = (await emr.mockRequests('api-status.php')).length;

		const answer = await preview(page, screen);
		expect(answer.success).toBe(false);
		expect(answer.plan_expired).toBe(true);

		await expect(screen.notice).toBeVisible();
		await expect(screen.notice).toContainText('Your Unlimited plan is no longer active. Please renew at shortpixel.com/pricing or remove your API key to use the Free plan.');
		await expect(screen.notice.getByRole('link', { name: 'shortpixel.com/pricing' })).toHaveAttribute('href', 'https://shortpixel.com/pricing');
		await expect(screen.resultImage).toHaveCount(0);
		await expect(screen.replaceButton).toBeDisabled();

		expect((await emr.mockRequests('api-status.php')).length - statusCallsBefore, 'the preview checks the plan once').toBe(1);
		expect(await emr.mockRequests('reducer.php')).toEqual([]);
	});

	test('an API error message is shown in the result panel', async ({ page, emr }) => {
		await emr.mock({ forceStatusCode: '-201', errorMessage: 'Invalid image (E2E)' });
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const answer = await preview(page, screen);
		expect(answer.success).toBe(false);
		await expect(screen.resultError).toHaveText('Invalid image (E2E)');
		await expect(screen.notice).toBeHidden();
		await expect(screen.replaceButton).toBeDisabled();
	});
	test('"remove the background after replacing" sends the success redirect to this screen', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const replace = new ReplaceScreen(page);
		await replace.goto(id);
		await expect(replace.removeBackgroundLink).toBeVisible();
		await replace.removeAfter.check();
		await replace.chooseFile(await emr.generatedFile(640, 480, { name: 'emr-e2e-then-remove.jpg' }));
		await submitReplace(replace);

		const success = new SuccessScreen(page);
		await expect(success.heading).toBeVisible();
		await expect(success.continueLink).toHaveAttribute('href', new RegExp(`action=emr_prepare_remove&(amp;)?attachment_id=${id}`));
		await page.waitForURL(/action=emr_prepare_remove/, { timeout: 20_000 });
		const screen = new RemoveBackgroundScreen(page);
		await expect(screen.form).toBeVisible();
		await expect(screen.form.locator('input[name="ID"]')).toHaveValue(String(id));
		expect((await emr.attachment(id)).metadata).toMatchObject({ width: 640, height: 480 });
	});
});

test.describe('Remove background: feature off', () => {
	test('no row action, no meta box button, no replace-screen link, and the URL is refused', async ({ page, emr }) => {
		// Sentinel first: with the feature on, the entry points exist.
		const list = new MediaList(page);
		await list.goto();
		await expect(list.rowActionLink(emr.seed.attachment_id, 'remove_background')).toHaveCount(1);

		await emr.setFeatures({ background: false });

		await list.goto();
		await expect(list.rowActionLink(emr.seed.attachment_id, 'media_replace')).toHaveCount(1);
		await expect(list.rowActionLink(emr.seed.attachment_id, 'remove_background')).toHaveCount(0);

		const edit = new EditAttachment(page);
		await edit.goto(emr.seed.attachment_id);
		await expect(edit.replaceButton).toBeVisible();
		await expect(edit.removeBackgroundButton).toHaveCount(0);

		const replace = new ReplaceScreen(page);
		await replace.goto(emr.seed.attachment_id);
		await expect(replace.removeBackgroundLink).toHaveCount(0);
		await expect(replace.removeAfter).toHaveCount(0);

		await page.goto(emrUrls.removeBackground(emr.seed.attachment_id));
		await expect(page.locator('body')).toContainText('Something went wrong loading page, please try again');
		await expect(new RemoveBackgroundScreen(page).form).toHaveCount(0);
	});

	test('a result smaller than the pane is shown at its own size, not enlarged', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		await expect
			.poll(() => screen.resultImage.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth === 50), {
				message: 'the result image (test-image.jpg, 50x50) renders',
			})
			.toBe(true);
		// The stylesheet sizes it; the script sets no inline height.
		expect(await screen.resultImage.getAttribute('style')).toBeNull();

		const box = await screen.resultPreview.evaluate((el) => {
			const p = el.getBoundingClientRect();
			const img = el.querySelector('img') as HTMLImageElement;
			const i = img.getBoundingClientRect();
			return {
				width: i.width,
				height: i.height,
				naturalHeight: img.naturalHeight,
				dx: i.left + i.width / 2 - (p.left + p.width / 2),
				dy: i.top + i.height / 2 - (p.top + p.height / 2),
			};
		});
		expect(box.width).toBe(50);
		expect(box.height).toBe(box.naturalHeight);
		expect(Math.abs(box.dx), 'centered horizontally').toBeLessThanOrEqual(1);
		expect(Math.abs(box.dy), 'centered vertically').toBeLessThanOrEqual(1);
	});

	test('the overlay shows while the preview is requested, by a class and without an inline style', async ({ page, emr }) => {
		const screen = new RemoveBackgroundScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.overlay).toBeHidden();

		// Hold the preview request, so the waiting state can be looked at.
		let release: () => void = () => {};
		const held = new Promise<void>((resolve) => (release = resolve));
		await page.route('**/admin-ajax.php', async (route) => {
			if (route.request().postData()?.includes('action=emr_remove_background')) {
				await held;
			}
			await route.continue();
		});

		const answer = page.waitForResponse(
			(r) => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('action=emr_remove_background') === true,
		);
		await screen.previewButton.click();
		await expect(screen.overlay).toBeVisible();
		await expect(screen.overlay).toHaveClass(/is-active/);
		expect(await screen.overlay.getAttribute('style')).toBeNull();

		release();
		expect((await answer).status()).toBe(200);
		await expect(screen.resultImage).toBeVisible();
		await expect(screen.overlay).toBeHidden();
		await expect(screen.overlay).not.toHaveClass(/is-active/);
		expect(await screen.overlay.getAttribute('style')).toBeNull();
	});
});
