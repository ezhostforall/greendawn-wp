import { expect, test } from '@playwright/test';

test('Guide aliases redirect directly and preserve attribution, without exposing hidden Guides', async ({ request }) => {
	const response = await request.get('/guides/template-guide-1/?utm_source=ads&gclid=route-check', { maxRedirects: 0 });
	expect(response.status()).toBe(301);
	const url = new URL(response.headers().location!);
	expect(url.pathname).toBe('/guidance/template-guide-1/');
	expect(url.search).toBe('?utm_source=ads&gclid=route-check');
	expect((await request.get(url.href, { maxRedirects: 0 })).status()).toBe(200);
	for (const slug of ['template-guide-13', 'template-guide-14', 'template-guide-15', 'missing-guide']) {
		expect((await request.get(`/guides/${slug}/`, { maxRedirects: 0 })).status()).not.toBe(301);
	}
	expect((await request.post('/guides/template-guide-1/', { data: 'test', maxRedirects: 0 })).status()).not.toBe(301);
});

test('renamed Posts page supplies its heading, pagination, return links and exact legacy redirects', async ({ page, context, baseURL, request }) => {
	await context.addCookies([{ name: 'gd_test_insights', value: '1', url: baseURL! }]);
	for (const width of [393, 834, 1440]) {
		await page.setViewportSize({ width, height: 950 });
		await page.goto('/insights/');
		await expect(page.locator('.blog-index h1')).toHaveText('Insights');
		await expect(page.locator('.blog-index h1 em')).toHaveCount(0);
		expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(width);
	}
	await page.locator('.pagination').getByRole('link', { name: /next/i }).click();
	await expect(page).toHaveURL(/\/insights\/page\/2\/$/);
	await expect(page.locator('.blog-index h1')).toHaveText('Insights');
	await page.goto('/category/guides/');
	await expect(page.getByRole('link', { name: 'All articles', exact: true })).toHaveAttribute('href', /\/insights\/$/);
	for (const [old, target] of [['/blog/', '/insights/'], ['/blog/page/2/', '/insights/page/2/']]) {
		const response = await context.request.get(`${old}?utm_source=retained&msclkid=route-check`, { maxRedirects: 0 });
		expect(response.status()).toBe(301);
		const url = new URL(response.headers().location!);
		expect(url.pathname).toBe(target);
		expect(url.searchParams.get('msclkid')).toBe('route-check');
	}
	// Without a rename, the original Posts index must remain a normal 200.
	expect((await request.get('/blog/', { maxRedirects: 0 })).status()).toBe(200);
});

test('category-based native blog URLs coexist with the Guidance CPT', async ({ page, context, baseURL }) => {
	await context.addCookies([
		{ name: 'gd_test_category_routes', value: '1', url: baseURL! },
		{ name: 'gd_test_insights', value: '1', url: baseURL! },
	]);
	for (const path of ['/guides/template-guide-2/', '/editorial/route-native-editorial/']) {
		const response = await page.goto(path);
		expect(response?.status()).toBe(200);
		await expect(page.locator('main')).toContainText('Retained native blog content.');
		await expect(page.locator('.greendawn-guide')).toHaveCount(0);
	}
	await page.goto('/guides/');
	await expect(page.locator('main h1')).toHaveText('Guides');
	await expect(page.getByRole('navigation', { name: 'Article categories' }).getByRole('link', { name: 'Guides', exact: true })).toHaveAttribute('aria-current', 'page');
	await page.goto('/guidance/template-guide-2/');
	await expect(page.locator('.greendawn-guide')).toBeVisible();
});
