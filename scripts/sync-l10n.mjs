#!/usr/bin/env node
/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Generates Nextcloud l10n/<lang>.js files from l10n/<lang>.json so PHP (OCP\IL10N)
 * and frontend (@nextcloud/l10n) translations always stay strictly in sync.
 */

import fs from 'node:fs'
import path from 'node:path'

const APP_ID = 'discord_mail_router'
const l10nDir = path.resolve(process.cwd(), 'l10n')

if (!fs.existsSync(l10nDir)) {
	console.error('l10n/ directory not found.')
	process.exit(1)
}

const jsonFiles = fs.readdirSync(l10nDir).filter((file) => file.endsWith('.json'))

for (const jsonFile of jsonFiles) {
	const jsonPath = path.join(l10nDir, jsonFile)
	const jsPath = path.join(l10nDir, jsonFile.replace(/\.json$/, '.js'))

	const data = JSON.parse(fs.readFileSync(jsonPath, 'utf8'))
	const translations = JSON.stringify(data.translations ?? {}, null, 4)
	const pluralForm = JSON.stringify(data.pluralForm ?? 'nplurals=2; plural=(n != 1);')

	const jsContent = `OC.L10N.register(\n    ${JSON.stringify(APP_ID)},\n    ${translations},\n${pluralForm});\n`
	fs.writeFileSync(jsPath, jsContent, 'utf8')
	console.log(`Generated ${path.relative(process.cwd(), jsPath)}`)
}
