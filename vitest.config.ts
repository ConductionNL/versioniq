// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
	plugins: [vue()],
	test: {
		environment: 'jsdom',
		include: ['src/**/*.spec.ts', 'tests/scripts/**/*.spec.ts'],
		css: false,
		// The admin settings shell's stand-in for every spec (see the file).
		setupFiles: ['tests/vitest/adminSettingsShellStub.ts'],
	},
})
