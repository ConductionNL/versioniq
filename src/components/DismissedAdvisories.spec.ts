// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// The collapsed list of dismissed advisories: the recorded reason, who and when, and Reopen.
// @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-dismisses-an-advisory-with-a-recorded-reason
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import DismissedAdvisories from './DismissedAdvisories.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
	n: (_app: string, singular: string, plural: string, count: number) =>
		(count === 1 ? singular : plural).replace('%n', String(count)),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))

const ADVISORY = {
	id: 'GHSA-1',
	summary: 'Path traversal in the importer',
	dismissal: { reason: 'mitigated', comment: 'Blocked at the proxy', by: 'alice', at: '2026-12-01T10:00:00Z', until: null },
}

/**
 * Mounts the list over some dismissed advisories.
 *
 * @param advisories The dismissed advisories.
 * @param busy Whether a write is running.
 */
function list (advisories: unknown[], busy = false) {
	return mount(DismissedAdvisories, { props: { advisories: advisories as never, busy } })
}

describe('DismissedAdvisories', () => {
	it('renders nothing when no advisory is dismissed', () => {
		expect(list([]).find('[data-testid="advisories-dismissed"]').exists()).toBe(false)
	})

	it('counts the dismissed advisories in the summary, singular and plural', () => {
		expect(list([ADVISORY]).find('summary').text()).toBe('1 dismissed advisory')
		expect(list([ADVISORY, { ...ADVISORY, id: 'GHSA-2' }]).find('summary').text()).toBe('2 dismissed advisories')
	})

	it('shows the reason label, the comment and who dismissed it', () => {
		const text = list([ADVISORY]).find('[data-testid="dismissed-item"]').text()
		expect(text).toContain('GHSA-1')
		expect(text).toContain('The risk is mitigated another way')
		expect(text).toContain('Blocked at the proxy')
		expect(text).toContain('Dismissed by alice on')
	})

	it('shows the raw reason when it is not a known one, and no comment when there is none', () => {
		const text = list([{ ...ADVISORY, dismissal: { ...ADVISORY.dismissal, reason: 'other', comment: '' } }]).find('[data-testid="dismissed-item"]').text()
		expect(text).toContain('other')
		expect(text).not.toContain('Blocked at the proxy')
	})

	it('names the end date only when the dismissal has one', () => {
		expect(list([ADVISORY]).text()).not.toContain('until')
		expect(list([{ ...ADVISORY, dismissal: { ...ADVISORY.dismissal, until: '2027-01-15T00:00:00Z' } }]).text()).toContain('until')
	})

	it('emits reopen with the advisory id', async () => {
		const wrapper = list([ADVISORY, { ...ADVISORY, id: 'GHSA-2' }])
		await wrapper.findAll('[data-testid="advisory-reopen"]')[1].trigger('click')
		expect(wrapper.emitted('reopen')).toEqual([['GHSA-2']])
	})

	it('disables Reopen while a write is running', () => {
		expect(list([ADVISORY], true).find('[data-testid="advisory-reopen"]').attributes('disabled')).toBeDefined()
	})
})
