// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// One advisory in a list: its severity, id and summary, its owner once assigned, the
// Dismiss and Assign controls while it still counts, and the NCSC-NL extras.
// @spec openspec/changes/archive/2026-11-24-advisories-triage/specs/security-advisory-correlation/spec.md#requirement-an-admin-assigns-an-advisory-to-an-owner
// @spec openspec/changes/archive/2026-11-24-advisories-per-app-detail/specs/security-advisory-correlation/spec.md#requirement-each-product-lists-its-recent-advisories-with-cve-ids-and-dates
// @spec openspec/changes/archive/2026-11-24-advisories-ncsc-feed/specs/security-advisory-correlation/spec.md#requirement-ncsc-nl-advisories-are-matched-to-the-installed-server-and-apps
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import AdvisoryItem from './AdvisoryItem.vue'

vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string, vars: Record<string, unknown> = {}) =>
		text.replace(/\{(\w+)\}/g, (_match: string, key: string) => String(vars[key] ?? '')),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }))

const advisory = { id: 'NC-SA-2026-001', severity: 'High', summary: 'A path traversal in the file picker' }
const entry = {
	id: 'NC-SA-2026-001',
	severity: 'high',
	summary: 'A path traversal in the file picker',
	cveIds: ['CVE-2026-1111', 'CVE-2026-2222'],
	publishedAt: '2026-11-03T09:00:00+00:00',
	url: 'https://example.org/advisories/NC-SA-2026-001',
	affectsInstalled: true,
}

describe('AdvisoryItem', () => {
	it('shows the severity, the id and the summary of a plain advisory', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory } })

		expect(wrapper.get('[data-testid="advisory-severity"]').text()).toBe('High')
		expect(wrapper.get('[data-testid="advisory-severity"]').attributes('data-severity')).toBe('high')
		expect(wrapper.get('code').text()).toBe('NC-SA-2026-001')
		expect(wrapper.text()).toContain('A path traversal in the file picker')
		expect(wrapper.attributes('data-source')).toBe('nextcloud')
		expect(wrapper.find('[data-testid="advisory-source"]').exists()).toBe(false)
	})

	it('reads an unknown severity as unknown', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory: { ...advisory, severity: 'catastrophic' } } })

		expect(wrapper.get('[data-testid="advisory-severity"]').attributes('data-severity')).toBe('unknown')
		expect(wrapper.get('[data-testid="advisory-severity"]').text()).toBe('Unknown severity')
	})

	it('shows the CVE ids, the date, the link and that the installed version is affected', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory, entry } })

		expect(wrapper.get('[data-testid="advisory-cve"]').text()).toBe('CVE-2026-1111, CVE-2026-2222')
		expect(wrapper.get('[data-testid="advisory-date"]').text()).toBe('2026-11-03')
		expect(wrapper.get('a').attributes('href')).toBe('https://example.org/advisories/NC-SA-2026-001')
		expect(wrapper.get('[data-testid="advisory-affects"]').text()).toBe('Affects the installed version')
	})

	it('says it is fixed, has no CVE id and no date when the entry has none, and shows no link without a url', () => {
		const wrapper = mount(AdvisoryItem, {
			props: { advisory, entry: { ...entry, cveIds: [], publishedAt: null, url: null, affectsInstalled: false } },
		})

		expect(wrapper.get('[data-testid="advisory-cve"]').text()).toBe('No CVE id')
		expect(wrapper.get('[data-testid="advisory-date"]').text()).toBe('Date unknown')
		expect(wrapper.get('[data-testid="advisory-affects"]').text()).toBe('Fixed in the installed version')
		expect(wrapper.find('a').exists()).toBe(false)
	})

	it('names the other ids a duplicate was folded into', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory: { ...advisory, relatedIds: ['NCSC-2026-0042', 'NCSC-2026-0043'] } } })

		expect(wrapper.get('[data-testid="advisory-related"]').text()).toBe('Also published as NCSC-2026-0042, NCSC-2026-0043')
	})

	it('shows an NCSC-NL record with its label, CVE ids, ratings, release date and link', () => {
		const wrapper = mount(AdvisoryItem, {
			props: {
				advisory: {
					...advisory,
					source: 'ncsc',
					cveIds: ['CVE-2026-3333'],
					ratings: { likelihood: 'high', damage: null },
					published: '2026-11-05T10:00:00Z',
					url: 'https://advisories.ncsc.nl/advisory?id=NCSC-2026-0042',
				},
			},
		})

		expect(wrapper.attributes('data-source')).toBe('ncsc')
		expect(wrapper.get('[data-testid="advisory-source"]').text()).toBe('NCSC-NL')
		expect(wrapper.get('[data-testid="advisory-cves"]').text()).toBe('CVE-2026-3333')
		expect(wrapper.get('[data-testid="advisory-ratings"]').text()).toBe('NCSC-NL likelihood: high, damage: –')
		expect(wrapper.text()).toContain('Published 2026-11-05')
		expect(wrapper.get('a').text()).toBe('Read the advisory')
		expect(wrapper.find('[data-testid="advisory-not-stated"]').exists()).toBe(false)
	})

	it('says so when NCSC-NL does not state which versions are affected', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory: { ...advisory, source: 'ncsc', match: 'version_not_stated' as const } } })

		expect(wrapper.get('[data-testid="advisory-not-stated"]').text()).toBe('NCSC-NL does not state which versions are affected.')
	})

	it('names the owner of an assigned advisory, a group with its kind', () => {
		const user = mount(AdvisoryItem, { props: { advisory: { ...advisory, assignee: { type: 'user' as const, id: 'alice' } } } })
		const group = mount(AdvisoryItem, { props: { advisory: { ...advisory, assignee: { type: 'group' as const, id: 'admins' } } } })

		expect(user.get('[data-testid="advisory-owner"]').text()).toBe('Owner: alice')
		expect(group.get('[data-testid="advisory-owner"]').text()).toBe('Owner: Group admins')
		expect(mount(AdvisoryItem, { props: { advisory } }).find('[data-testid="advisory-owner"]').exists()).toBe(false)
	})

	it('emits dismiss and assign from its two controls', async () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory } })

		await wrapper.get('[data-testid="advisory-dismiss"]').trigger('click')
		await wrapper.get('[data-testid="advisory-assign"]').trigger('click')

		expect(wrapper.emitted('dismiss')).toHaveLength(1)
		expect(wrapper.emitted('assign')).toHaveLength(1)
	})

	it('hides the controls when it is read only', () => {
		const wrapper = mount(AdvisoryItem, { props: { advisory, readOnly: true } })

		expect(wrapper.find('[data-testid="advisory-dismiss"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="advisory-assign"]').exists()).toBe(false)
	})
})
