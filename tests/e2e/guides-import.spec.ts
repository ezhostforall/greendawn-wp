import { expect, test } from '@playwright/test';
import path from 'node:path';

test('a reviewed migration redirect preserves advertising and UTM query parameters', async ({ page, request, baseURL }) => {
	await page.context().addCookies([{ name: 'gd_test_import_redirect', value: '1', url: baseURL! }]);
	const response = await request.get('/legacy-import-guide/?utm_source=ads&gclid=Import-Redirect', {
		maxRedirects: 0, headers: { Cookie: 'gd_test_import_redirect=1' },
	});
	expect(response.status()).toBe(301);
	const location = new URL(response.headers().location!);
	expect(location.pathname).toBe('/guides/template-guide-1/');
	expect(location.searchParams.get('gclid')).toBe('Import-Redirect');
	expect(location.searchParams.get('utm_source')).toBe('ads');
	await page.goto('/legacy-import-guide/?utm_source=ads&gclid=Import-Redirect');
	await expect(page.locator('main h1')).toHaveText('Template site power guide');
});

test('the administrator can preflight and stage real WXR drafts while the existing hub stays unchanged', async ({ page, baseURL }) => {
	test.skip(baseURL !== 'http://localhost:8080', 'Import credentials and content are restricted to the disposable fixture.');
	test.setTimeout(60_000);
	await page.goto('/wp-login.php');
	await page.locator('#user_login').fill('admin'); await page.locator('#user_pass').fill('local-test-only');
	await page.locator('#wp-submit').click(); await page.waitForURL('**/wp-admin/**');
	// SCF is intentionally off for the public-browser baseline; enable it in this editor context only.
	await page.context().addCookies([{ name: 'gd_test_scf', value: '1', url: baseURL! }]);
	await page.goto('/guides/');
	const previousCards = await page.locator('.gd-guides-results .gd-guide-card').evaluateAll(links => links.map(link => link.getAttribute('href')));
	expect(previousCards.length).toBeGreaterThan(0);
	await page.goto('/wp-admin/tools.php?page=greendawn-guides-import');
	await expect(page.getByRole('heading', { name: 'Greendawn Guides Import', exact: true })).toBeVisible();
	await page.getByLabel('Pilot or full WXR package').setInputFiles(path.resolve('content/guides/import/Greendawn_Guides_Pilot.xml'));
	await page.getByRole('button', { name: 'Run read-only preflight', exact: true }).click();
	await expect(page.getByText('blocked', { exact: true }).first()).toBeVisible();
	const hubRow = page.locator('tr').filter({ has: page.locator('code', { hasText: 'hub:guides' }) });
	const owner = await hubRow.locator('a[href*="post.php"]').first().getAttribute('href');
	const id = new URL(owner!).searchParams.get('post'); expect(id).toBeTruthy();
	await hubRow.locator('input[name="mapping[hub:guides]"]').fill(id!);
	await page.getByRole('button', { name: 'Preflight these record mappings', exact: true }).click();
	await expect(page.getByText('prepared', { exact: true }).first()).toBeVisible();
	const batchUrl = page.url();
	await page.getByRole('link', { name: 'Open WordPress Import', exact: true }).click();
	await page.locator('input[type="file"]').setInputFiles(path.resolve('content/guides/import/Greendawn_Guides_Pilot.xml'));
	await page.getByRole('button', { name: 'Upload file and import', exact: true }).click();
	await expect(page.locator('select[name="user_map[0]"]')).toBeVisible();
	const option = await page.locator('select[name="user_map[0]"] option').filter({ hasText: 'admin' }).first().getAttribute('value');
	await page.locator('select[name="user_map[0]"]').selectOption(option!);
	await page.getByRole('button', { name: 'Submit', exact: true }).click();
	await expect(page.getByText('Guides drafts are staged.', { exact: false })).toBeVisible();
	await page.goto(batchUrl);
	await expect(page.getByText('imported', { exact: true }).first()).toBeVisible();
	await expect(page.getByRole('button', { name: 'Finalise reviewed batch', exact: true })).toBeVisible();
	await page.goto('/guides/');
	await expect(page.locator('main h1')).toHaveText('EV charging guides for businesses');
	await expect(page.locator('.gd-guides-results .gd-guide-card')).toHaveCount(previousCards.length);
	expect(await page.locator('.gd-guides-results .gd-guide-card').evaluateAll(links => links.map(link => link.getAttribute('href')))).toEqual(previousCards);
});
