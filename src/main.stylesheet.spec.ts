/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin page loads only this app's Vite entry, so the library stylesheet must come in through it:
 * without it the shell's underline tab strip draws as filled buttons and the board cards have no frame
 * (found in the admin-settings-tabs 2.2 pixel pass, 29 Nov 2026).
 *
 * @spec openspec/changes/archive/2026-12-01-admin-settings-tabs/tasks.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

describe('main entry', () => {
	it('loads the library stylesheet the admin shell is styled by', () => {
		const entry = readFileSync(resolve(__dirname, 'main.ts'), 'utf8')

		expect(entry).toMatch(/^import '@conduction\/nextcloud-vue\/dist\/nextcloud-vue\.css'$/m)
	})

	it('names a stylesheet the installed library ships', () => {
		const css = readFileSync(resolve(__dirname, '../node_modules/@conduction/nextcloud-vue/dist/nextcloud-vue.css'), 'utf8')

		expect(css).toContain('cn-tabs--underline')
	})
})
