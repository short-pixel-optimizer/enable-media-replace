/**
 * The upscale journeys (views/prepare-upscale.php, the shared js/remove_bg.js,
 * the emr_remove_background AJAX handler with an `upscale` factor, Api and
 * UpscaleViewController::loadPost()), against the mock API:
 *   - the entry points: row action, meta box button, the links on the
 *     replace and remove-background screens;
 *   - the screen: previews, the factor radios and how the image width
 *     disables them, the account box with the upscale wording;
 *   - Preview: the AJAX call carries the factor, the /f/ result renders
 *     with its dimensions;
 *   - Replace: the success screen and the replaced file;
 *   - the quota-exceeded (free) notice with the upscale wording;
 *   - the `upscale` feature off: no entry points, the URL refused, the
 *     remove-background entry points untouched.
 */
import { test, expect } from '../fixtures';
import { RemoveBackgroundScreen, ReplaceScreen, UpscaleScreen, emrUrls } from '../helpers/emr';
import { expectSuccessThenRedirect, fetchBytes } from '../helpers/journeys';
import { EditAttachment, MediaList } from '../helpers/media-list';
import type { Page } from '@playwright/test';


/** Click Preview and wait for the emr_remove_background answer. */
async function preview(page: Page, screen: UpscaleScreen): Promise<Record<string, unknown>> {
	const answer = page.waitForResponse(
		(r) => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('action=emr_remove_background') === true,
	);
	await screen.previewButton.click();
	const response = await answer;
	expect(response.status()).toBe(200);
	return (await response.json()) as Record<string, unknown>;
}

test.describe('Upscale', () => {
	test('the entry points: row action, meta box button and the links on the two other screens', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const list = new MediaList(page);
		await list.goto();
		const action = list.rowActionLink(id, 'upscale_image');
		await expect(action).toHaveCount(1);
		await expect(action).toHaveAttribute('href', /action=emr_prepare_upscale.*attachment_id=\d+.*_wpnonce=/);
		await expect(action).toHaveText('Upscale image');

		const edit = new EditAttachment(page);
		await edit.goto(id);
		await expect(edit.upscaleButton).toBeVisible();
		await expect(edit.upscaleButton).toHaveAttribute('href', /action=emr_prepare_upscale.*_wpnonce=/);

		const replace = new ReplaceScreen(page);
		await replace.goto(id);
		await expect(replace.upscaleLink).toHaveAttribute('href', /action=emr_prepare_upscale.*_wpnonce=/);

		const remove = new RemoveBackgroundScreen(page);
		await remove.goto(id);
		await expect(remove.upscaleLink).toHaveAttribute('href', /action=emr_prepare_upscale.*_wpnonce=/);
		await remove.upscaleLink.click();
		await page.waitForURL(/action=emr_prepare_upscale/);
		await expect(new UpscaleScreen(page).form).toBeVisible();
	});

	test('the screen shows the previews, the factors and the upscale account wording', async ({ page, emr }) => {
		const screen = new UpscaleScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const original = screen.originalPreview.locator('img');
		await expect(original).toBeVisible();
		await expect(original).toHaveAttribute('src', /\/emr-seed(-\d+x\d+)?\.jpg/);
		await expect(screen.resultImage).toHaveCount(0);
		await expect(screen.resultPreview).toContainText('Upscaling image…');
		await expect(screen.form.locator('input[name="ID"]')).toHaveValue(String(emr.seed.attachment_id));
		await expect(screen.form.locator('input[name="key"]')).toHaveCount(0); // nothing of the preview is stored; the apply step requests again
		await expect(screen.replaceButton).toBeDisabled();
		await expect(screen.previewButton).toBeEnabled();
		await expect(screen.replaceInsteadLink).toHaveAttribute('href', /action=media_replace.*_wpnonce=/);

		// The seed is 800x600: every factor fits, 2x is preselected.
		await expect(screen.factor(2)).toBeChecked();
		await expect(screen.factor(2)).toBeEnabled();
		await expect(screen.factor(3)).toBeEnabled();
		await expect(screen.factor(4)).toBeEnabled();
		await expect(screen.factorHelp).toContainText('Enlarges the image with the selected factor using AI upscaling.');
		await expect(page.locator('input[name="background_type"]')).toHaveCount(0);
		await expect(screen.badBackgroundLink).toHaveCount(0);

		await expect(screen.account).toContainText('Free plan (10 images)');
		await expect(screen.account).toHaveAttribute('data-confirm-remove', 'Remove the API key? Background removal and image upscale go back to the Free plan (10 images).');
		await expect(screen.apiKeySave).toHaveText('Activate');
	});

	test('the image width disables the factors it is too wide for', async ({ page, emr }) => {
		const wide = await emr.uploadGenerated(1100, 200, { as: 'emr-e2e-wide-1100.jpg', title: 'Wide 1100' });
		const screen = new UpscaleScreen(page);
		await screen.goto(wide.id);
		await expect(screen.factor(2)).toBeChecked();
		await expect(screen.factor(3)).toBeEnabled();
		await expect(screen.factor(4)).toBeDisabled();
		await expect(screen.previewButton).toBeEnabled();

		const limit = await emr.uploadGenerated(1200, 200, { as: 'emr-e2e-wide-1200.jpg', title: 'Wide 1200' });
		await screen.goto(limit.id);
		await expect(screen.factor(2)).toBeDisabled();
		await expect(screen.factor(3)).toBeDisabled();
		await expect(screen.factor(4)).toBeDisabled();
		await expect(page.locator('input[name="upscale"]:checked')).toHaveCount(0);
		await expect(screen.factorHelp).toHaveText('This image is too large to be upscaled.');
		await expect(screen.previewButton).toBeDisabled();

		// Above the largest limit there is no entry point at all.
		const huge = await emr.uploadGenerated(1300, 200, { as: 'emr-e2e-wide-1300.jpg', title: 'Wide 1300' });
		const list = new MediaList(page);
		await list.goto();
		await expect(list.rowActionLink(huge.id, 'media_replace')).toHaveCount(1);
		await expect(list.rowActionLink(huge.id, 'remove_background')).toHaveCount(1);
		await expect(list.rowActionLink(huge.id, 'upscale_image')).toHaveCount(0);

		// Edit Media keeps the Upscale tile in the Replace Media box, greyed out and without a link.
		const edit = new EditAttachment(page);
		await edit.goto(huge.id);
		await expect(edit.upscaleButton).toHaveCount(0);
		const greyed = page.locator('#emr-replace-box .emr-operation-upscale.is-disabled');
		await expect(greyed).toBeVisible();
		await expect(greyed).toHaveAttribute('aria-disabled', 'true');
		await expect(greyed).toContainText('This image is already large enough');
	});

	test('Preview sends the factor, shows the result with its dimensions and enables Replace', async ({ page, emr }) => {
		const screen = new UpscaleScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await screen.factor(3).check();

		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		expect(answer.image).toMatch(/^https:\/\/api\.shortpixel\.com\/f\/[0-9a-f]+-lossless\.jpg\?ts=\d+$/);
		expect(answer.settings).toBe(` plugin_version:EMR${emr.seed.emr_version}  lossy:0  upscale:3 `);

		await expect(screen.resultImage).toHaveAttribute('src', answer.image as string);
		await expect
			.poll(() => screen.resultImage.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth === 50), {
				message: 'the result image (test-image.jpg, 50x50) renders',
			})
			.toBe(true);
		await expect(screen.resultDimensions).toHaveText('50 x 50');
		await expect(screen.replaceButton).toBeEnabled();
		await expect(screen.previewButton).toBeDisabled();
		// Another factor invalidates the result: Preview again, Replace waits.
		await screen.factor(2).check();
		await expect(screen.previewButton).toBeEnabled();
		await expect(screen.replaceButton).toBeDisabled();

		const calls = await emr.mockRequests('free-reducer.php');
		expect(calls.length).toBe(1);
		expect(calls[0].request).toMatchObject({ upscale: 3, lossy: 0 });
		expect(calls[0].request).not.toHaveProperty('bg_remove');
		expect(decodeURIComponent(String((calls[0].request?.urllist as string[])[0]))).toBe(emr.seed.attachment_url);
		// An upscale remembers no options.
		expect((await emr.getOption('enable_media_replace')).exists).toBe(false);
	});

	test('the buttons under the previews are on screen without scrolling and act as the ones at the end of the form', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const screen = new UpscaleScreen(page);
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
		await screen.factor(3).check();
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
		await Promise.all([page.waitForURL(/action=do_upscale_replace/), screen.topReplaceButton.click()]);
		await expectSuccessThenRedirect(page, id);
		const after = await emr.attachment(id);
		expect(after.metadata && after.metadata.width, 'the attachment holds the result (test-image.jpg, 50x50)').toBe(50);
	});

	test('Replace after a preview replaces the image with the result', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);
		const screen = new UpscaleScreen(page);
		await screen.goto(id);
		const answer = await preview(page, screen);
		expect(answer.success).toBe(true);
		await expect(screen.replaceButton).toBeEnabled();

		await Promise.all([page.waitForURL(/action=do_upscale_replace/), screen.replaceButton.click()]);
		await expectSuccessThenRedirect(page, id);

		const after = await emr.attachment(id);
		expect(after.file).toBe(before.file);
		expect(after.file_exists).toBe(true);
		expect(after.metadata && after.metadata.width).toBe(50);
		expect(after.metadata && after.metadata.height).toBe(50);
		const served = await fetchBytes(page.request, after.url);
		const result = await fetchBytes(page.request, `${new URL(after.url).origin}/wp-content/plugins/enable-media-replace/tests/fixtures/test-image.jpg`);
		expect(result.status).toBe(200);
		expect(served.body.equals(result.body), 'the attachment holds the downloaded result').toBe(true);
		expect((await emr.mockRequests('/f/')).length, 'the result was downloaded from the API').toBeGreaterThan(0);
		await expect(new EditAttachment(page).thumbnailsBox).toBeAttached();
	});

	test('quota exceeded on the free plan: the upscale wording, no preview', async ({ page, emr }) => {
		await emr.mock({ quotaExceeded: true });
		const screen = new UpscaleScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const answer = await preview(page, screen);
		expect(answer.success).toBe(false);
		expect(answer.quota_exceeded).toBe(true);

		await expect(screen.notice).toBeVisible();
		await expect(screen.notice).toContainText(
			'Enable Media Replace: The Free plan limit is reached. Add an API key from a ShortPixel Unlimited plan (shortpixel.com/pricing) to continue upscaling images.',
		);
		await expect(screen.resultImage).toHaveCount(0);
		await expect(screen.replaceButton).toBeDisabled();
	});
});

test.describe('Upscale: feature off', () => {
	test('no row action, no meta box button, no links, the URL refused; remove background untouched', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		// Sentinel first: with the feature on, the entry point exists.
		const list = new MediaList(page);
		await list.goto();
		await expect(list.rowActionLink(id, 'upscale_image')).toHaveCount(1);

		await emr.setFeatures({ upscale: false });

		await list.goto();
		await expect(list.rowActionLink(id, 'media_replace')).toHaveCount(1);
		await expect(list.rowActionLink(id, 'remove_background')).toHaveCount(1);
		await expect(list.rowActionLink(id, 'upscale_image')).toHaveCount(0);

		const edit = new EditAttachment(page);
		await edit.goto(id);
		await expect(edit.replaceButton).toBeVisible();
		await expect(edit.removeBackgroundButton).toBeVisible();
		await expect(edit.upscaleButton).toHaveCount(0);

		const replace = new ReplaceScreen(page);
		await replace.goto(id);
		await expect(replace.removeBackgroundLink).toBeVisible();
		await expect(replace.upscaleLink).toHaveCount(0);

		await page.goto(emrUrls.upscale(id));
		await expect(page.locator('body')).toContainText('Something went wrong loading page, please try again');
		await expect(new UpscaleScreen(page).form).toHaveCount(0);
	});
});
