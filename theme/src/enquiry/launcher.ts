import './lead-capture.css';
import type { CampaignTimeline } from '../scripts/campaign-phase';

export type LeadIntent = 'ev-charging' | 'power' | 'solar-battery' | 'aftercare' | 'unsure';
const intents: readonly LeadIntent[] = ['ev-charging', 'power', 'solar-battery', 'aftercare', 'unsure'];

export interface DrawerCampaign extends CampaignTimeline {
	id: number;
	drawer_title: string;
	drawer_copy: string;
	late_drawer: string;
	drawer_cta: string;
	drawer_context: string;
}

export interface LeadConfig {
	formId: number;
	campaigns?: { featured: DrawerCampaign | []; current: DrawerCampaign | [] };
	charger?: { id: number; title: string; url: string; slug?: string } | [];
	choices: Record<string, Record<string, string>>;
	privacyUrl: string;
	phone: string;
	phoneUrl: string;
	source: string;
	fallbackUrl: string;
}

const component = document.querySelector<HTMLElement>('[data-lead-capture]');
const transport = component?.querySelector<HTMLFormElement>('[data-lead-transport] form');
const mount = component?.querySelector<HTMLElement>('[data-lead-react]');

if (component && transport && mount && typeof HTMLDialogElement !== 'undefined') {
	try {
		const config = JSON.parse(component.dataset.config ?? '{}') as LeadConfig;
		if (!Number.isInteger(config.formId) || !config.choices?.intent) throw new Error('Invalid callback configuration');
		let application: Awaited<ReturnType<typeof initialise>> | undefined;
		let loading: Promise<Awaited<ReturnType<typeof initialise>>> | undefined;
		const lifecycle = new AbortController();
		async function initialise() {
			const { mountLeadCapture } = await import('./mount');
			if (lifecycle.signal.aborted) throw new Error('Page has closed');
			return mountLeadCapture(mount!, transport!, config);
		}
		const ready = (): boolean => 'wpcf7' in transport;
		const launcher = component.querySelector<HTMLButtonElement>('.lead-capture__launcher');
		const reveal = (): void => { if (launcher && ready()) launcher.hidden = false; };
		if (document.readyState === 'complete') reveal();
		else window.addEventListener('load', reveal, { once: true, signal: lifecycle.signal });
		if (launcher && window.visualViewport) {
			const viewport = window.visualViewport;
			const syncKeyboard = (): void => {
				const editing = document.activeElement?.matches('input, textarea, [contenteditable="true"]');
				const keyboard = editing && viewport.scale === 1 && viewport.height + 150 < window.innerHeight;
				launcher.toggleAttribute('data-lead-keyboard', Boolean(keyboard));
			};
			const options = { signal: lifecycle.signal };
			viewport.addEventListener('resize', syncKeyboard, options);
			window.addEventListener('resize', syncKeyboard, options);
			window.addEventListener('pageshow', syncKeyboard, options);
			document.addEventListener('focusin', syncKeyboard, options);
			document.addEventListener('focusout', () => queueMicrotask(syncKeyboard), options);
			syncKeyboard();
		}

		document.addEventListener('click', (event) => {
			const trigger = event.target instanceof Element ? event.target.closest<HTMLElement>('[data-lead-capture-open]') : null;
			if (!trigger || !ready() || event.defaultPrevented || (event instanceof MouseEvent && (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey))) return;
			event.preventDefault();
			trigger.setAttribute('aria-busy', 'true');
			loading ??= initialise();
			void loading.then((app) => {
				application = app;
				if (lifecycle.signal.aborted || !trigger.isConnected) return;
				const mobile = trigger.closest('.primary-nav');
				const toggle = document.querySelector<HTMLElement>('[data-nav-toggle]');
				if (mobile && toggle?.getAttribute('aria-expanded') === 'true') toggle.click();
				const popupLink = trigger.closest('[data-gd-campaign-popup]')
					? document.querySelector<HTMLElement>('[data-gd-campaign-bar-link], .lead-capture__launcher') : null;
				const intent = intents.find(value => value === trigger.dataset.leadIntent && Object.hasOwn(config.choices.intent ?? {}, value));
				app.open((mobile && toggle ? toggle : popupLink) ?? trigger, trigger.dataset.leadEntryPoint ?? 'floating-launcher', Number(trigger.dataset.leadCampaign ?? 0), intent);
			}).catch(() => {
				loading = undefined;
				if (lifecycle.signal.aborted) return;
				if (trigger instanceof HTMLAnchorElement) window.location.assign(trigger.href);
				else window.location.assign(config.fallbackUrl);
			}).finally(() => trigger.removeAttribute('aria-busy'));
		}, { signal: lifecycle.signal });
		window.addEventListener('pagehide', (event) => {
			application?.close();
			if (!event.persisted) {
				lifecycle.abort();
				application?.destroy();
			}
		}, { signal: lifecycle.signal });
	} catch {
		// Ordinary enquiry anchors remain usable if configuration cannot be read.
	}
}
