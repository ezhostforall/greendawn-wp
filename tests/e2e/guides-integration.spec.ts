import { expect, test, type Page } from '@playwright/test';
import { mockComplianz } from './helpers/complianz';

type Entity = { '@type'?: string | string[]; '@id'?: string; [key: string]: unknown };
type AnalysisWindow = Window & { wp: { hooks: { applyFilters(name: string, value: string): string } }; RankMathACFAnalysis?: object };
const paths = ['/guidance/', '/guidance/template-guide-1/', '/template-region/'] as const;
async function seo(page: Page, baseURL: string | undefined, editor = false) {
	await page.context().addCookies([{ name: 'gd_test_rankmath', value: '1', url: baseURL! }, ...(editor ? [{ name: 'gd_test_scf', value: '1', url: baseURL! }] : [])]);
}
async function graph(page: Page): Promise<Entity[]> {
	await expect(page.locator('script.rank-math-schema')).toHaveCount(1);
	return JSON.parse(await page.locator('script.rank-math-schema').innerText())['@graph'];
}
const hasType = (entity: Entity, type: string) => [entity['@type']].flat().includes(type);
async function contact(page: Page) {
	const drawer = page.getByRole('dialog', { name: 'Request a callback' });
	await drawer.getByRole('textbox', { name: 'First name', exact: true }).fill('Guide visitor');
	await drawer.getByRole('textbox', { name: 'Telephone number' }).fill('0121 555 0148');
	await drawer.getByRole('textbox', { name: 'Company name' }).fill('Guide Test Company');
	await drawer.getByRole('textbox', { name: 'Email', exact: true }).fill('guide-integration@example.test');
	await drawer.getByRole('radio', { name: 'Tomorrow', exact: true }).check();
	return drawer;
}
async function reachContact(page: Page) {
	await expect(page.locator('.lead-capture__launcher')).toBeVisible();
	await page.locator('main .gd-cta-band [data-lead-capture-open]').click();
	const drawer = page.getByRole('dialog', { name: 'Request a callback' });
	await drawer.getByRole('button', { name: 'Fleet / depot', exact: true }).click();
	await drawer.getByRole('button', { name: 'Planning a project', exact: true }).click();
	await drawer.getByRole('button', { name: 'Skip for now', exact: true }).click();
	return drawer;
}

test('real Rank Math supplies one corporate graph for each reading template', async ({ page, baseURL }) => {
	await seo(page, baseURL);
	for (const [path, type] of [[paths[0], 'CollectionPage'], [paths[1], 'Article'], [paths[2], 'Service']] as const) {
		await page.goto(path);
		const entities = await graph(page);
		await expect(page.locator('meta[name="twitter:creator"]')).toHaveAttribute('content', '@greendawn-test');
		await expect(page.locator('head')).not.toContainText('personal-editor-test');
		expect(await page.locator('head').innerHTML()).not.toContain('personal-editor-test');
		expect(entities.filter(entity => hasType(entity, type))).toHaveLength(1);
		expect(entities.filter(entity => hasType(entity, 'WebSite'))).toHaveLength(1);
		expect(entities.filter(entity => hasType(entity, 'Organization'))).toHaveLength(1);
		expect(entities.some(entity => hasType(entity, 'Person') || hasType(entity, 'BlogPosting') || hasType(entity, 'Product'))).toBe(false);
		const primary = entities.find(entity => hasType(entity, type))!;
		if (type === 'Article') {
			expect(primary.author).toMatchObject({ name: 'Greendawn Power Limited' });
			expect(primary.publisher).toEqual(primary.author);
			expect(primary.citation).toEqual(['https://www.gov.uk/']);
			expect(entities.find(entity => hasType(entity, 'WebPage'))).not.toHaveProperty('lastReviewed');
			await expect(page.locator('.breadcrumbs a[href$="/guidance/"], .rank-math-breadcrumb a[href$="/guidance/"]')).toHaveCount(1);
		}
		if (type === 'Service') {
			expect(primary.areaServed).toEqual({ '@type': 'AdministrativeArea', name: 'Midlands' });
			expect(primary).not.toHaveProperty('address'); expect(primary).not.toHaveProperty('offers');
		}
		await expect(page.locator('link[rel="canonical"]')).toHaveCount(1);
		await expect(page.locator('meta[property="og:image"]').first()).toHaveAttribute('content', /guide-template-engineers/);
	}
});

test('SEO overrides, genuine review dates and filtered-hub restrictions retain native Rank Math behaviour', async ({ page, baseURL }) => {
	await seo(page, baseURL);
	await page.goto('/guidance/template-guide-2/');
	await expect(page.locator('meta[name="description"]')).toHaveAttribute('content', 'Manually written integration description.');
	await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', `${baseURL}/guidance/manual-canonical/`);
	const entities = await graph(page);
	expect(entities.find(entity => hasType(entity, 'WebPage'))).toHaveProperty('lastReviewed', '2026-10-01');
	expect(entities.find(entity => hasType(entity, 'Article'))?.['@id']).toBe(`${baseURL}/guidance/manual-canonical/#article`);
	for (const query of ['guide_search=power', 'guide_topic=template-power', 'guide_page=2']) {
		await page.goto(`/guidance/?${query}`);
		await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);
		// Rank Math itself suppresses the HTML canonical tag on noindex pages.
		await expect(page.locator('link[rel="canonical"]')).toHaveCount(0);
		expect((await graph(page)).find(entity => hasType(entity, 'CollectionPage'))?.url).toBe(`${baseURL}/guidance/`);
	}
});

test('plugin-absent breadcrumbs still use the real hub without introducing SEO output', async ({ page }) => {
	await page.goto('/guidance/template-guide-1/');
	await expect(page.locator('script.rank-math-schema, meta[name="description"]')).toHaveCount(0);
	await expect(page.locator('.breadcrumbs a[href$="/guidance/"], .rank-math-breadcrumb a[href$="/guidance/"]')).toHaveCount(1);
});

test('the real SCF/Rank Math analyser includes nested visible content once and refreshes edited values', async ({ page, baseURL }) => {
	test.setTimeout(60_000);
	await seo(page, baseURL, true);
	await page.goto('/wp-login.php');
	await page.locator('#user_login').fill('admin'); await page.locator('#user_pass').fill('local-test-only');
	await page.locator('#wp-submit').click(); await page.waitForURL('**/wp-admin/**');
	await page.goto('/wp-admin/edit.php?post_type=gdguide');
	await page.getByRole('link', { name: 'Template site power guide', exact: true }).click();
	await page.waitForFunction(() => !!(window as unknown as AnalysisWindow).RankMathACFAnalysis);
	const analyse = () => page.evaluate(() => (window as unknown as AnalysisWindow).wp.hooks.applyFilters('rank_math_content', ''));
	const text = await analyse();
	for (const marker of ['switchboardseeker', 'parkingwindow', 'phasebalance', 'departureenergy']) expect(text.split(marker)).toHaveLength(2);
	expect(text).toContain('<h2>Assess the existing supply</h2>');
	const body = page.locator('.acf-field[data-key="field_greendawn_guide_sections_body"] textarea').first();
	await body.fill('Changed analysis marker: liveeditorrefresh.'); await body.blur();
	await expect.poll(analyse).toContain('liveeditorrefresh');
	expect((await analyse()).split('liveeditorrefresh')).toHaveLength(2);
	// Do not save: this is editor analysis, not an edit to shared public fixtures.
	page.on('dialog', dialog => dialog.dismiss());
});

test('legacy article tracks render mixed Posts and Guides with public order and shared card styles', async ({ page }) => {
	await page.goto('/integration-mixed-articles/');
	const cards = page.locator('.gd-article-track > .gd-insight-card');
	await expect(cards.locator('h3')).toHaveText(['Template charging guide 03', 'Integration native article', 'Template site power guide']);
	await expect(page.locator('.gd-article-track .gd-guide-card')).toHaveCount(2);
	await expect(page.locator('.gd-guide-card').first()).toHaveCSS('display', 'flex');
	await expect(page.locator('.gd-article-track .gd-guide-card').first()).toHaveAttribute('href', /\/guidance\/template-guide-3\/$/);
});

test('reading CTAs preselect EV charging, preserve the same journey and clear a different project intent', async ({ page }) => {
	for (const path of paths) {
		await page.goto(path);
		const drawer = await reachContact(page);
		await drawer.getByRole('spinbutton', { name: /Estimated number of chargers/ }).fill('12');
		await drawer.getByRole('textbox', { name: /Anything else we should know/ }).fill('EV project notes');
		await page.keyboard.press('Escape');
		await page.locator('main .gd-cta-band [data-lead-capture-open]').click();
		await expect(drawer.getByRole('spinbutton', { name: /Estimated number of chargers/ })).toHaveValue('12');
		await page.keyboard.press('Escape');
		await page.locator('main .gd-cta-band [data-lead-capture-open]').evaluate(element => element.setAttribute('data-lead-intent', 'aftercare'));
		await page.locator('main .gd-cta-band [data-lead-capture-open]').click();
		await expect(drawer.getByText('What are you experiencing?', { exact: true })).toBeVisible();
		await drawer.getByRole('button', { name: 'Maintenance', exact: true }).click();
		await drawer.getByRole('button', { name: 'Something isn’t working', exact: true }).click();
		await drawer.getByRole('button', { name: 'Skip for now', exact: true }).click();
		await expect(drawer.getByRole('spinbutton', { name: /Number of chargers affected/ })).toHaveValue('');
		await expect(drawer.getByRole('textbox', { name: /Anything else we should know/ })).toHaveValue('');
	}
});

for (const marketing of [false, true]) {
	test(`Guide CF7 submission retains the existing attribution and conversion boundary (marketing ${marketing})`, async ({ page }) => {
		await mockComplianz(page, { statistics: true, marketing });
		await page.goto('/guidance/template-guide-1/?utm_source=search&utm_medium=cpc&utm_campaign=guides&gclid=Guide-Google&msclkid=Guide-Microsoft');
		await reachContact(page);
		const drawer = await contact(page);
		const submitted = page.waitForRequest(request => request.method() === 'POST' && request.url().includes('/contact-forms/') && request.url().endsWith('/feedback'));
		await drawer.getByRole('button', { name: 'Request callback', exact: true }).click();
		await expect(drawer.getByRole('heading', { name: /Thank you/ })).toBeVisible();
		const payload = (await submitted).postDataBuffer()?.toString() ?? '';
		expect(payload).toContain('ev-charging'); expect(payload).toContain('fleet-depot');
		if (marketing) { expect(payload).toContain('Guide-Google'); expect(payload).toContain('Guide-Microsoft'); }
		else { expect(payload).not.toMatch(/Guide-Google|Guide-Microsoft/); }
		const events = await page.evaluate(() => window.dataLayer?.filter(entry => entry.event === 'generate_lead') ?? []);
		expect(events).toEqual([expect.objectContaining({ cta_location: 'final-cta', gd_event_statistics: true, gd_event_marketing: marketing })]);
		expect(JSON.stringify(events)).not.toMatch(/Guide visitor|0121|example.test|Guide-Google|Guide-Microsoft/);
	});
}

test('featured notices remain global on the new templates and wait for a Guide drawer', async ({ page, baseURL }) => {
	await page.context().addCookies([{ name: 'gd_test_campaign', value: 'live', url: baseURL! }]);
	await page.clock.install({ time: new Date('2027-01-15T12:00:00Z') });
	await page.setViewportSize({ width: 393, height: 850 });
	for (const path of paths) {
		await page.goto(path);
		await expect(page.getByRole('complementary', { name: 'Featured campaign' })).toBeVisible();
		const popup = page.getByRole('dialog', { name: 'Two dates to plan around.' });
		await expect(page.locator('.lead-capture__launcher')).toBeVisible();
		await page.locator('main .gd-cta-band [data-lead-capture-open]').click();
		const drawer = page.getByRole('dialog', { name: 'Request a callback' });
		await expect(drawer.locator('.lead-capture__campaign')).toBeVisible();
		await drawer.getByRole('button', { name: 'Fleet / depot', exact: true }).click();
		await expect(drawer.locator('.lead-capture__campaign')).toBeVisible();
		await page.clock.fastForward(6100); await expect(popup).toBeHidden();
		await page.keyboard.press('Escape');
		if (path === paths[0]) { await expect(popup).toBeVisible(); await page.keyboard.press('Escape'); }
		else { await expect(popup).toBeHidden(); }
	}
	await page.context().addCookies([{ name: 'gd_test_campaign', value: 'closed', url: baseURL! }]);
	await page.clock.setSystemTime(new Date('2027-03-31T23:00:00Z'));
	for (const path of paths) {
		await page.goto(path);
		await expect(page.locator('[data-gd-campaign-popup], [data-gd-campaign-bar]')).toHaveCount(0);
		await expect(page.locator('main h1')).toBeVisible();
	}
});


test('unknown intent hints are ignored and a preselected journey can return to the normal chooser', async ({ page }) => {
	await page.goto('/guidance/template-guide-1/');
	await expect(page.locator('.lead-capture__launcher')).toBeVisible();
	const trigger = page.locator('main .gd-cta-band [data-lead-capture-open]');
	await trigger.evaluate(element => element.setAttribute('data-lead-intent', 'untrusted-value'));
	await trigger.click();
	const drawer = page.getByRole('dialog', { name: 'Request a callback' });
	await expect(drawer.getByRole('button', { name: 'EV charging', exact: true })).toBeVisible();
	await page.keyboard.press('Escape');
	await trigger.evaluate(element => element.setAttribute('data-lead-intent', 'ev-charging'));
	await trigger.click();
	await expect(drawer.getByRole('button', { name: 'Fleet / depot', exact: true })).toBeVisible();
	await drawer.getByRole('button', { name: 'Back', exact: true }).click();
	await expect(drawer.getByRole('button', { name: 'EV charging', exact: true })).toHaveAttribute('aria-pressed', 'true');
});
