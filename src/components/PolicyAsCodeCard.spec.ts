// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Board VqAutomaticUpdates' Policy as code card.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import PolicyAsCodeCard from './PolicyAsCodeCard.vue'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

describe('PolicyAsCodeCard', () => {
	it('shows the occ export, dry-run import and prune import commands', () => {
		const wrapper = mount(PolicyAsCodeCard)

		expect(wrapper.find('[data-testid="policy-as-code-commands"]').text().split('\n')).toEqual([
			'occ versioniq:policies:export > versioniq-policies.json',
			'occ versioniq:policies:import versioniq-policies.json --dry-run',
			'occ versioniq:policies:import versioniq-policies.json --prune',
		])
		expect(wrapper.find('[data-testid="policy-as-code-file"]').exists()).toBe(false)
	})

	it('names the policy file config.php points at, and that the page is read-only', () => {
		const wrapper = mount(PolicyAsCodeCard, { props: { managedBy: { file: '/var/www/config/versioniq-policies.json' } } })

		const status = wrapper.find('[data-testid="policy-as-code-file"]')
		expect(status.attributes('role')).toBe('status')
		expect(status.text()).toContain('/var/www/config/versioniq-policies.json')
		expect(status.text()).toContain('read-only')
	})
})
