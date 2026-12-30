// SPDX-License-Identifier: EUPL-1.2
// One advisory row: severity, id and summary, the history details, the NCSC-NL details,
// the owner, and the Dismiss and Assign controls unless the row is read-only.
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

const ADVISORY = { id: 'NC-SA-2026-001', severity: 'High', summary: 'Path traversal in the importer' }
const ENTRY = {
	id: 'NC-SA-2026-001',
	severity: 'high',
	summary: 'Path traversal in the importer',
	cveIds: ['CVE-2026-1111', 'CVE-2026-2222'],
	publishedAt: '2026-11-03T08:00:00Z',
	url: 'https://example.org/advisory',
	affectsInstalled: true,
}

/**
 * Mounts the row over an advisory with some overrides.
 *
 * @param advisory Fields laid over the base advisory.
 * @param extra Props laid over the defaults (entry, readOnly).
 */
function row (advisory: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) {
	return mount(AdvisoryItem, { props: { advisory: { ...ADVISORY, ...advisory } as never, ...extra } })
}

describe('AdvisoryItem', () => {
	it('shows the severity label, the id and the summary', () => {
		const wrapper = row()

		expect(wrapper.find('[data-testid="advisory-severity"]').text()).toBe('High')
		expect(wrapper.find('[data-testid="advisory-severity"]').attributes('data-severity')).toBe('high')
		expect(wrapper.find('code').text()).toBe('NC-SA-2026-001')
		expect(wrapper.text()).toContain('Path traversal in the importer')
	})

	it('treats a severity it does not know as unknown', () => {
		const wrapper = row({ severity: 'weird' })

		expect(wrapper.find('[data-testid="advisory-severity"]').attributes('data-severity')).toBe('unknown')
		expect(wrapper.find('[data-testid="advisory-severity"]').text()).toBe('Unknown severity')
	})

	it('marks the source, defaulting to nextcloud', () => {
		expect(row().attributes('data-source')).toBe('nextcloud')
		expect(row({ source: 'ncsc' }).attributes('data-source')).toBe('ncsc')
	})

	it('shows no history details without a history entry', () => {
		const wrapper = row()

		expect(wrapper.find('[data-testid="advisory-cve"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="advisory-affects"]').exists()).toBe(false)
	})

	it('shows the CVE ids, the date, the link and that the installed version is affected', () => {
		const wrapper = row({}, { entry: ENTRY })

		expect(wrapper.find('[data-testid="advisory-cve"]').text()).toBe('CVE-2026-1111, CVE-2026-2222')
		expect(wrapper.find('[data-testid="advisory-date"]').text()).toBe('2026-11-03')
		expect(wrapper.find('a').attributes('href')).toBe('https://example.org/advisory')
		expect(wrapper.find('[data-testid="advisory-affects"]').text()).toBe('Affects the installed version')
	})

	it('says so when the installed version is fixed, has no CVE id, no date and no link', () => {
		const wrapper = row({}, { entry: { ...ENTRY, affectsInstalled: false, cveIds: [], publishedAt: null, url: null } })

		expect(wrapper.find('[data-testid="advisory-affects"]').text()).toBe('Fixed in the installed version')
		expect(wrapper.find('[data-testid="advisory-cve"]').text()).toBe('No CVE id')
		expect(wrapper.find('[data-testid="advisory-date"]').text()).toBe('Date unknown')
		expect(wrapper.find('a').exists()).toBe(false)
	})

	it('names the other ids a duplicate was folded into', () => {
		const wrapper = row({ relatedIds: ['GHSA-1', 'GHSA-2'] })

		expect(wrapper.find('[data-testid="advisory-related"]').text()).toBe('Also published as GHSA-1, GHSA-2')
		expect(row({ relatedIds: [] }).find('[data-testid="advisory-related"]').exists()).toBe(false)
	})

	it('shows the NCSC-NL label, CVE ids, ratings, release date and link', () => {
		const wrapper = row({
			source: 'ncsc',
			cveIds: ['CVE-2026-9'],
			ratings: { likelihood: 'high', damage: 'medium' },
			published: '2026-10-20T00:00:00Z',
			url: 'https://ncsc.example/advisory',
		})

		expect(wrapper.find('[data-testid="advisory-source"]').text()).toBe('NCSC-NL')
		expect(wrapper.find('[data-testid="advisory-cves"]').text()).toBe('CVE-2026-9')
		expect(wrapper.find('[data-testid="advisory-ratings"]').text()).toBe('NCSC-NL likelihood: high, damage: medium')
		expect(wrapper.text()).toContain('Published 2026-10-20')
		expect(wrapper.find('a').attributes('href')).toBe('https://ncsc.example/advisory')
	})

	it('shows a dash for a rating NCSC-NL did not give', () => {
		const wrapper = row({ source: 'ncsc', ratings: { likelihood: null, damage: 'low' } })

		expect(wrapper.find('[data-testid="advisory-ratings"]').text()).toBe('NCSC-NL likelihood: –, damage: low')
	})

	it('says when NCSC-NL does not state which versions are affected', () => {
		expect(row({ source: 'ncsc', match: 'version_not_stated' }).find('[data-testid="advisory-not-stated"]').exists()).toBe(true)
		expect(row({ source: 'ncsc', match: 'affected' }).find('[data-testid="advisory-not-stated"]').exists()).toBe(false)
	})

	it('keeps the NCSC-NL details off a Nextcloud advisory', () => {
		const wrapper = row({ cveIds: ['CVE-2026-9'], ratings: { likelihood: 'high', damage: 'low' } })

		expect(wrapper.find('[data-testid="advisory-source"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="advisory-cves"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="advisory-ratings"]').exists()).toBe(false)
	})

	it('names the owner, a group as such', () => {
		expect(row({ assignee: { type: 'user', id: 'alice' } }).find('[data-testid="advisory-owner"]').text()).toBe('Owner: alice')
		expect(row({ assignee: { type: 'group', id: 'admins' } }).find('[data-testid="advisory-owner"]').text()).toBe('Owner: Group admins')
		expect(row().find('[data-testid="advisory-owner"]').exists()).toBe(false)
	})

	it('emits dismiss and assign from their buttons', async () => {
		const wrapper = row()

		await wrapper.find('[data-testid="advisory-dismiss"]').trigger('click')
		await wrapper.find('[data-testid="advisory-assign"]').trigger('click')

		expect(wrapper.emitted('dismiss')).toHaveLength(1)
		expect(wrapper.emitted('assign')).toHaveLength(1)
	})

	it('hides the Dismiss and Assign controls when read-only', () => {
		const wrapper = row({}, { readOnly: true })

		expect(wrapper.find('[data-testid="advisory-dismiss"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="advisory-assign"]').exists()).toBe(false)
	})
})
