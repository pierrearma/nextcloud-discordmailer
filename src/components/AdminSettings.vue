<!--
  - SPDX-FileCopyrightText: 2026 pierrearma
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="discord-mail-router-settings">
		<NcSettingsSection
			:name="t('discord_mail_router', 'Discord Mail Router')"
			:description="t('discord_mail_router', 'Selectively route outgoing Nextcloud notifications targeting your virtual Discord domain to Discord Direct Messages while keeping standard email delivery untouched.')">
			<form class="discord-mail-router-settings__form" @submit.prevent="saveSettings">
				<NcCheckboxRadioSwitch
					v-model="enabled"
					type="switch">
					{{ t('discord_mail_router', 'Enable Discord Mail Router') }}
				</NcCheckboxRadioSwitch>

				<div class="discord-mail-router-settings__field">
					<NcPasswordField
						v-model="botTokenInput"
						:label="t('discord_mail_router', 'Discord Bot Token')"
						:placeholder="botTokenConfigured
							? t('discord_mail_router', 'Token saved — enter a new value to replace it')
							: t('discord_mail_router', 'Paste your Discord Bot Token')"
						:helper-text="botTokenConfigured
							? t('discord_mail_router', 'A Bot Token is currently stored securely. Leave empty to keep the existing token.')
							: t('discord_mail_router', 'No Bot Token configured yet. You can also set it via occ config:app:set discord_mail_router bot_token --value=&quot;...&quot;.')"
						autocomplete="new-password" />

					<NcButton
						v-if="botTokenConfigured"
						type="button"
						variant="tertiary"
						class="discord-mail-router-settings__clear-token"
						:disabled="saving"
						@click="clearToken">
						{{ t('discord_mail_router', 'Remove saved token') }}
					</NcButton>
				</div>

				<div class="discord-mail-router-settings__field">
					<NcTextField
						v-model="targetDomain"
						:label="t('discord_mail_router', 'Target virtual domain')"
						placeholder="id.discord"
						:helper-text="t('discord_mail_router', 'Recipients formatted as <discord_user_id>@<domain> (e.g. 193737921407221760@id.discord) are routed to Discord DMs and never sent via SMTP.')" />
				</div>

				<fieldset class="discord-mail-router-settings__fieldset">
					<legend class="discord-mail-router-settings__legend">
						{{ t('discord_mail_router', 'Email attachment handling') }}
					</legend>
					<p class="discord-mail-router-settings__hint">
						{{ t('discord_mail_router', 'Inline template images such as the Nextcloud logo are always ignored. Calendar invitations (.ics) and regular attachments follow this rule:') }}
					</p>

					<NcCheckboxRadioSwitch
						v-model="attachmentMode"
						type="radio"
						name="attachment_mode"
						value="transfer">
						{{ t('discord_mail_router', 'Transfer attachments to Discord (up to 10 MB per file, list oversized files in Embed)') }}
					</NcCheckboxRadioSwitch>

					<NcCheckboxRadioSwitch
						v-model="attachmentMode"
						type="radio"
						name="attachment_mode"
						value="list_only">
						{{ t('discord_mail_router', 'List attachment names and sizes in the Embed without uploading files') }}
					</NcCheckboxRadioSwitch>

					<NcCheckboxRadioSwitch
						v-model="attachmentMode"
						type="radio"
						name="attachment_mode"
						value="ignore">
						{{ t('discord_mail_router', 'Ignore all attachments') }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<div class="discord-mail-router-settings__color-row">
					<NcTextField
						v-model="embedColor"
						:label="t('discord_mail_router', 'Discord Embed accent color (Hex)')"
						placeholder="#0082C9"
						maxlength="7" />
					<input
						v-model="embedColorPicker"
						type="color"
						class="discord-mail-router-settings__color-swatch"
						:aria-label="t('discord_mail_router', 'Pick Embed accent color')">
				</div>

				<div class="discord-mail-router-settings__actions">
					<NcButton
						type="submit"
						variant="primary"
						:disabled="saving">
						{{ saving
							? t('discord_mail_router', 'Saving…')
							: t('discord_mail_router', 'Save settings') }}
					</NcButton>
				</div>

				<NcNoteCard
					v-if="saveFeedback"
					:type="saveFeedback.type"
					role="status"
					aria-live="polite">
					{{ saveFeedback.message }}
				</NcNoteCard>
			</form>
		</NcSettingsSection>

		<NcSettingsSection
			:name="t('discord_mail_router', 'Test Discord Direct Message')"
			:description="t('discord_mail_router', 'Send a test Embed DM to verify your Bot Token and confirm that the bot can reach the target user.')">
			<form class="discord-mail-router-settings__test-form" @submit.prevent="sendTestDm">
				<NcTextField
					v-model="testDiscordId"
					:label="t('discord_mail_router', 'Discord User ID (snowflake)')"
					placeholder="193737921407221760"
					maxlength="20"
					:helper-text="t('discord_mail_router', 'The bot and recipient must share at least one Discord server and allow DMs from server members.')" />

				<NcButton
					type="submit"
					variant="secondary"
					:disabled="testing || !botTokenConfigured">
					{{ testing
						? t('discord_mail_router', 'Sending…')
						: t('discord_mail_router', 'Send test DM') }}
				</NcButton>
			</form>

			<NcNoteCard
				v-if="testFeedback"
				:type="testFeedback.type"
				role="status"
				aria-live="polite"
				class="discord-mail-router-settings__test-feedback">
				{{ testFeedback.message }}
			</NcNoteCard>
		</NcSettingsSection>
	</div>
</template>

<script setup>
import { computed, ref } from 'vue'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const initial = loadState('discord_mail_router', 'settings', {
	enabled: true,
	botTokenConfigured: false,
	targetDomain: 'id.discord',
	attachmentMode: 'transfer',
	embedColor: '#0082C9',
})

const enabled = ref(Boolean(initial.enabled))
const botTokenConfigured = ref(Boolean(initial.botTokenConfigured))
const botTokenInput = ref('')
const targetDomain = ref(String(initial.targetDomain ?? 'id.discord'))
const attachmentMode = ref(String(initial.attachmentMode ?? 'transfer'))
const embedColor = ref(String(initial.embedColor ?? '#0082C9'))

const saving = ref(false)
const saveFeedback = ref(null)

const testDiscordId = ref('')
const testing = ref(false)
const testFeedback = ref(null)

const embedColorPicker = computed({
	get() {
		return /^#[0-9A-Fa-f]{6}$/.test(embedColor.value) ? embedColor.value : '#0082C9'
	},
	set(val) {
		embedColor.value = val.toUpperCase()
	},
})

function applyServerState(data) {
	enabled.value = Boolean(data.enabled)
	botTokenConfigured.value = Boolean(data.botTokenConfigured)
	targetDomain.value = String(data.targetDomain ?? 'id.discord')
	attachmentMode.value = String(data.attachmentMode ?? 'transfer')
	embedColor.value = String(data.embedColor ?? '#0082C9')
}

async function saveSettings() {
	saving.value = true
	saveFeedback.value = null

	try {
		const payload = {
			enabled: enabled.value,
			targetDomain: targetDomain.value.trim(),
			attachmentMode: attachmentMode.value,
			embedColor: embedColor.value.trim(),
		}
		if (botTokenInput.value.trim() !== '') {
			payload.botToken = botTokenInput.value.trim()
		}

		const response = await axios.put(
			generateUrl('/apps/discord_mail_router/api/settings'),
			payload,
		)
		applyServerState(response.data)
		botTokenInput.value = ''
		saveFeedback.value = {
			type: 'success',
			message: t('discord_mail_router', 'Settings saved successfully.'),
		}
	} catch (error) {
		saveFeedback.value = {
			type: 'error',
			message: error.response?.data?.error ?? error.message ?? t('discord_mail_router', 'Failed to save settings.'),
		}
	} finally {
		saving.value = false
	}
}

async function clearToken() {
	saving.value = true
	saveFeedback.value = null

	try {
		const response = await axios.put(
			generateUrl('/apps/discord_mail_router/api/settings'),
			{ clearBotToken: true },
		)
		applyServerState(response.data)
		botTokenInput.value = ''
		saveFeedback.value = {
			type: 'info',
			message: t('discord_mail_router', 'Bot Token removed.'),
		}
	} catch (error) {
		saveFeedback.value = {
			type: 'error',
			message: error.response?.data?.error ?? error.message ?? t('discord_mail_router', 'Failed to remove Bot Token.'),
		}
	} finally {
		saving.value = false
	}
}

async function sendTestDm() {
	testing.value = true
	testFeedback.value = null

	try {
		const response = await axios.post(
			generateUrl('/apps/discord_mail_router/api/test'),
			{ discordId: testDiscordId.value.trim() },
		)
		testFeedback.value = {
			type: 'success',
			message: response.data?.message ?? t('discord_mail_router', 'Test Direct Message sent successfully.'),
		}
	} catch (error) {
		testFeedback.value = {
			type: 'error',
			message: error.response?.data?.error ?? error.message ?? t('discord_mail_router', 'Failed to send test message.'),
		}
	} finally {
		testing.value = false
	}
}
</script>

<style scoped>
.discord-mail-router-settings__form,
.discord-mail-router-settings__test-form {
	display: flex;
	flex-direction: column;
	gap: 16px;
	max-width: 600px;
}

.discord-mail-router-settings__field {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.discord-mail-router-settings__clear-token {
	align-self: flex-start;
}

.discord-mail-router-settings__fieldset {
	border: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.discord-mail-router-settings__legend {
	font-weight: 600;
	margin-bottom: 4px;
}

.discord-mail-router-settings__hint {
	color: var(--color-text-maxcontrast);
	margin: 0 0 6px 0;
	font-size: 0.9em;
}

.discord-mail-router-settings__color-row {
	display: flex;
	align-items: flex-end;
	gap: 12px;
	max-width: 280px;
}

.discord-mail-router-settings__color-swatch {
	width: 44px;
	height: 44px;
	padding: 2px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius);
	background: transparent;
	cursor: pointer;
	flex-shrink: 0;
}

.discord-mail-router-settings__actions {
	display: flex;
	gap: 12px;
	align-items: center;
}

.discord-mail-router-settings__test-feedback {
	max-width: 600px;
	margin-top: 12px;
}
</style>
