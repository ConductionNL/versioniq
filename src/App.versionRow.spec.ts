// SPDX-License-Identifier: EUPL-1.2
// "View versions for an app": the listing shows each version with its release
// date and whether it runs on this server, and marks an incompatible version
// as such. Only the version list is mocked; the date and compatibility
// components render for real.
// @spec openspec/specs/version-management/spec.md#scenario-view-versions-for-an-app
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en',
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

const stubs = Object.fromEntries([
	'AdvisoriesPanel', 'AppSourceBadges', 'AutoUpdateOverview', 'CachePanel', 'ChangelogRangePanel', 'DiscoverPanel',
	'HistoryPanel', 'InstallResultNotices', 'InstanceSettingsPanel', 'IntegrationsPanel', 'PinDriftBanner', 'PolicySelector',
	'SourceOverrideField', 'SourcesPanel', 'TokensPanel', 'TrustedSourcesPanel', 'VersionChangelog', 'VersionFacts',
	'DowngradeConfirmDialog', 'EnableAppDialog', 'PinDialog', 'PinOverrideDialog', 'ShaMismatchDialog',
].map((name) => [name, true]))

const APPS = [{ id: 'openregister', label: 'OpenRegister', summary: '', description: '', preview: '', isCore: false, installedVersion: '1.2.0', state: 'enabled' }]
const VERSIONS = [
	{ version: '1.4.0', releasedAt: '2026-03-02T10:00:00Z', serverCompatible: true },
	{ version: '1.3.0', releasedAt: '2026-02-01T10:00:00Z', serverCompatible: false, serverTooNew: false },
	{ version: '1.2.0', releasedAt: '2026-01-15T10:00:00Z', serverCompatible: null },
]

/**
 * Mounts the page with the version list answered and chooses OpenRegister.
 */
async function openApp () {
	vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL): Promise<Response> => {
		const path = new URL(String(input), 'http://localhost').pathname.replace('/ocs/v2.php/apps/versioniq', '')
		let data: Record<string, unknown> = {}
		if (path === '/api/apps') {
			data = { apps: APPS }
		} else if (path === '/api/update-channel') {
			data = { updateChannel: 'stable' }
		} else if (path === '/api/app/openregister/versions') {
			data = { versions: VERSIONS, installedVersion: '1.2.0', sourceId: 'appstore' }
		}

		return new Response(JSON.stringify({ ocs: { meta: { status: 'ok', statuscode: 200 }, data } }), { status: 200, headers: { 'Content-Type': 'application/json' } })
	}))
	const wrapper = mount(App, { global: { stubs } })
	await flushPromises()
	await (wrapper.vm as unknown as Record<string, any>).onPickApp('openregister')
	await flushPromises()

	return wrapper
}

enableAutoUnmount(afterEach)

afterEach(() => {
	vi.unstubAllGlobals()
	window.localStorage.clear()
})

describe('View versions for an app', () => {
	it('lists each version of the bound source with its release date', async () => {
		const wrapper = await openApp()
		const rows = wrapper.findAll('li').filter((item) => item.find('[data-testid="release-date"]').exists())

		expect(rows.length).toBeGreaterThan(0)
		for (const row of rows) {
			const date = row.find('[data-testid="release-date"]').attributes('datetime') ?? row.find('[data-testid="release-date"]').text()
			expect(date).not.toBe('')
		}
		expect(rows.map((row) => row.find('span').text())).toContain('1.4.0')
	})

	it('marks a version that does not run on this server as incompatible, and one that does as compatible', async () => {
		const wrapper = await openApp()
		const badgeOf = (version: string) => wrapper.findAll('li')
			.find((item) => item.find('span').exists() && item.find('span').text() === version)
			?.find('[data-testid="server-compat-badge"]')

		expect(badgeOf('1.4.0')?.attributes('data-compatible')).toBe('yes')
		expect(badgeOf('1.3.0')?.attributes('data-compatible')).toBe('no')
		expect(badgeOf('1.2.0')?.exists()).toBe(false)
	})
})
