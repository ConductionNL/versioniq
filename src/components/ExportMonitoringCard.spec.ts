// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
// Board VqSettings's Export en monitoring card.
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ExportMonitoringCard from './ExportMonitoringCard.vue'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))

describe('ExportMonitoringCard', () => {
	it('says every update keeps an SBOM and where the inventory export is', () => {
		const text = mount(ExportMonitoringCard).find('[data-testid="export-monitoring-sbom"]').text()

		expect(text).toContain('CycloneDX')
		expect(text).toContain('History tab')
	})

	it('shows the SBOM at every update as an always-on status, not a switch', () => {
		const card = mount(ExportMonitoringCard)
		const status = card.find('[data-testid="export-monitoring-sbom-status"]')

		expect(status.exists()).toBe(true)
		expect(status.text()).toBe('Always on')
		expect(card.find('dt').text()).toContain('SBOM at every update')
		expect(card.find('[role="switch"]').exists()).toBe(false)
		expect(card.find('input').exists()).toBe(false)
	})

	it('names the OpenMetrics family and its labels', () => {
		const text = mount(ExportMonitoringCard).find('[data-testid="export-monitoring-metrics"]').text()

		expect(text).toContain('versioniq_app_version')
		for (const label of ['app_id', 'version', 'shipped', 'source', 'behind']) {
			expect(text).toContain(label)
		}
	})
})
