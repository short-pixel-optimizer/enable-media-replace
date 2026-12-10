/**
 * The replace journeys, through the real form (views/screen.php,
 * js/emr_admin.js) and UploadViewController / ReplaceController:
 *   - `replace` with a same-type upload: success screen, countdown redirect
 *     to the edit screen with emr_replaced=1, the "Replaced Thumbnails
 *     Preview" box, the new bytes under the old name;
 *   - `replace` with a type WordPress refuses (SVG): the screen warns, the
 *     POST ends on the error screen with the security message;
 *   - `replace` with another allowed type (PNG over JPEG): the screen warns;
 *   - `replace_and_search` with another file name: renamed file, links in
 *     a post rewritten, old file gone;
 *   - `replace_and_search` with a new location: the file moves there;
 *   - a submit input of another plugin's admin notice above the form: the
 *     Replace button is still the one that is enabled;
 *   - the second file type warning, under "Just replace the file" (pinned:
 *     it stays hidden);
 *   - the client-side size check, through the file input and through
 *     drag and drop;
 *   - an SVG sanitizer on `wp_handle_upload_prefilter` (the support plugin's
 *     stand-in, option emr_e2e_svg_sanitizer): the type is checked after the
 *     prefilter cleaned the file, a prefilter refusal ends on the error
 *     screen with the prefilter's reason, and a prefilter that verifies
 *     core's `media-form` nonce accepts the replace form.
 */
import type { Locator } from '@playwright/test';
import { test, expect } from '../fixtures';
import { ErrorScreen, ReplaceScreen, fixtureFile } from '../helpers/emr';
import { expectSuccessThenRedirect, fetchBytes, paddedJpeg, submitReplace } from '../helpers/journeys';
import { EditAttachment } from '../helpers/media-list';

test.describe('Replace: replace mode', () => {
	test('a same-type upload replaces the file in place, redirects with emr_replaced=1 and lists the regenerated sizes', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);
		expect(before.metadata && before.metadata.width).toBe(800);

		const upload = await emr.generatedFile(1024, 768, { name: 'emr-e2e-upload-1024.jpg' });
		const screen = new ReplaceScreen(page);
		await screen.goto(id);
		await expect(screen.replaceType('replace')).toBeChecked();
		await screen.chooseFile(upload);
		// The JS preview shows the chosen image with its dimensions.
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('1024 x 768');
		await expect(page.locator('.form-warning.filetype').first()).toBeHidden();

		await submitReplace(screen);
		await expectSuccessThenRedirect(page, id);

		// Server truth: same name and path, new bytes and metadata.
		const after = await emr.attachment(id);
		expect(after.file).toBe(before.file);
		expect(after.attached_file).toBe(before.attached_file);
		expect(after.file_exists).toBe(true);
		expect(after.mime).toBe('image/jpeg');
		expect(after.metadata && after.metadata.width).toBe(1024);
		expect(after.metadata && after.metadata.height).toBe(768);
		const sizes = Object.keys((after.metadata && after.metadata.sizes) || {});
		expect(sizes).toEqual(expect.arrayContaining(['thumbnail', 'medium', 'medium_large']));
		const served = await fetchBytes(page.request, after.url);
		expect(served.status).toBe(200);
		expect(served.body.equals(upload.buffer), 'the served file is the uploaded bytes').toBe(true);

		// The thumbnails box: added (closed) on the redirect, one labelled
		// preview per size in the new metadata.
		const edit = new EditAttachment(page);
		await expect(edit.thumbnailsBox).toBeAttached();
		await expect(edit.thumbnailsBox).toHaveClass(/closed/);
		await edit.thumbnailsBox.locator('button.handlediv').click();
		await expect(edit.thumbnailsBox).not.toHaveClass(/closed/);
		const wrappers = edit.thumbnailsBox.locator('.previewwrapper');
		await expect(wrappers).toHaveCount(sizes.length);
		await expect(edit.thumbnailsBox.locator('.thumbnail .label')).toHaveText('Thumbnail');
		await expect(edit.thumbnailsBox.locator('.medium_large .label')).toHaveText('Medium large');
		const thumb = edit.thumbnailsBox.locator('.thumbnail img');
		await expect(thumb).toHaveAttribute('src', /emr-seed-150x150\.jpg/);
		await expect
			.poll(() => thumb.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth === 150), {
				message: 'the regenerated thumbnail loads',
			})
			.toBe(true);
	});

	test('a file type WordPress refuses is warned about on the screen and ends on the error screen', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);

		const screen = new ReplaceScreen(page);
		await screen.goto(id);
		await screen.chooseFile(fixtureFile('test-vector.svg'));

		// js/emr_admin.js: different type, and not in the allowed mime list.
		const typeWarning = page.locator('div.form-warning.filetype');
		await expect(typeWarning).toBeVisible();
		await expect(typeWarning.locator('.source_type')).toHaveText('image/jpeg');
		await expect(typeWarning.locator('.target_type')).toHaveText('image/svg+xml');
		await expect(page.locator('.form-warning.mimetype')).toBeVisible();

		await submitReplace(screen);
		const error = new ErrorScreen(page);
		await expect(error.title).toBeVisible();
		await expect(error.message).toHaveText(
			'The file upload was rejected for security reasons. WordPress might not allow uploading this extension or file type.',
		);

		const after = await emr.attachment(id);
		expect(after.file).toBe(before.file);
		expect(after.mime).toBe('image/jpeg');
		expect(after.metadata).toEqual(before.metadata);
		expect(after.post_modified).toBe(before.post_modified);
	});

	test('another allowed type shows the file type warning only', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await screen.chooseFile(fixtureFile('codeispoetry.png'));

		const typeWarning = page.locator('div.form-warning.filetype');
		await expect(typeWarning).toBeVisible();
		await expect(typeWarning.locator('.source_type')).toHaveText('image/jpeg');
		await expect(typeWarning.locator('.target_type')).toHaveText('image/png');
		await expect(page.locator('.form-warning.mimetype')).toBeHidden();
		await expect(page.locator('.form-error.filesize')).toBeHidden();
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('190 x 15');
	});

	test('a submit input of another plugin above the form does not keep the Replace button disabled', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		// The support plugin's notice: a form with a "Dismiss" submit input.
		await emr.setOption('emr_e2e_foreign_notice', 1);

		const screen = new ReplaceScreen(page);
		await screen.goto(id);

		// Precondition: the foreign input is the first submit input of the
		// document, before the Replace button, and both start as rendered.
		const foreign = page.locator('.emr-e2e-foreign-notice input[type="submit"]');
		await expect(foreign).toHaveCount(1);
		const firstSubmit = await page.evaluate(() => {
			const first = document.querySelector('input[type="submit"]') as HTMLInputElement;
			return { name: first.name, id: first.id };
		});
		expect(firstSubmit).toEqual({ name: 'dismiss', id: '' });
		await expect(foreign).toBeEnabled();
		await expect(screen.submit).toBeDisabled();

		const upload = await emr.generatedFile(640, 480, { name: 'emr-e2e-foreign-notice.jpg' });
		await screen.fileInput.setInputFiles(upload);
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('640 x 480');
		await expect(screen.submit).toBeEnabled();
		await expect(foreign).toBeEnabled();

		// A file the size check refuses disables the Replace button again, and only it.
		const max = await page.evaluate(() => Number((window as unknown as { emr_options: { maxfilesize: number } }).emr_options.maxfilesize));
		expect(max).toBeGreaterThan(0);
		expect(max).toBeLessThan(64 * 1024 * 1024);
		await screen.fileInput.setInputFiles(paddedJpeg(upload, max + 1, 'emr-e2e-foreign-too-big.jpg'));
		await expect(page.locator('.form-error.filesize')).toBeVisible();
		await expect(screen.submit).toBeDisabled();
		await expect(foreign).toBeEnabled();

		// The whole journey works with the notice on the screen.
		await screen.chooseFile(upload);
		await submitReplace(screen);
		await expectSuccessThenRedirect(page, id);
		const after = await emr.attachment(id);
		expect(after.metadata && after.metadata.width).toBe(640);
	});

	/**
	 * Defect: views/screen.php has two `.form-warning.filetype` elements, the
	 * box above the previews and a paragraph under "Just replace the file".
	 * js/emr_admin.js (warningFileType) shows only the first one, so the
	 * paragraph never appears. Fixed when both are visible on a type
	 * mismatch: the last assertion then fails and flips to toBeVisible().
	 */
	test('the file type warning under the replace option stays hidden on a type mismatch pinned_for_deferred_fix', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);

		const warnings = page.locator('.form-warning.filetype');
		await expect(warnings).toHaveCount(2);
		const second = page.locator('p.form-warning.filetype');
		await expect(second).toHaveCount(1);
		await expect(second).toContainText('If you replace the file with a different filetype');

		await screen.chooseFile(fixtureFile('codeispoetry.png'));
		// The first warning proves the mismatch was detected.
		await expect(page.locator('div.form-warning.filetype')).toBeVisible();
		await expect(second).toBeHidden();
	});
});

test.describe('Replace: replace_and_search mode', () => {
	test('a different file name renames the file and rewrites the links in a post', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);
		const postBefore = await emr.postContent(emr.seed.post_id);
		expect(postBefore.content).toContain('/emr-seed.jpg');
		expect(postBefore.content).toContain('/emr-seed-300x225.jpg');

		const upload = await emr.generatedFile(640, 480, { name: 'emr-e2e-renamed.jpg' });
		const screen = new ReplaceScreen(page);
		await screen.goto(id);
		// The location option is shown only for replace_and_search.
		await expect(page.locator('.location_option')).toHaveClass(/hidden/);
		await screen.replaceType('replace_and_search').check();
		await expect(page.locator('.location_option')).not.toHaveClass(/hidden/);
		await screen.chooseFile(upload);
		await submitReplace(screen);
		await expectSuccessThenRedirect(page, id);

		const after = await emr.attachment(id);
		expect(after.attached_file).toBe(before.attached_file.replace('emr-seed.jpg', 'emr-e2e-renamed.jpg'));
		expect(after.file_exists).toBe(true);
		expect(after.title).toBe('emr-e2e-renamed');
		expect(after.url).toMatch(/\/emr-e2e-renamed\.jpg$/);
		expect(after.guid).toBe(after.url);
		expect(after.metadata && after.metadata.width).toBe(640);

		const post = await emr.postContent(emr.seed.post_id);
		expect(post.content).toContain(after.url);
		expect(post.content).toContain(after.url.replace('.jpg', '-300x225.jpg'));
		expect(post.content).not.toContain('emr-seed');

		// The old file is gone from disk.
		expect((await fetchBytes(page.request, before.url)).status).toBe(404);
		const served = await fetchBytes(page.request, after.url);
		expect(served.status).toBe(200);
		expect(served.body.equals(upload.buffer)).toBe(true);
	});

	test('a new location moves the file into that folder', async ({ page, emr }) => {
		const id = emr.seed.attachment_id;
		const before = await emr.attachment(id);
		const upload = await emr.generatedFile(640, 480, { name: 'emr-e2e-moved.jpg' });

		const screen = new ReplaceScreen(page);
		await screen.goto(id);
		await screen.replaceType('replace_and_search').check();
		// Default: the current upload sub directory (year/month).
		await expect(screen.locationDir).toHaveValue(/^\d{4}\/\d{2}$/);
		await screen.newLocation.check();
		await screen.locationDir.fill('emr-e2e-moved/sub');
		await screen.chooseFile(upload);
		await submitReplace(screen);
		await expectSuccessThenRedirect(page, id);

		const after = await emr.attachment(id);
		expect(after.attached_file).toBe('emr-e2e-moved/sub/emr-e2e-moved.jpg');
		expect(after.file).toMatch(/\/wp-content\/uploads\/emr-e2e-moved\/sub\/emr-e2e-moved\.jpg$/);
		expect(after.file_exists).toBe(true);
		expect(after.url).toMatch(/\/wp-content\/uploads\/emr-e2e-moved\/sub\/emr-e2e-moved\.jpg$/);
		expect(after.metadata && after.metadata.file).toBe('emr-e2e-moved/sub/emr-e2e-moved.jpg');

		const post = await emr.postContent(emr.seed.post_id);
		expect(post.content).toContain(after.url);
		expect(post.content).not.toContain('emr-seed');
		expect((await fetchBytes(page.request, before.url)).status).toBe(404);
		expect((await fetchBytes(page.request, after.url)).status).toBe(200);

		// The location is remembered for the next replace screen.
		await screen.goto(id);
		await expect(screen.replaceType('replace_and_search')).toBeChecked();
		await expect(screen.newLocation).toBeChecked();
		await expect(screen.locationDir).toHaveValue('emr-e2e-moved/sub');
	});
});

test.describe('Replace: client-side size check', () => {
	/** The upload limit js/emr_admin.js checks against (emr_options.maxfilesize). */
	async function maxFileSize(page: import('@playwright/test').Page): Promise<number> {
		const max = await page.evaluate(() => Number((window as unknown as { emr_options: { maxfilesize: number } }).emr_options.maxfilesize));
		expect(max, 'wp_max_upload_size() as localised').toBeGreaterThan(0);
		// A file one byte over the limit is built in memory: keep it sane.
		expect(max).toBeLessThan(64 * 1024 * 1024);
		return max;
	}

	test('a file over the upload limit chosen in the file input is refused with the size message', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);
		const max = await maxFileSize(page);
		const big = paddedJpeg(await emr.generatedFile(400, 300), max + 1, 'emr-e2e-too-big.jpg');

		await screen.fileInput.setInputFiles(big);
		const sizeError = page.locator('.form-error.filesize');
		await expect(sizeError).toBeVisible();
		await expect(sizeError.locator('.fn')).toHaveText('emr-e2e-too-big.jpg');
		await expect(sizeError).toContainText('exceeds the maximum upload size for this site');
		// The input is cleared and the form cannot be submitted.
		await expect(screen.fileInput).toHaveValue('');
		await expect(screen.submit).toBeDisabled();
		await expect(screen.uploadPreview).toHaveClass(/not_image/);

		// A file exactly at the limit is accepted.
		const fits = paddedJpeg(await emr.generatedFile(400, 300), max, 'emr-e2e-fits.jpg');
		await screen.chooseFile(fits);
		await expect(sizeError).toBeHidden();
		await expect(screen.uploadPreview).toHaveClass(/is_image/);
	});

	test('a dropped file goes through the same checks as the file input', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);
		const max = await maxFileSize(page);

		/** Drop `file` on the drop area, as a browser drag and drop does. */
		async function drop(file: { name: string; mimeType: string; buffer: Buffer }): Promise<void> {
			const dataTransfer = await page.evaluateHandle(
				({ base64, name, type }) => {
					const bytes = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
					const transfer = new DataTransfer();
					transfer.items.add(new File([bytes], name, { type }));
					return transfer;
				},
				{ base64: file.buffer.toString('base64'), name: file.name, type: file.mimeType },
			);
			await page.locator('#emr-drop-area').dispatchEvent('drop', { dataTransfer });
		}

		// Too big: refused like through the input.
		await drop(paddedJpeg(await emr.generatedFile(400, 300), max + 1, 'emr-e2e-dropped-big.jpg'));
		const sizeError = page.locator('.form-error.filesize');
		await expect(sizeError).toBeVisible();
		await expect(sizeError.locator('.fn')).toHaveText('emr-e2e-dropped-big.jpg');
		await expect(screen.submit).toBeDisabled();

		// A valid drop: preview with dimensions, submit enabled.
		await drop(await emr.generatedFile(320, 200, { name: 'emr-e2e-dropped.jpg' }));
		await expect(sizeError).toBeHidden();
		await expect(screen.submit).toBeEnabled();
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('320 x 200');
		await expect(page.locator('#emr-drop-area-active')).toHaveCount(0);
	});
});

test.describe('Replace: upload prefilter', () => {
	const SCRIPT = '<script>alert(1)</script>';
	const dirtySvg = () => ({
		name: 'emr-e2e-dirty.svg',
		mimeType: 'image/svg+xml',
		buffer: Buffer.from(
			`<svg xmlns="http://www.w3.org/2000/svg" width="64" height="48" viewBox="0 0 64 48">${SCRIPT}<rect width="64" height="48" fill="#a27"/></svg>`,
		),
	});

	test('an SVG a prefilter sanitizes passes the type check and is stored sanitized', async ({ page, emr, request }) => {
		// Set first: the stand-in also makes SVG an allowed type for the fixture upload.
		await emr.setOption('emr_e2e_svg_sanitizer', 'sanitize');
		const svg = await emr.uploadFixture('test-vector.svg', { as: 'emr-e2e-prefilter.svg' });
		const before = await fetchBytes(request, svg.url);
		expect(before.body.toString()).toContain('fill="#2a7"');

		const screen = new ReplaceScreen(page);
		await screen.goto(svg.id);
		await screen.chooseFile(dirtySvg());
		await submitReplace(screen);

		// The sanitizer's type check only approves the file its prefilter
		// cleaned: reaching the success screen means the prefilter ran first.
		await expectSuccessThenRedirect(page, svg.id);

		const after = await emr.attachment(svg.id);
		expect(after.mime).toBe('image/svg+xml');
		expect(after.file).toBe(svg.file);
		const stored = (await fetchBytes(request, `${after.url}?t=${Date.now()}`)).body.toString();
		expect(stored).toContain('fill="#a27"');
		expect(stored, 'the stored file is the sanitized one').not.toContain('<script');
	});

	test('an SVG the prefilter refuses ends on the error screen and leaves the attachment alone', async ({ page, emr, request }) => {
		// Set first: the stand-in also makes SVG an allowed type for the fixture upload.
		await emr.setOption('emr_e2e_svg_sanitizer', 'reject');
		const svg = await emr.uploadFixture('test-vector.svg', { as: 'emr-e2e-refused.svg' });
		const before = await emr.attachment(svg.id);

		const screen = new ReplaceScreen(page);
		await screen.goto(svg.id);
		await screen.chooseFile(dirtySvg());
		await submitReplace(screen);

		const error = new ErrorScreen(page);
		await expect(error.title).toBeVisible();
		// The prefilter's error is honoured (the upload error), not passed
		// over to end as a file type refusal (the security message).
		await expect(error.message).toHaveText('Updating the WordPress attachment failed');
		// With the reason the prefilter gave, so the user sees which rule refused the file.
		await expect(error.description).toHaveText(
			'Handle upload filter reported error. This might be caused by other plugins or themes : This SVG could not be safely imported.',
		);

		const after = await emr.attachment(svg.id);
		expect(after.file).toBe(before.file);
		expect(after.post_modified).toBe(before.post_modified);
		const stored = (await fetchBytes(request, `${after.url}?t=${Date.now()}`)).body.toString();
		expect(stored).toContain('fill="#2a7"');
	});

	test('a prefilter that verifies the nonce of the core upload form accepts the replace form', async ({ page, emr, request }) => {
		// The fixture upload does not come from a form: it is made under
		// 'sanitize', and the nonce check is switched on for the replace only.
		await emr.setOption('emr_e2e_svg_sanitizer', 'sanitize');
		const svg = await emr.uploadFixture('test-vector.svg', { as: 'emr-e2e-nonce.svg' });
		await emr.setOption('emr_e2e_svg_sanitizer', 'nonce');

		const screen = new ReplaceScreen(page);
		await screen.goto(svg.id);
		// The field core's upload form posts, which the stand-in verifies as SVG Support does.
		await expect(page.locator('form input[name="_wpnonce"]')).toHaveCount(1);
		await screen.chooseFile(dirtySvg());
		await submitReplace(screen);

		// Without a valid media-form nonce the stand-in refuses the file and
		// the request ends on the error screen.
		await expectSuccessThenRedirect(page, svg.id);

		const after = await emr.attachment(svg.id);
		expect(after.file).toBe(svg.file);
		const stored = (await fetchBytes(request, `${after.url}?t=${Date.now()}`)).body.toString();
		expect(stored).toContain('fill="#a27"');
	});

	test('a chosen file smaller than the pane is centered in it at its own size, under the title', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);
		// 321 x 123, smaller than the pane in both directions.
		await screen.chooseFile(fixtureFile('test-vector.svg'));

		const pane = screen.uploadPreview;
		const image = pane.locator('img');
		await expect
			.poll(() => image.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth === 321), { message: 'the chosen file renders' })
			.toBe(true);
		await expect(pane).toHaveClass(/is_image/);
		// The stylesheet places it; the script sets no inline size or position.
		expect(await image.getAttribute('style')).toBeNull();

		const box = await pane.evaluate((el) => {
			const p = el.getBoundingClientRect();
			const i = el.querySelector('img')!.getBoundingClientRect();
			return {
				width: i.width,
				height: i.height,
				dx: i.left + i.width / 2 - (p.left + p.width / 2),
				dy: i.top + i.height / 2 - (p.top + p.height / 2),
			};
		});
		expect(box.width).toBe(321);
		expect(box.height).toBe(123);
		expect(Math.abs(box.dx), 'centered horizontally').toBeLessThanOrEqual(1);
		expect(Math.abs(box.dy), 'centered vertically').toBeLessThanOrEqual(1);

		// The title and the size stay readable; the invitation text gives way to the image.
		await expect(pane.locator('.upload-title')).toBeVisible();
		await expect(pane.locator('.textlayer')).toHaveText('321 x 123');
		await expect(pane.locator('.drag-and-drop-title span')).toBeHidden();
		// The pane still opens the file dialog.
		await expect(pane.locator('.drag-and-drop-title')).toBeVisible();
	});

	test('the warnings are switched with the hidden attribute and the scripts set no inline style', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);

		// As printed by the view: hidden, before any script decision.
		const typeWarning = page.locator('div.form-warning.filetype');
		const mimeWarning = page.locator('.form-warning.mimetype');
		const sizeError = page.locator('.form-error.filesize');
		for (const box of [typeWarning, mimeWarning, sizeError]) {
			await expect(box).toHaveAttribute('hidden', '');
			await expect(box).toBeHidden();
		}

		// A jpg replaced by an svg: another type, and one WordPress does not allow.
		await screen.chooseFile(fixtureFile('test-vector.svg'));
		await expect(typeWarning).toBeVisible();
		await expect(mimeWarning).toBeVisible();
		await expect(typeWarning).not.toHaveAttribute('hidden', '');
		await expect(sizeError).toBeHidden();

		// A matching file takes the warnings away again.
		await screen.chooseFile(await emr.generatedFile(320, 240, { name: 'emr-e2e-no-inline.jpg' }));
		await expect(typeWarning).toBeHidden();
		await expect(mimeWarning).toBeHidden();
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('320 x 240');
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveCSS('opacity', '1');

		// Nothing on the screen carries an inline style, the preview panes included.
		const styled = await page.locator('.emr_upload_form [style]').evaluateAll((els) => els.map((el) => el.className));
		expect(styled).toEqual([]);
	});
	test('a document shows its name in both panes, and a chosen file takes the place of the upload text', async ({ page, emr }) => {
		const xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
		const current = await emr.uploadFixture('test-sheet.xlsx', { as: 'plan-november.xlsx' });
		const screen = new ReplaceScreen(page);
		await screen.goto(current.id);
		const invitation = screen.uploadPreview.locator('.drag-and-drop-title span');
		const iconBottom = async (pane: Locator) => {
			const box = await pane.locator('.dashicons').boundingBox();
			return box!.y + box!.height;
		};

		// Before: the current file by name and size; the upload text under the icon, not across it.
		await expect(screen.currentPreview.locator('.textlayer')).toHaveText('plan-november.xlsx');
		await expect(screen.currentPreview.locator('.textlayer')).toBeVisible();
		await expect(screen.currentPreview.locator('.image_size')).toBeVisible();
		await expect(screen.currentPreview.locator('.image_size')).not.toHaveText('');
		await expect(invitation).toBeVisible();
		expect((await invitation.boundingBox())!.y).toBeGreaterThanOrEqual(await iconBottom(screen.uploadPreview));
		await expect(screen.uploadPreview.locator('.textlayer')).toBeHidden();
		await expect(screen.uploadPreview.locator('.image_size')).toHaveText('');
		await expect(screen.uploadPreview).not.toHaveClass(/is-selected/);
		const idle = await screen.uploadPreview.evaluate((el) => getComputedStyle(el).borderTopColor);

		// After: the chosen file by name and size, no upload text, a marked pane.
		await screen.fileInput.setInputFiles({ ...fixtureFile('test-sheet.xlsx'), name: 'plan-december.xlsx', mimeType: xlsx });
		await expect(screen.uploadPreview).toHaveClass(/is-selected/);
		await expect(screen.uploadPreview.locator('.textlayer')).toHaveText('plan-december.xlsx');
		await expect(screen.uploadPreview.locator('.textlayer')).toBeVisible();
		expect((await screen.uploadPreview.locator('.textlayer').boundingBox())!.y).toBeGreaterThanOrEqual(await iconBottom(screen.uploadPreview));
		await expect(screen.uploadPreview.locator('.image_size')).toBeVisible();
		await expect(screen.uploadPreview.locator('.image_size')).toHaveText(/^\d+\.\d\d\s+B$/);
		await expect(invitation).toBeHidden();
		await expect(screen.uploadPreview.locator('.drag-and-drop-title'), 'the click layer stays').toBeVisible();
		expect(await screen.uploadPreview.evaluate((el) => getComputedStyle(el).borderTopColor)).not.toBe(idle);
		await expect(screen.currentPreview.locator('.textlayer')).toHaveText('plan-november.xlsx');
		await expect(screen.submit).toBeEnabled();
	});

	test('a chosen image marks the New pane as well', async ({ page, emr }) => {
		const screen = new ReplaceScreen(page);
		await screen.goto(emr.seed.attachment_id);
		await expect(screen.uploadPreview).not.toHaveClass(/is-selected/);

		await screen.fileInput.setInputFiles(await emr.generatedFile(320, 200, { format: 'png', name: 'new.png' }));

		await expect(screen.uploadPreview).toHaveClass(/is-selected/);
		await expect(screen.uploadPreview).toHaveClass(/is_image/);
	});

});
