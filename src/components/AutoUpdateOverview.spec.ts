// SPDX-License-Identifier: EUPL-1.2
// Covers "Scheduled and blocked updates on one view" (aut-dashboard, #438):
// @spec openspec/specs/auto-update-policies/spec.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import AutoUpdateOverview from './AutoUpdateOverview.vue'

vi.mock('@nextcloud/l10n', () => {
	const fill = (text: string, vars: Record<string, unknown>) => text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? ''))
	return {
		t: (_app: string, text: string, vars: Record<string, unknown> = {}) => fill(text, vars),
		n: (_app: string, one: string, many: string, count: number, vars: Record<string, unknown> = {}) => fill(count === 1 ? one : many, vars).replace('%n', String(count)),
		getDayNamesShort: () => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
		getFirstDay: () => 1,
	}
})
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button type="button" @click="$emit(\'click\')"><slot /></button>' } }))

const policies = {
	calendar: { appId: 'calendar', level: 'patch', setBy: 'admin', setAt: '', blockedVersions: [] },
	deck: { appId: 'deck', level: 'minor', setBy: 'admin', setAt: '', blockedVersions: [{ version: '2.3.4', at: '2026-09-01T02:00:00+00:00' }] },
	mail: { appId: 'mail', level: 'none', setBy: 'admin', setAt: '', blockedVersions: [] },
}

describe('AutoUpdateOverview', () => {
	it('lists every app with a policy as scheduled, in the window, and every blocked version with a retry', async () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: { deck: 'Deck' }, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'Europe/Amsterdam' },
		})

		const scheduled = wrapper.findAll('[data-testid="overview-scheduled-row"]').map((row) => row.text())
		expect(scheduled).toHaveLength(2)
		expect(scheduled[0]).toContain('calendar')
		expect(scheduled[1]).toContain('Deck')
		expect(wrapper.text()).toContain('01:00-05:00')

		const blocked = wrapper.findAll('[data-testid="overview-blocked-row"]')
		expect(blocked).toHaveLength(1)
		expect(blocked[0].text()).toContain('2.3.4')
		await blocked[0].find('button').trigger('click')
		expect(wrapper.emitted('retry')).toEqual([['deck', '2.3.4']])
	})

	// Board VqAutomaticUpdates: the card's actions (Proefdraaien) sit beside its title.
	// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	it('draws the actions slot beside the title', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC' },
			slots: { actions: '<button data-testid="the-action">Dry run</button>' },
		})

		const title = wrapper.find('h4')
		expect(title.element.parentElement?.querySelector('[data-testid="the-action"]')).not.toBeNull()
	})

	it('says nothing is scheduled while automatic updates are off', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: false, window: '01:00-05:00', timeZone: 'UTC' },
		})

		expect(wrapper.find('[data-testid="overview-disabled"]').exists()).toBe(true)
	})

	// autoupdate-default-and-config-file: the default and how many apps follow it.
	// @spec openspec/changes/archive/2026-11-20-autoupdate-default-and-config-file/specs/auto-update-policies/spec.md
	it('says which default level the apps without a policy follow, and how many there are', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', defaultLevel: 'patch', followingDefault: 12 },
		})

		expect(wrapper.find('[data-testid="overview-default"]').text()).toBe('12 apps without their own policy follow the default level: Patch.')
		expect(wrapper.find('[data-testid="overview-managed-by"]').exists()).toBe(false)
	})

	it('names the policy file the policies are read from, and its error', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: {
				policies: {},
				labels: {},
				autoUpdateEnabled: false,
				window: '01:00-05:00',
				timeZone: 'UTC',
				followingDefault: 1,
				managedBy: { file: '/etc/nextcloud/policies.json', readAt: '2026-11-14T10:00:00+00:00', error: '$.policies.deck: must be one of none, patch, minor, all' },
			},
		})

		expect(wrapper.find('[data-testid="overview-managed-by"]').text()).toContain('/etc/nextcloud/policies.json')
		expect(wrapper.find('[data-testid="overview-file-error"]').text()).toContain('$.policies.deck: must be one of')
		expect(wrapper.find('[data-testid="overview-default"]').text()).toBe('1 app without its own policy follows the default level: Off.')
	})

	// @spec openspec/specs/auto-update-policies/spec.md#requirement-the-overview-lists-the-updates-that-are-pending-now
	it('lists each pending version with its state, from the stored sweep and its time', () => {
		const update = (installedVersion: string, newest: string, pinned = false) => ({ installedVersion, newestVersion: newest, newestCompatibleVersion: newest, linesBehind: 0, updateAvailable: true, pinned, sourceId: null, error: null })
		const wrapper = mount(AutoUpdateOverview, {
			props: {
				policies: {
					dossiq: { appId: 'dossiq', level: 'patch', blockedVersions: [] },
					decidiq: { appId: 'decidiq', level: 'all', blockedVersions: [] },
				},
				labels: { dossiq: 'Dossiq', decidiq: 'Decidiq' },
				autoUpdateEnabled: true,
				window: '01:00-05:00',
				timeZone: 'Europe/Amsterdam',
				updates: { dossiq: update('0.4.49', '0.4.50'), decidiq: update('0.9.3', '0.10.1', true) },
				updatesCheckedLabel: 'Updates checked today at 06:02',
			},
		})

		const rows = wrapper.findAll('[data-testid="overview-pending-row"]').map((row) => row.text())
		expect(rows).toEqual(['Decidiq0.10.1Held by the pin', 'Dossiq0.4.50Scheduled for the next window'])
		expect(wrapper.find('[data-testid="overview-pending-checked"]').text()).toBe('Updates checked today at 06:02')
	})

	it('says when no app with a policy has a newer version', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC' },
		})

		expect(wrapper.find('[data-testid="overview-pending-none"]').exists()).toBe(true)
	})
})

// @spec openspec/changes/archive/2026-11-24-autoupdate-security-first/specs/auto-update-policies/spec.md
describe('AutoUpdateOverview security holds', () => {
	const securityPolicies = {
		deck: { appId: 'deck', level: 'security', setBy: 'admin', setAt: '', blockedVersions: [] },
		calendar: { appId: 'calendar', level: 'security', setBy: 'admin', setAt: '', blockedVersions: [] },
	}

	it('says why a security fix was not installed', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies: securityPolicies, labels: { deck: 'Deck' }, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', securityHolds: { deck: 'needs_major', calendar: 'stale' }, advisoriesFresh: true },
		})

		const held = wrapper.findAll('[data-testid="overview-held-row"]').map((row) => row.text())
		expect(held).toEqual([
			'The security fix for calendar waits until advisories are checked again.',
			'The security fix for Deck needs a major update, so it was not installed.',
		])
		expect(wrapper.find('[data-testid="overview-stale"]').exists()).toBe(false)
	})

	it('says advisories were not checked recently while an app is on security', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies: securityPolicies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', advisoriesFresh: false },
		})

		expect(wrapper.find('[data-testid="overview-stale"]').text()).toBe('Advisories were not checked recently, so security fixes wait.')
	})

	it('says nothing about stale advisories when no app is on security', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', advisoriesFresh: false },
		})

		expect(wrapper.find('[data-testid="overview-stale"]').exists()).toBe(false)
		expect(wrapper.findAll('[data-testid="overview-held-row"]')).toHaveLength(0)
	})

	it('names every kind the patch policy sets to by hand', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', manualKinds: ['patch'] },
		})

		expect(wrapper.findAll('[data-testid="overview-by-hand"]').map((row) => row.text())).toEqual([
			'Patch updates are set to by hand in the patch policy, so no app gets them automatically.',
		])
	})

	it('shows a group held by a failed version of one member, and a group that moves', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: {
				policies,
				labels: { deck: 'Deck' },
				autoUpdateEnabled: true,
				window: '01:00-05:00',
				timeZone: 'UTC',
				groups: [
					{ id: 'g1', name: 'Office', apps: ['calendar', 'deck'] },
					{ id: 'g2', name: 'Mail', apps: ['mail', 'calendar'] },
				],
			},
		})

		const rows = wrapper.findAll('[data-testid="overview-group-row"]')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('calendar → Deck')
		expect(rows[0].text()).toContain('Blocked until the failed update of Deck is retried')
		expect(rows[0].find('[data-held="true"]').exists()).toBe(true)
		expect(rows[1].text()).toContain('Updates together, in this order')
	})

	it('shows a group held by a pin on one member', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: {
				policies,
				labels: {},
				autoUpdateEnabled: true,
				window: '01:00-05:00',
				timeZone: 'UTC',
				groups: [{ id: 'g1', name: 'Registers', apps: ['calendar', 'mail'] }],
				updates: { mail: { pinned: true } } as never,
			},
		})

		expect(wrapper.find('[data-testid="overview-group-row"]').text()).toContain('Held by the pin on mail')
	})

	it('lists what a limit held back, oldest first', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: {
				policies,
				labels: { deck: 'Deck' },
				autoUpdateEnabled: true,
				window: '01:00-05:00',
				timeZone: 'UTC',
				waiting: { 'app:deck': '2026-09-03T02:00:00+00:00', 'group:Office': '2026-09-02T02:00:00+00:00' },
			},
		})

		expect(wrapper.findAll('[data-testid="overview-waiting-row"]').map((row) => row.text())).toEqual([
			'Update group Office: waiting for the limit since 2026-09-02',
			'Deck: waiting for the limit since 2026-09-03',
		])
	})

	// autoupdate-schedules task 3.3: days and next run per kind.
	// @spec openspec/changes/archive/2026-11-24-autoupdate-schedules/specs/auto-update-policies/spec.md
	it('shows the days and next run of each kind a policy reaches, and never for a kind with no days', () => {
		const schedule = {
			patch: { days: [1, 2, 3, 4, 5], monthly: false },
			minor: { days: [2], monthly: true },
			major: { days: [], monthly: false },
		}
		const nextRuns = { patch: '2026-11-16T01:00:00+01:00', minor: '2026-12-01T01:00:00+01:00', major: null }
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies: { ...policies, mail: { ...policies.mail, level: 'all' } }, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'Europe/Amsterdam', schedule, nextRuns },
		})

		const patch = wrapper.find('[data-testid="overview-kind-patch"]').text()
		const next = new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Amsterdam' }).format(new Date('2026-11-16T01:00:00+01:00'))
		expect(patch).toBe(`Patch updates: Mon to Fri, next run ${next} (Europe/Amsterdam)`)
		expect(wrapper.find('[data-testid="overview-kind-minor"]').text()).toContain('Minor updates: Tue, the first of each month, next run')
		expect(wrapper.find('[data-testid="overview-kind-major"]').text()).toBe('Major updates: never automatically')
		expect(wrapper.find('[data-testid="overview-nothing-runs"]').exists()).toBe(false)
	})

	it('lists only the kinds the scheduled policies reach', () => {
		const schedule = { patch: { days: [1, 2, 3, 4, 5, 6, 7], monthly: false }, minor: { days: [1], monthly: false }, major: { days: [1], monthly: false } }
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies: { calendar: policies.calendar }, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', schedule, nextRuns: {} },
		})

		expect(wrapper.findAll('[data-testid^="overview-kind-"]').map((row) => row.text())).toEqual(['Patch updates: every day'])
	})

	it('says nothing runs when no kind has a day', () => {
		const empty = { patch: { days: [], monthly: false }, minor: { days: [], monthly: false }, major: { days: [], monthly: false } }
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC', schedule: empty, nextRuns: { patch: null, minor: null, major: null } },
		})

		expect(wrapper.find('[data-testid="overview-nothing-runs"]').text()).toBe('No kind of update is scheduled, so nothing runs.')
		expect(wrapper.find('[data-testid="overview-kind-patch"]').text()).toBe('Patch updates: never automatically')
		expect(wrapper.find('[data-testid="overview-kind-minor"]').text()).toBe('Minor updates: never automatically')
	})

	it('shows no kind lines without a schedule', () => {
		const wrapper = mount(AutoUpdateOverview, {
			props: { policies, labels: {}, autoUpdateEnabled: true, window: '01:00-05:00', timeZone: 'UTC' },
		})

		expect(wrapper.findAll('[data-testid^="overview-kind-"]')).toHaveLength(0)
		expect(wrapper.find('[data-testid="overview-nothing-runs"]').exists()).toBe(false)
	})
})

// @spec openspec/changes/archive/2026-11-24-releases-minimum-age/specs/auto-update-policies/spec.md
describe('AutoUpdateOverview minimum age', () => {
	const plan = (overrides: Record<string, unknown> = {}) => ({
		state: 'planned',
		minAgeDays: 7,
		next: '2.3.1',
		heldBack: [{ version: '2.3.2', releasedAt: '2026-07-20T00:00:00+00:00', eligibleAt: '2026-07-27T00:00:00+00:00', reason: 'minimum_age' }],
		securityBypass: null,
		exception: null,
		...overrides,
	})
	const mountWith = (record: Record<string, unknown>, planCheckedAt: number | null = 1_784_772_000) => mount(AutoUpdateOverview, {
		props: {
			policies: { openregister: { appId: 'openregister', level: 'patch', blockedVersions: [], ...record } },
			labels: { openregister: 'OpenRegister' },
			autoUpdateEnabled: true,
			window: '01:00-05:00',
			timeZone: 'UTC',
			planCheckedAt,
		},
	})

	it('shows the next update and each held version with its date and a Release now', async () => {
		const wrapper = mountWith({ plan: plan() })

		expect(wrapper.find('[data-testid="overview-next"]').text()).toBe('Next update: 2.3.1')
		const held = wrapper.findAll('[data-testid="overview-held-back"]')
		expect(held).toHaveLength(1)
		expect(held[0].text()).toContain('2.3.2 held back until')
		expect(held[0].text()).toContain(new Date('2026-07-27T00:00:00+00:00').toLocaleDateString())
		expect(held[0].text()).toContain('(minimum age 7 days)')
		await held[0].find('button').trigger('click')
		expect(wrapper.emitted('release')).toEqual([['openregister', '2.3.2']])
		expect(wrapper.find('[data-testid="overview-plan-checked"]').text()).toContain('Next updates worked out at')
	})

	it('shows an exception with a Withdraw, and no Release now for that version', async () => {
		const wrapper = mountWith({ plan: plan(), minAgeException: { version: '2.3.2', by: 'alice', at: '2026-07-21T00:00:00+00:00' } })

		expect(wrapper.find('[data-testid="overview-held-back"] button').exists()).toBe(false)
		const exception = wrapper.find('[data-testid="overview-exception"]')
		expect(exception.text()).toContain('2.3.2 is released before the minimum age.')
		await exception.find('button').trigger('click')
		expect(wrapper.emitted('withdraw')).toEqual([['openregister', '2.3.2']])
	})

	it('says when no update qualifies, and why a security fix is not installed', () => {
		const wrapper = mountWith({ plan: plan({ next: null, heldBack: [], securityBypass: { version: '3.0.1', advisories: ['GHSA-9'], reason: 'outside_level' } }) })

		expect(wrapper.find('[data-testid="overview-next"]').text()).toBe('No update qualifies')
		expect(wrapper.find('[data-testid="overview-bypass"]').text()).toBe('Security fix 3.0.1 is outside the update policy, so it is not installed automatically.')
	})

	it('says plainly when the plan was never worked out', () => {
		const wrapper = mountWith({}, null)

		expect(wrapper.find('[data-testid="overview-next"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="overview-plan-checked"]').text()).toBe('The next update of each app has not been worked out yet.')
	})
})
