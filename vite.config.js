/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({
	admin: 'src/admin.ts',
}, {
	// Workaround for upstream @nextcloud/vite-config REUSELicensesPlugin infinite recursion on Windows drive roots.
	extractLicenseInformation: process.platform !== 'win32',
	emptyOutputDirectory: {
		additionalDirectories: ['css'],
	},
})
