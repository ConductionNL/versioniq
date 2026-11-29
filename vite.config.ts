// SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'path'

export default createAppConfig(
	{
		main: resolve(join('src', 'main.js')),
	},
	{
		createEmptyCSSEntryPoints: true,
		extractLicenseInformation: true,
		thirdPartyLicense: false,
		// @nextcloud/vite-config turns code splitting off for a single entry,
		// which inlines every dynamic import and puts the whole of
		// @conduction/nextcloud-vue in one 3.3 MB file. Split, the admin page
		// loads about 2.0 MB statically and the rest when it is needed
		// (admin-settings-tabs, task 2.3).
		codeSplitting: true,
	},
)
