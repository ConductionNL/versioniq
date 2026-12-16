// SPDX-License-Identifier: EUPL-1.2
// Covers "Instance settings on a page" (#438 item 7):
// @spec openspec/specs/audit-trail/spec.md
// @spec openspec/specs/external-sources/spec.md
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import InstanceSettingsPanel from './InstanceSettingsPanel.vue'
import { ocsGet, ocsWrite } from '../ocs.ts'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button type="button" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div><slot /></div>' } }))
vi.mock('../ocs', () => ({ ocsGet: vi.fn(), ocsWrite: vi.fn() }))

const mockedGet = vi.mocked(ocsGet)
const mockedWrite = vi.mocked(ocsWrite)

const settings = {
	auditRetentionDays: 365,
	auditRetentionMinDays: 30,
	auditRetentionMaxDays: 3650,
	artifactCacheKeep: 3,
	artifactCacheKeepMax: 20,
	appStoreApiBase: '',
	appStoreApiDefault: 'https://garm3.nextcloud.com/api/v1',
	githubApiBase: '',
	githubApiDefault: 'https://api.github.com',
	githubWebBase: '',
	githubWebDefault: 'https://github.com',
	advisoryFeedUrl: '',
	advisoryFeedDefault: 'https://api.github.com/repos/nextcloud/security-advisories/security-advisories',
	ncscFeedUrl: '',
	ncscFeedDefault: 'https://advisories.ncsc.nl/csaf/v2/',
	osvApiBase: '',
	osvApiDefault: 'https://api.osv.dev',
	maxLinesBehind: null,
	maxLinesBehindMax: 10,
	allowUnsignedUpload: false,
	notifyUsersOnUpdate: true,
}

describe('InstanceSettingsPanel', () => {
	beforeEach(() => {
		mockedGet.mockReset()
		mockedWrite.mockReset()
	})

	it('loads the settings and shows each default next to its override field', async () => {
		mockedGet.mockResolvedValue({ payload: settings })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()

		expect(mockedGet).toHaveBeenCalledWith('/ocs/v2.php/apps/versioniq/api/instance-settings')
		expect((wrapper.find('[data-testid="setting-audit-retention"]').element as HTMLInputElement).value).toBe('365')
		expect(wrapper.text()).toContain('https://garm3.nextcloud.com/api/v1')
	})

	it('saves every field through PUT /api/instance-settings', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: { ...settings, auditRetentionDays: 90, appStoreApiBase: 'https://store.example.org' } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		await wrapper.find('[data-testid="setting-audit-retention"]').setValue('90')
		await wrapper.find('[data-testid="setting-appstore-api-base"]').setValue('https://store.example.org')
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({
			auditRetentionDays: '90',
			appStoreApiBase: 'https://store.example.org',
			artifactCacheKeep: '3',
		}))
		expect(wrapper.find('[data-testid="instance-settings-notice"]').exists()).toBe(true)
	})

	// install-manual-upload task 2.3
	// @spec openspec/changes/archive/2026-11-24-install-manual-upload/tasks.md#task-2.3
	it('shows the unsigned-upload switch off by default and saves it as true', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: { ...settings, allowUnsignedUpload: true } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		const box = wrapper.find('[data-testid="setting-allow-unsigned-upload"]')
		expect((box.element as HTMLInputElement).checked).toBe(false)
		expect(wrapper.text()).toContain('runs whatever code it contains')

		await box.setValue(true)
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({
			allowUnsignedUpload: 'true',
		}))
		expect((wrapper.find('[data-testid="setting-allow-unsigned-upload"]').element as HTMLInputElement).checked).toBe(true)
	})

	it('shows the switch on when the server has it on', async () => {
		mockedGet.mockResolvedValue({ payload: { ...settings, allowUnsignedUpload: true } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()

		expect((wrapper.find('[data-testid="setting-allow-unsigned-upload"]').element as HTMLInputElement).checked).toBe(true)
	})

	// @spec openspec/changes/archive/2026-11-17-audit-external-changes
	it('shows automatic re-enabling off and sends it when switched on', async () => {
		mockedGet.mockResolvedValue({ payload: { ...settings, reactivateAuto: false } })
		mockedWrite.mockResolvedValue({ payload: { ...settings, reactivateAuto: true } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		const box = wrapper.find('[data-testid="setting-reactivate-auto"]')
		expect((box.element as HTMLInputElement).checked).toBe(false)
		expect(wrapper.text()).toContain('Enable an app again when an update left it disabled and it runs on this server')

		await box.setValue(true)
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({ reactivateAuto: 'true' }))
		expect((wrapper.find('[data-testid="setting-reactivate-auto"]').element as HTMLInputElement).checked).toBe(true)
	})

	// @spec openspec/changes/archive/2026-11-24-advisories-bundled-libraries
	it('shows the OSV default and sends the OSV address override', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: { ...settings, osvApiBase: 'https://osv.mirror.example' } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		expect(wrapper.find('[data-testid="setting-osv-api"]').attributes('placeholder')).toBe('https://api.osv.dev')
		expect(wrapper.text()).toContain('Default: https://api.osv.dev')
		await wrapper.find('[data-testid="setting-osv-api"]').setValue(' https://osv.mirror.example ')
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({
			osvApiBase: 'https://osv.mirror.example',
		}))
		expect((wrapper.find('[data-testid="setting-osv-api"]').element as HTMLInputElement).value).toBe('https://osv.mirror.example')
	})

	it('shows the server message when a value is refused', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: {}, error: 'The audit retention must be a whole number between 30 and 3650.' })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="instance-settings-error"]').text()).toContain('between 30 and 3650')
	})

	// inventory-pending-updates D3: the lag limit, empty for off.
	// @spec openspec/specs/pending-updates/spec.md
	it('saves the release lag limit and sends empty when the check is off', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: { ...settings, maxLinesBehind: 1 } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		expect((wrapper.find('[data-testid="setting-max-lines-behind"]').element as HTMLInputElement).value).toBe('')
		await wrapper.find('[data-testid="setting-max-lines-behind"]').setValue('1')
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({ maxLinesBehind: '1' }))
		expect((wrapper.find('[data-testid="setting-max-lines-behind"]').element as HTMLInputElement).value).toBe('1')
	})
	// install-multi-instance-promotion D7: the waiting period, 0 to 90.
	// @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-a-version-waits-a-set-number-of-days-on-the-earlier-stage
	it('saves a waiting period of 14 days', async () => {
		mockedGet.mockResolvedValue({ payload: { ...settings, promotionMinDays: 0, promotionMinDaysMax: 90 } })
		mockedWrite.mockResolvedValue({ payload: { ...settings, promotionMinDays: 14, promotionMinDaysMax: 90 } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		expect((wrapper.find('[data-testid="setting-promotion-min-days"]').element as HTMLInputElement).value).toBe('0')
		await wrapper.find('[data-testid="setting-promotion-min-days"]').setValue('14')
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({ promotionMinDays: '14' }))
		expect((wrapper.find('[data-testid="setting-promotion-min-days"]').element as HTMLInputElement).value).toBe('14')
		expect(wrapper.find('[data-testid="instance-settings-notice"]').exists()).toBe(true)
	})

	// @spec openspec/changes/archive/2026-11-24-install-multi-instance-promotion/specs/multi-instance/spec.md#requirement-a-version-waits-a-set-number-of-days-on-the-earlier-stage
	it('rejects a waiting period of 91 days without saving', async () => {
		mockedGet.mockResolvedValue({ payload: { ...settings, promotionMinDays: 14, promotionMinDaysMax: 90 } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		await wrapper.find('[data-testid="setting-promotion-min-days"]').setValue('91')
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).not.toHaveBeenCalled()
		expect(wrapper.find('[data-testid="instance-settings-error"]').text()).toContain('from 0 to 90 days')
	})

	// @spec openspec/changes/archive/2026-11-24-safety-update-checks/specs/update-checks/spec.md#requirement-admins-and-operators-attach-checks-that-every-dry-run-runs
	it('shows the update checks the settings carry and keeps them after a save', async () => {
		const updateChecks = { verdict: [], command: [{ name: 'Lint', command: ['/opt/lint'], apps: [], timeout: 30 }], maxVerdict: 10, commandConfigKey: 'versioniq.update_checks' }
		mockedGet.mockResolvedValue({ payload: { ...settings, updateChecks } })
		mockedWrite.mockResolvedValue({ payload: settings })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		expect(wrapper.find('[data-testid="update-checks-panel"]').exists()).toBe(true)
		expect(wrapper.text()).toContain('/opt/lint')

		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="update-checks-panel"]').exists()).toBe(true)
	})

	// releases-notes-reach 1.2: telling users about Versioniq's updates, on by default.
	// @spec openspec/changes/archive/2026-11-24-releases-notes-reach/tasks.md#task-1.2
	it('shows the user notice switch as stored and sends it on save', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: { ...settings, notifyUsersOnUpdate: false } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		const box = wrapper.find('[data-testid="setting-notify-users-on-update"]')
		expect((box.element as HTMLInputElement).checked).toBe(true)
		await box.setValue(false)
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({ notifyUsersOnUpdate: 'false' }))
		expect((wrapper.find('[data-testid="setting-notify-users-on-update"]').element as HTMLInputElement).checked).toBe(false)
	})

	it('treats settings from an older server without the switch as on', async () => {
		const { notifyUsersOnUpdate, ...older } = settings
		mockedGet.mockResolvedValue({ payload: older })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()

		expect(notifyUsersOnUpdate).toBe(true)
		expect((wrapper.find('[data-testid="setting-notify-users-on-update"]').element as HTMLInputElement).checked).toBe(true)
	})

	// safety-withdrawn-and-revoked 2.2
	// @spec openspec/changes/archive/2026-11-20-safety-withdrawn-and-revoked/specs/withdrawn-and-revoked/spec.md#requirement-installed-apps-are-rechecked-against-a-current-revocation-list
	it('shows the revocation list address in effect and automatic disabling off, and saves both', async () => {
		const crl = { crlUrl: 'https://raw.githubusercontent.com/nextcloud/server/master/resources/codesigning/root.crl', crlUrlDefault: 'https://raw.githubusercontent.com/nextcloud/server/master/resources/codesigning/root.crl', disableRevoked: false }
		mockedGet.mockResolvedValue({ payload: { ...settings, ...crl } })
		mockedWrite.mockResolvedValue({ payload: { ...settings, ...crl, crlUrl: '', disableRevoked: true } })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		expect((wrapper.find('[data-testid="setting-crl-url"]').element as HTMLInputElement).value).toBe(crl.crlUrl)
		const box = wrapper.find('[data-testid="setting-disable-revoked"]')
		expect((box.element as HTMLInputElement).checked).toBe(false)
		expect(wrapper.text()).toContain('Leave the address empty to check only against the list this server shipped with.')

		await wrapper.find('[data-testid="setting-crl-url"]').setValue('')
		await box.setValue(true)
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		expect(mockedWrite).toHaveBeenCalledWith('PUT', '/ocs/v2.php/apps/versioniq/api/instance-settings', expect.objectContaining({
			crlUrl: '',
			disableRevoked: 'true',
		}))
		expect((wrapper.find('[data-testid="setting-crl-url"]').element as HTMLInputElement).value).toBe('')
		expect((wrapper.find('[data-testid="setting-disable-revoked"]').element as HTMLInputElement).checked).toBe(true)
	})

	it('leaves the revocation list settings out when the server does not report them', async () => {
		mockedGet.mockResolvedValue({ payload: settings })
		mockedWrite.mockResolvedValue({ payload: settings })

		const wrapper = mount(InstanceSettingsPanel)
		await flushPromises()
		await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
		await flushPromises()

		const body = mockedWrite.mock.calls[0][2] as Record<string, string>
		expect(body).not.toHaveProperty('crlUrl')
		expect(body).not.toHaveProperty('disableRevoked')
	})

	// admin-settings-tabs 2.2: board VqSettings draws each group as a card with its own Save.
	// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
	describe('cards', () => {
		it('draws the board\'s cards first, in its order, each with a heading, and lays the page\'s frame on each', async () => {
			mockedGet.mockResolvedValue({ payload: { ...settings, updateChecks: { verdicts: [], commands: [] } } })

			const wrapper = mount(InstanceSettingsPanel, {
				props: { cardClass: 'page-card' },
				global: { stubs: { UpdateChecksPanel: { template: '<section data-testid="update-checks-panel"><h3>Update checks</h3></section>' } } },
			})
			await flushPromises()

			const cards = wrapper.findAll('[data-testid="instance-settings-panel"] > section')
			expect(cards.map((card) => card.find('h3').text())).toEqual([
				'Addresses', 'Security advisories', 'Update checks', 'History and cache',
				'Updates', 'Promotion', 'Installing from a file', 'Revoked certificates',
			])
			expect(cards.every((card) => card.classes().includes('page-card'))).toBe(true)
			const addresses = wrapper.find('[data-testid="instance-settings-card-addresses"]')
			expect(addresses.find('[data-testid="setting-appstore-api-base"]').exists()).toBe(true)
			expect(addresses.find('[data-testid="setting-osv-api"]').exists()).toBe(true)
			expect(addresses.find('[data-testid="setting-advisory-feed"]').exists()).toBe(false)
			const advisories = wrapper.find('[data-testid="instance-settings-card-advisories"]')
			expect(advisories.find('[data-testid="setting-advisory-feed"]').exists()).toBe(true)
			expect(advisories.find('[data-testid="setting-ncsc-feed"]').exists()).toBe(true)
			expect(advisories.find('[data-testid="setting-advisory-feed-copy"]').exists()).toBe(true)
			expect(wrapper.findAll('[data-testid^="instance-settings-save-"]')).toHaveLength(7)
		})

		// Board VqSettings's Historie card draws the activity stream and SIEM forwarding.
		// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
		it('says in the History card where the activity stream and the audit log forwarding are set', async () => {
			mockedGet.mockResolvedValue({ payload: settings })

			const wrapper = mount(InstanceSettingsPanel)
			await flushPromises()

			const notes = wrapper.find('[data-testid="instance-settings-card-history"] [data-testid="instance-settings-history-forwarding"]')
			expect(notes.text()).toContain('activity stream')
			expect(notes.text()).toContain('admin_audit')
			expect(notes.text()).toContain('log_type_audit')
		})

		it('shows the saved notice in the card whose Save was pressed', async () => {
			mockedGet.mockResolvedValue({ payload: settings })
			mockedWrite.mockResolvedValue({ payload: settings })

			const wrapper = mount(InstanceSettingsPanel)
			await flushPromises()
			await wrapper.find('[data-testid="instance-settings-save-history"]').trigger('click')
			await flushPromises()

			expect(wrapper.findAll('[data-testid="instance-settings-notice"]')).toHaveLength(1)
			expect(wrapper.find('[data-testid="instance-settings-card-history"] [data-testid="instance-settings-notice"]').text()).toBe('Settings saved.')
		})

		it('shows a refused waiting period in the Promotion card, whichever Save was pressed', async () => {
			mockedGet.mockResolvedValue({ payload: { ...settings, promotionMinDays: 0, promotionMinDaysMax: 90 } })

			const wrapper = mount(InstanceSettingsPanel)
			await flushPromises()
			await wrapper.find('[data-testid="setting-promotion-min-days"]').setValue('500')
			await wrapper.find('[data-testid="instance-settings-save-addresses"]').trigger('click')
			await flushPromises()

			expect(mockedWrite).not.toHaveBeenCalled()
			expect(wrapper.find('[data-testid="instance-settings-card-promotion"] [data-testid="instance-settings-error"]').text()).toContain('0 to 90')
			expect(wrapper.find('[data-testid="instance-settings-card-addresses"] [data-testid="instance-settings-error"]').exists()).toBe(false)
		})
	})
})
