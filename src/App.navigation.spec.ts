// SPDX-License-Identifier: EUPL-1.2
// Pins how the page moves between its tabs: the admin settings shell's strip,
// a settings link in the location hash, and the Discover and Sources panels
// handing the admin over to another tab.
// @spec openspec/specs/app-discovery/spec.md
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
	n: (_app: string, one: string, many: string, count: number) => (count === 1 ? one : many),
}))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, _key: string, fallback: unknown) => fallback,
}))
// The page's own template is under test; the library components are not.
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({ default: { name: 'NcCheckboxRadioSwitch', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcDialog', () => ({ default: { name: 'NcDialog', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { name: 'NcLoadingIcon', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcPasswordField', () => ({ default: { name: 'NcPasswordField', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({ default: { name: 'NcSelect', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcTextField', () => ({ default: { name: 'NcTextField', template: '<div><slot /></div>' } }))

type Call = { method: string, path: string, query: Record<string, string>, headers: Record<string, string>, body: unknown }
type Answer = { meta?: Record<string, unknown>, data?: unknown }
type Route = Answer | ((call: Call) => Answer | Promise<Answer>)

// Child components fetch their own data and are not under test; each is a stub
// whose events the page's handlers are driven through.
const stubs = Object.fromEntries([
	'AdvisoriesPanel', 'AlertsPanel', 'AppSourceBadges', 'AutoUpdateOverview', 'AutoUpdateSchedule', 'CachePanel', 'ChangelogRangePanel', 'DiscoverPanel',
	'HistoryPanel', 'InstallResultNotices', 'InstanceSettingsPanel', 'InstancesPanel', 'IntegrationsPanel', 'PinDriftBanner', 'PolicySelector',
	'PatchPolicyPanel', 'PolicyAsCodeCard', 'ApprovalCard', 'OutcomesCard', 'ProposedUpdatesPanel', 'ReadinessPanel', 'ReleaseDate', 'ServerCompatBadge', 'SuccessorsPanel', 'UpdateGroupsPanel', 'SourceOverrideField', 'SourcesPanel', 'TokensPanel', 'TrustedSourcesPanel',
	'VersionChangelog', 'DowngradeConfirmDialog', 'EnableAppDialog', 'PinDialog', 'PinOverrideDialog', 'ShaMismatchDialog',
].map((name) => [name, true]))
// The instance settings stub still draws the advisory check settings the page puts in its slot.
stubs.InstanceSettingsPanel = { name: 'InstanceSettingsPanel', props: ['cardClass'], template: '<div><slot name="afterAdvisories" /></div>' } as never

/**
 * Mounts the page with a fetch that records every call and answers the
 * longest route ("METHOD /path" before "/path") matching the path.
 *
 * @param routes path prefix (after the app's OCS base) => answer
 * @param options.attach mount into the document, for focus checks
 */
async function mountPage (routes: Record<string, Route> = {}, options: { attach?: boolean } = {}) {
	const calls: Call[] = []
	vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL, init: RequestInit = {}): Promise<Response> => {
		const url = new URL(String(input), 'http://localhost')
		const path = url.pathname.replace('/ocs/v2.php/apps/versioniq', '')
		const query = Object.fromEntries([...url.searchParams].filter(([key]) => key !== 'format'))
		const method = init.method ?? 'GET'
		const call = { method, path, query, headers: { ...(init.headers as Record<string, string>) }, body: init.body === undefined ? null : JSON.parse(String(init.body)) }
		calls.push(call)
		const keys = Object.keys(routes).sort((a, b) => b.length - a.length)
		const key = keys.find((k) => k.startsWith(`${method} `) && path.startsWith(k.slice(method.length + 1)))
			?? keys.find((k) => !k.includes(' ') && path.startsWith(k))
		const route = key === undefined ? { data: path === '/api/apps' ? { apps: [] } : {} } : routes[key]
		const answer = typeof route === 'function' ? await route(call) : route
		const body = { ocs: { meta: answer.meta ?? { status: 'ok', statuscode: 200 }, data: answer.data ?? {} } }

		return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
	}))
	const wrapper = mount(App, { global: { stubs }, attachTo: options.attach ? document.body : undefined })
	await flushPromises()

	return { wrapper, vm: wrapper.vm as unknown as Record<string, any>, calls }
}


// The shell's tabs, in the order of board VqSettings's strip; Integrations
// only with integriq, which the initial state here does not say. Alerts,
// Upgrade readiness and Artifact cache are cards of the Settings tab.
const TAB_IDS = ['apps', 'advisories', 'autoupdates', 'history', 'sources', 'tokens', 'discover', 'instances', 'settings']

/**
 * Opens a tab the way the page itself does (through the fragment) and waits
 * for the shell to follow the hash change.
 *
 * @param vm the mounted page
 * @param id the tab's id
 */
async function openTab (vm: Record<string, any>, id: string): Promise<void> {
	vm.openTab(id)
	await new Promise((resolve) => setTimeout(resolve, 0))
	await flushPromises()
}

enableAutoUnmount(afterEach)

beforeEach(() => {
	// jsdom does not implement scrolling; the page scrolls a hash anchor into view.
	Element.prototype.scrollIntoView = vi.fn()
})

afterEach(() => {
	vi.unstubAllGlobals()
	window.history.replaceState(null, '', '#')
	document.body.innerHTML = ''
})

// admin-settings-tabs: the page is one CnAdminSettingsShell; the strip, the
// keys and the fragment are the shell's, the page follows them.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-001-the-admin-page-is-one-admin-settings-shell-with-tabs
describe('App admin settings shell', () => {
	it('hands the shell its tabs in the board order, with the fleet page props', async () => {
		const { wrapper } = await mountPage()
		const shell = wrapper.findComponent({ name: 'CnAdminSettingsShell' })

		expect(shell.props('tabs').map((tab: { id: string }) => tab.id)).toEqual(TAB_IDS)
		expect(shell.props('tabs').map((tab: { label: string }) => tab.label)).toEqual(['Apps', 'Security advisories', 'Automatic updates', 'History', 'Sources', 'Tokens', 'Discover', 'Environments', 'Settings'])
		expect([shell.props('look'), shell.props('tabsVariant'), shell.props('tabInFragment'), shell.props('lazyTabs'), shell.props('showReimport'), shell.props('appId')])
			.toEqual(['board', 'underline', true, true, false, 'versioniq'])
	})

	// Board VqSettings draws a count behind Apps, Beveiligingsadviezen and Automatische updates; none for zero.
	it('counts the installed apps, the apps with an open advisory and the planned updates on their tabs', async () => {
		const { wrapper, vm } = await mountPage()
		const shell = wrapper.findComponent({ name: 'CnAdminSettingsShell' })
		const counts = () => Object.fromEntries(shell.props('tabs').map((tab: { id: string, count: number | null }) => [tab.id, tab.count]))

		expect(counts()).toMatchObject({ apps: null, advisories: null, autoupdates: null, history: null })

		vm.apps = [{ id: 'deck', label: 'Deck' }, { id: 'mail', label: 'Mail' }, { id: 'forms', label: 'Forms' }]
		vm.advisories = {
			deck: { appId: 'deck', state: 'advisory-available' },
			mail: { appId: 'mail', state: 'pinned-to-vulnerable' },
			forms: { appId: 'forms', state: 'none' },
		}
		vm.policies = {
			deck: { appId: 'deck', level: 'all', plan: { state: 'planned' } },
			mail: { appId: 'mail', level: 'all', plan: { state: 'pinned' } },
			forms: { appId: 'forms', level: 'none', plan: null },
		}
		await flushPromises()

		expect(counts()).toMatchObject({ apps: 3, advisories: 2, autoupdates: 1, history: null, sources: null })
	})

	it('shows no counts while the page is still loading', async () => {
		const { wrapper, vm } = await mountPage()
		vm.isLoading = true
		vm.apps = [{ id: 'deck', label: 'Deck' }]
		await flushPromises()

		expect(wrapper.findComponent({ name: 'CnAdminSettingsShell' }).props('tabs')[0].count).toBeNull()
	})

	it('follows a click in the strip, and the fragment names the tab', async () => {
		const { wrapper, vm } = await mountPage()

		await wrapper.find('[role="tab"][data-tab="sources"]').trigger('click')
		await flushPromises()

		expect(vm.currentTab).toBe('sources')
		expect(window.location.hash).toBe('#sources')
	})

	it('opens on the tab the fragment names', async () => {
		window.history.replaceState(null, '', '#tokens')
		const { wrapper, vm } = await mountPage()

		expect(vm.currentTab).toBe('tokens')
		expect(wrapper.findComponent({ name: 'TokensPanel' }).exists()).toBe(true)
	})

	// Scenario "The page opens on Apps with the version card": with no fragment Apps is open and no other panel is mounted.
	// The version card itself is drawn by the shared shell from the `version` initial state, not by this page.
	// @spec openspec/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-001-the-admin-page-is-one-admin-settings-shell-with-tabs
	it('mounts only the open tab, the Apps tab holding the default slot', async () => {
		const { wrapper, vm } = await mountPage()

		expect(wrapper.find('#apps-panel').exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'SourcesPanel' }).exists()).toBe(false)

		await openTab(vm, 'sources')

		expect(wrapper.find('#apps-panel').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'SourcesPanel' }).exists()).toBe(true)
	})

	// Scenario "A link to the Sources tab": a fragment naming a tab opens it on load, and mounts its panel only.
	// @spec openspec/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
	it('opens the Sources tab for a link to the page with #sources', async () => {
		window.history.replaceState(null, '', '#sources')
		const { wrapper, vm } = await mountPage()

		expect(vm.currentTab).toBe('sources')
		expect(wrapper.find('[role="tab"][data-tab="sources"]').attributes('aria-selected')).toBe('true')
		expect(wrapper.findComponent({ name: 'SourcesPanel' }).exists()).toBe(true)
		expect(wrapper.find('#apps-panel').exists()).toBe(false)
	})

	// Scenario "Back returns to the tab before": opening a tab adds one history entry named by the fragment.
	// @spec openspec/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
	// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
	it('opens a tab of its own through the fragment, so Back returns to the tab before', async () => {
		const { wrapper, vm } = await mountPage()
		const before = window.history.length

		await openTab(vm, 'instances')

		expect(window.location.hash).toBe('#instances')
		expect(window.history.length).toBe(before + 1)
		expect(wrapper.find('[role="tab"][data-tab="instances"]').attributes('aria-selected')).toBe('true')
		expect(wrapper.findComponent({ name: 'InstancesPanel' }).exists()).toBe(true)
	})

	// Board VqEnvironments: the Instances tab is one full-width card with the page's card frame.
	it('draws the Instances tab as one card with the frame of the other tabs\' cards', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'instances')

		const tab = wrapper.find('[data-testid="instances-tab"]')
		expect(tab.exists()).toBe(true)
		expect([...tab.element.children].map((card) => card.id)).toEqual(['instances-panel'])
		const classes = [...(tab.element.firstElementChild?.classList ?? [])]

		// The same frame the Sources tab hands its cards.
		await openTab(vm, 'sources')
		const cardClass = wrapper.findComponent({ name: 'SourcesPanel' }).props('cardClass')
		expect(cardClass).toBeTruthy()
		expect(classes).toContain(cardClass)
	})

	// Board VqAutomaticUpdates: the automatic updates are a tab of their own, not part of Apps.
	it('holds the automatic updates on their own tab', async () => {
		const { wrapper, vm } = await mountPage()

		expect(wrapper.find('[data-testid="auto-update-settings"]').exists()).toBe(false)

		await openTab(vm, 'autoupdates')

		expect(wrapper.find('#autoupdates-panel[data-testid="auto-update-settings"]').exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'AutoUpdateOverview' }).exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'UpdateGroupsPanel' }).exists()).toBe(true)
	})

	// Board VqAutomaticUpdates: four tiles, the updates card, then a wide column with the
	// switch, the planning, the update groups and the proposals, and a narrow one with the minimum age
	// the patch policy (board VqSettings draws no Patchbeleid card) and policy as code.
	it('lays the Automatic updates tab out as the tiles and the two columns of cards the board draws', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'autoupdates')

		const tab = wrapper.find('#autoupdates-panel')
		const children = [...tab.element.children]
		expect(children[0].getAttribute('data-testid')).toBe('auto-update-summary')
		expect(children[1].tagName.toLowerCase()).toBe('auto-update-overview-stub')
		const main = tab.find('[data-testid="auto-update-main"]')
		const aside = tab.find('aside[data-testid="auto-update-aside"]')
		expect(aside.attributes('aria-label')).toBe('Minimum age, patch policy, policy as code and outcomes')
		expect([...main.element.children].map((card) => card.getAttribute('data-testid') ?? card.tagName.toLowerCase())).toEqual([
			'auto-update-switch-card', 'auto-update-planning-card', 'update-groups-panel-stub', 'approval-card-stub', 'proposed-updates-panel-stub',
		])
		expect([...aside.element.children].map((card) => card.getAttribute('data-testid') ?? card.tagName.toLowerCase())).toEqual([
			'auto-update-min-age-card', 'patch-policy-panel-stub', 'policy-as-code-card-stub', 'outcomes-card-stub',
		])
		const cardClass = main.element.firstElementChild?.classList[0]
		expect(cardClass).toBeTruthy()
		for (const card of [children[1], ...main.element.children, ...aside.element.children]) {
			expect(card.classList.contains(cardClass as string)).toBe(true)
		}
		expect(main.find('[data-testid="auto-update-kill-switch"]').exists()).toBe(true)
		expect(main.find('[data-testid="auto-update-window"]').exists()).toBe(true)
		expect(aside.find('[data-testid="auto-update-min-age"]').exists()).toBe(true)
	})

	it('counts the proposals awaiting approval on the tile once the proposals card has them', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'autoupdates')
		const tile = () => wrapper.find('[data-testid="auto-update-tile-approval"]').text()
		expect(tile()).toContain('–')

		wrapper.findComponent({ name: 'ProposedUpdatesPanel' }).vm.$emit('counted', 2)
		await flushPromises()

		expect(tile()).toContain('2')
	})

	// An edit made before the settings arrive would be overwritten by them, so the controls wait.
	it('shows the automatic update controls only once their settings have loaded', async () => {
		let answer: (value: unknown) => void = () => {}
		const pending = new Promise((resolve) => { answer = resolve })
		const { wrapper, vm } = await mountPage({ '/api/policies': () => pending as never })

		await openTab(vm, 'autoupdates')
		expect(wrapper.find('[data-testid="auto-update-loading"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="auto-update-settings"]').exists()).toBe(false)

		answer({ data: { policies: [], autoUpdateEnabled: true } })
		await flushPromises()

		expect(wrapper.find('[data-testid="auto-update-loading"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="auto-update-kill-switch"]').exists()).toBe(true)
	})

	// Board VqSettings draws Meldingen, Artefactcache and Serverupgrade as cards of Instellingen.
	it('holds the alerts, the artifact cache, export and monitoring and the upgrade readiness on the Settings tab', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'settings')

		const panels = wrapper.findAll('#settings-panel [id$="-panel"]').map((panel) => panel.attributes('id'))
		expect(panels).toEqual(['alerts-panel', 'cache-panel', 'export-monitoring-panel', 'readiness-panel'])
	})

	// Board VqSources: the linked sources (and integriq's connections, with integriq)
	// in a wide column, Vertrouwde bronnen in a narrow one beside it.
	it('lays the Sources tab out as the two columns of cards the board draws', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'sources')

		const columns = wrapper.find('[data-testid="sources-columns"]')
		const main = columns.find('[data-testid="sources-main"]')
		const aside = columns.find('aside[data-testid="sources-aside"]')
		expect(main.exists()).toBe(true)
		expect(aside.exists()).toBe(true)
		expect(aside.attributes('aria-label')).toBe('Trusted sources')
		// Without integriq the wide column holds the linked sources only.
		expect([...main.element.children].map((card) => card.id)).toEqual(['sources-panel'])
		expect([...aside.element.children].map((card) => card.id)).toEqual(['trusted-panel'])
		// The linked sources and Connect source are cards of their own; the page hands them its frame.
		const cardClass = aside.element.firstElementChild?.classList[0]
		expect(cardClass).toBeTruthy()
		expect(wrapper.findComponent({ name: 'SourcesPanel' }).props('cardClass')).toBe(cardClass)
	})

	// Board VqSettings: a wide column of settings cards with Meldingen last,
	// and a narrow column beside it with Artefactcache, Export en monitoring and Serverupgrade.
	it('lays the Settings tab out as the two columns of cards the board draws', async () => {
		const { wrapper, vm } = await mountPage()

		await openTab(vm, 'settings')

		const main = wrapper.find('#settings-panel > [data-testid="settings-main"]')
		const aside = wrapper.find('#settings-panel > aside[data-testid="settings-aside"]')
		expect(main.exists()).toBe(true)
		expect(aside.exists()).toBe(true)
		expect(aside.attributes('aria-label')).toBe('Artifact cache, export and monitoring, and server upgrade')
		expect(main.element.children).toHaveLength(4)
		expect(main.findComponent({ name: 'PatchPolicyPanel' }).exists()).toBe(false)
		expect(main.element.lastElementChild?.id).toBe('alerts-panel')
		expect([...aside.element.children].map((card) => card.id)).toEqual(['cache-panel', 'export-monitoring-panel', 'readiness-panel'])
		const cardClass = main.element.firstElementChild?.classList[0]
		expect(cardClass).toBeTruthy()
		// The instance settings draw several cards of their own; the page hands them its frame.
		const settings = wrapper.findComponent({ name: 'InstanceSettingsPanel' })
		expect(settings.props('cardClass')).toBe(cardClass)
		for (const card of [...main.element.children, ...aside.element.children]) {
			if (card === settings.element) {
				continue
			}
			expect(card.classList.contains(cardClass as string)).toBe(true)
		}
	})

	it('ignores a tab it does not have and the tab already open', async () => {
		const { vm } = await mountPage()

		vm.openTab('integrations')
		vm.openTab('apps')
		await flushPromises()

		expect(vm.currentTab).toBe('apps')
		expect(window.location.hash).toBe('')
	})
})

describe('App location hash', () => {
	it('opens Sources at the trusted sources card for an old #trusted link', async () => {
		window.history.replaceState(null, '', '#trusted')
		const { vm } = await mountPage({}, { attach: true })
		await new Promise((resolve) => setTimeout(resolve, 0))
		await flushPromises()

		expect(vm.currentTab).toBe('sources')
		expect(window.location.hash).toBe('#sources')
		expect((vi.mocked(Element.prototype.scrollIntoView).mock.instances.at(-1) as unknown as HTMLElement).id).toBe('trusted-panel')
	})

	it.each([['alerts', 'alerts-panel'], ['readiness', 'readiness-panel'], ['cache', 'cache-panel']])(
		'opens Settings at the card for an old #%s link',
		async (fragment, panel) => {
			window.history.replaceState(null, '', `#${fragment}`)
			const { vm } = await mountPage({}, { attach: true })
			await new Promise((resolve) => setTimeout(resolve, 0))
			await flushPromises()

			expect(vm.currentTab).toBe('settings')
			expect(window.location.hash).toBe('#settings')
			expect((vi.mocked(Element.prototype.scrollIntoView).mock.instances.at(-1) as unknown as HTMLElement).id).toBe(panel)
		},
	)

	it('opens the tab of a settings link on mount and scrolls to its anchor', async () => {
		window.history.replaceState(null, '', '#section-advisories')
		const { vm } = await mountPage({}, { attach: true })
		await flushPromises()

		// The advisory check settings are a card of Settings (board VqSettings).
		expect(vm.currentTab).toBe('settings')
		expect(Element.prototype.scrollIntoView).toHaveBeenCalledTimes(1)
		expect((vi.mocked(Element.prototype.scrollIntoView).mock.instances[0] as unknown as HTMLElement).id).toBe('section-advisories')
	})

	it('follows a later hash change to the Sources tab', async () => {
		const { vm } = await mountPage()

		window.history.replaceState(null, '', '#section-sources')
		window.dispatchEvent(new HashChangeEvent('hashchange'))
		await new Promise((resolve) => setTimeout(resolve, 0))
		await flushPromises()

		expect(vm.currentTab).toBe('sources')
		// The section link's entry is replaced by the tab's own fragment.
		expect(window.location.hash).toBe('#sources')
	})

	it('stays put for an unknown anchor and for the Integrations anchor without integriq', async () => {
		const { vm } = await mountPage()

		window.history.replaceState(null, '', '#nowhere')
		window.dispatchEvent(new HashChangeEvent('hashchange'))
		window.history.replaceState(null, '', '#section-integrations')
		window.dispatchEvent(new HashChangeEvent('hashchange'))
		await flushPromises()

		expect(vm.currentTab).toBe('apps')
	})

	it('stops listening for hash changes once unmounted', async () => {
		const { wrapper, vm } = await mountPage()
		wrapper.unmount()

		window.history.replaceState(null, '', '#section-sources')
		window.dispatchEvent(new HashChangeEvent('hashchange'))
		await flushPromises()

		expect(vm.currentTab).toBe('apps')
	})
})

describe('App panel hand-overs', () => {
	it('opens an installed Discover hit in the Apps tab with its versions loaded', async () => {
		const { wrapper, vm, calls } = await mountPage({ '/api/app/deck/versions': { data: { versions: [{ version: '1.2.0' }], installedVersion: '1.0.0', sourceId: 'appstore' } } })
		await openTab(vm, 'discover')
		calls.length = 0

		wrapper.findComponent({ name: 'DiscoverPanel' }).vm.$emit('openApp', 'deck')
		await flushPromises()

		expect([vm.currentTab, vm.appFilter, vm.selectedApp]).toEqual(['apps', 'deck', 'deck'])
		// The Apps tab mounts afresh (lazy tabs), so its proposals panel reads its list again.
		expect(calls.map((call) => `${call.method} ${call.path}`).filter((call) => call !== 'GET /api/auto-update/proposals'))
			.toEqual(['GET /api/app/deck/versions', 'GET /api/app/deck/skips', 'GET /api/app/deck/outcomes/instances'])
		expect([vm.installedVersion, vm.availableSource]).toEqual(['1.0.0', 'appstore'])
	})

	it('hands an installable Discover candidate to the Sources bind form', async () => {
		const { wrapper, vm } = await mountPage()
		await openTab(vm, 'discover')
		const payload = { appId: 'deck', sourceType: 'github', identifier: 'nextcloud/deck' }

		wrapper.findComponent({ name: 'DiscoverPanel' }).vm.$emit('prefillBind', payload)
		await new Promise((resolve) => setTimeout(resolve, 0))
		await flushPromises()

		expect(vm.currentTab).toBe('sources')
		expect(wrapper.findComponent({ name: 'SourcesPanel' }).props('prefill')).toEqual(payload)
	})

	it('sends a non-installable Discover hit to the Trusted sources tab', async () => {
		const { wrapper, vm } = await mountPage()
		await openTab(vm, 'discover')

		wrapper.findComponent({ name: 'DiscoverPanel' }).vm.$emit('openTrusted')
		await new Promise((resolve) => setTimeout(resolve, 0))
		await flushPromises()

		// Trusted sources is a card of the Sources tab (board VqSources).
		expect(vm.currentTab).toBe('sources')
		expect(window.location.hash).toBe('#sources')
		expect(wrapper.findComponent({ name: 'TrustedSourcesPanel' }).exists()).toBe(true)
	})

	it('reloads the versions when the selected app is bound, keeping the install result', async () => {
		const { wrapper, vm, calls } = await mountPage({ '/api/app/deck/versions': { data: { versions: [{ version: '2.0.0' }], installedVersion: '1.0.0', sourceId: 'github' } } })
		await openTab(vm, 'sources')
		vm.selectedApp = 'deck'
		vm.lastInstallResult = { appId: 'deck', toVersion: '1.0.0', message: 'Done.' }
		vm.hasInstallResult = true
		calls.length = 0

		wrapper.findComponent({ name: 'SourcesPanel' }).vm.$emit('bound', 'deck')
		await flushPromises()

		expect(calls.map((call) => call.path)).toEqual(['/api/app/deck/versions', '/api/app/deck/skips', '/api/app/deck/outcomes/instances'])
		expect(vm.availableSource).toBe('github')
		expect(vm.hasInstallResult).toBe(true)
	})

	it('leaves the versions alone when another app is bound', async () => {
		const { wrapper, vm, calls } = await mountPage()
		await openTab(vm, 'sources')
		vm.selectedApp = 'deck'
		calls.length = 0

		wrapper.findComponent({ name: 'SourcesPanel' }).vm.$emit('bound', 'mail')
		await flushPromises()

		expect(calls).toEqual([])
	})
})

describe('App promotion rollback', () => {
	// install-multi-instance-promotion D6: the rollback a promotion result
	// offers runs on the Apps tab through the standard last-known-good flow.
	// @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-an-admin-promotes-the-exact-package-an-earlier-stage-runs
	it('opens the Apps tab and starts the install of the earlier version', async () => {
		const { wrapper, vm, calls } = await mountPage()
		await openTab(vm, 'instances')
		calls.length = 0

		wrapper.findComponent({ name: 'InstancesPanel' }).vm.$emit('rollback', { appId: 'openregister', version: '2.3.0' })
		await flushPromises()

		expect(vm.currentTab).toBe('apps')
		// The live install-progress poll runs beside the install request, and
		// the skip list (pinning-ranges-and-skips) and the other instances'
		// outcomes (releases-version-facts) load with the versions.
		const paths = calls.map((call) => call.path).filter((path) => !path.startsWith('/api/install-progress/') && !path.endsWith('/skips') && !path.endsWith('/outcomes/instances'))
		expect(paths.slice(0, 2)).toEqual(['/api/app/openregister/versions', '/api/app/openregister/versions/2.3.0/install'])
	})
})
