// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
//
// A stand-in for @conduction/nextcloud-vue's CnAdminSettingsShell under
// vitest. The page specs test App.vue's own template and mock
// @nextcloud/l10n; the library's shell is tested in the library, and pulling
// the whole library into jsdom breaks on those mocks. The stand-in keeps the
// shell's contract that App.vue relies on (admin-settings-tabs): the open tab
// is the address fragment, a `hashchange` naming a tab opens it, a click in
// the strip opens a tab and writes the fragment, only the open tab's slot is
// mounted (`lazyTabs`), the first tab shows the default slot, and every
// change is told through `tab-change`.
//
// @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/specs/admin-settings-tabs/spec.md#requirement-req-versioniq-ast-002-a-tab-has-its-own-address
import { vi } from 'vitest'
import { defineComponent, h } from 'vue'

type Tab = { id: string, label: string }

/**
 * The tab id in the address fragment, or ''.
 *
 * @return The fragment without its '#'.
 */
function fragment (): string {
	return window.location.hash.replace(/^#/, '')
}

export const CnAdminSettingsShellStub = defineComponent({
	name: 'CnAdminSettingsShell',
	inheritAttrs: false,
	props: {
		tabs: { type: Array as () => Tab[], default: () => [] },
		tabInFragment: { type: Boolean, default: false },
		lazyTabs: { type: Boolean, default: false },
		look: { type: String, default: '' },
		tabsVariant: { type: String, default: '' },
		title: { type: String, default: '' },
		description: { type: String, default: '' },
		appId: { type: String, default: '' },
		appName: { type: String, default: '' },
		showReimport: { type: Boolean, default: true },
	},
	emits: ['tab-change'],
	data () {
		return { chosen: fragment() }
	},
	computed: {
		activeId (): string {
			const ids = this.tabs.map((tab) => tab.id)
			return ids.includes(this.chosen) ? this.chosen : (ids[0] ?? '')
		},
	},
	mounted () {
		if (this.tabs.length > 0 && this.activeId !== this.tabs[0].id) {
			this.$emit('tab-change', this.activeId)
		}
		window.addEventListener('hashchange', this.onHashChange)
	},
	beforeUnmount () {
		window.removeEventListener('hashchange', this.onHashChange)
	},
	methods: {
		onHashChange (): void {
			const id = fragment()
			if (id === '' || id === this.chosen || !this.tabs.some((tab) => tab.id === id)) {
				return
			}
			this.chosen = id
			this.$emit('tab-change', id)
		},
		pick (id: string): void {
			if (id === this.activeId) {
				return
			}
			this.chosen = id
			window.history.pushState(window.history.state, '', `#${id}`)
			this.$emit('tab-change', id)
		},
	},
	render () {
		const onFirstTab = this.tabs.length === 0 || this.activeId === this.tabs[0].id
		const strip = h('div', { role: 'tablist', 'data-testid': 'cn-admin-settings-tabs' }, this.tabs.map((tab) => h('button', {
			type: 'button',
			role: 'tab',
			'data-tab': tab.id,
			'aria-selected': tab.id === this.activeId ? 'true' : 'false',
			onClick: () => this.pick(tab.id),
		}, tab.label)))
		const panels = this.tabs
			.filter((tab) => !this.lazyTabs || tab.id === this.activeId)
			.map((tab) => h('div', { 'data-panel': tab.id, hidden: tab.id !== this.activeId }, this.$slots[`tab-${tab.id}`]?.()))

		return h('div', { 'data-testid': 'cn-admin-settings-shell' }, [strip, ...panels, onFirstTab ? this.$slots.default?.() : null])
	},
})

// The dialogs mount CnDialog, which renders NcDialog: serve whatever NcDialog the spec
// mocks (or the real one), so the specs keep reading the dialog as before.
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnAdminSettingsShell: CnAdminSettingsShellStub,
	CnDialog: (await import('@nextcloud/vue/components/NcDialog')).default,
}))
