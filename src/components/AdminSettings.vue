<!--
  - SPDX-FileCopyrightText: 2026 pierrearma
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="discord-mail-router-settings">
		<NcSettingsSection
			:name="t('discord_mail_router', 'Discord Mail Router')"
			:description="t('discord_mail_router', 'Selectively route outgoing Nextcloud notifications targeting your virtual Discord domains to Discord Direct Messages or channels while keeping standard email delivery untouched.')">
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
						:label="t('discord_mail_router', 'Target virtual domain (Direct Messages)')"
						placeholder="id.discord"
						:helper-text="t('discord_mail_router', 'Recipients formatted as <discord_user_id>@<domain> (e.g. 193737921407221760@id.discord) are routed to Discord DMs and never sent via SMTP.')" />
				</div>

				<div class="discord-mail-router-settings__field">
					<NcTextField
						v-model="channelTargetDomain"
						:label="t('discord_mail_router', 'Target virtual domain (Channels)')"
						placeholder="channel.discord"
						:helper-text="t('discord_mail_router', 'Recipients formatted as <discord_channel_id>@<domain> (e.g. 123456789012345678@channel.discord) are posted directly to Discord channels by the bot.')" />
				</div>

				<div class="discord-mail-router-settings__field">
					<NcTextArea
						v-model="allowedChannelIdsInput"
						:label="t('discord_mail_router', 'Allowed Discord Channel IDs (optional)')"
						placeholder="123456789012345678"
						:helper-text="t('discord_mail_router', 'Leave empty to allow every channel where the bot has Send Messages permission. Otherwise enter allowed 17–20 digit channel IDs (one per line or comma-separated).')" />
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
			:name="t('discord_mail_router', 'Test Discord delivery')"
			:description="t('discord_mail_router', 'Send a test Embed to a Discord user (DM) or channel to verify your Bot Token and permissions.')">
			<form class="discord-mail-router-settings__test-form" @submit.prevent="sendTestMessage">
				<fieldset class="discord-mail-router-settings__fieldset">
					<legend class="discord-mail-router-settings__legend">
						{{ t('discord_mail_router', 'Target type') }}
					</legend>

					<NcCheckboxRadioSwitch
						v-model="testTargetType"
						type="radio"
						name="test_target_type"
						value="dm">
						{{ t('discord_mail_router', 'Direct Message (User ID)') }}
					</NcCheckboxRadioSwitch>

					<NcCheckboxRadioSwitch
						v-model="testTargetType"
						type="radio"
						name="test_target_type"
						value="channel">
						{{ t('discord_mail_router', 'Discord Channel (Channel ID)') }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<NcTextField
					v-model="testDiscordId"
					:label="testTargetType === 'channel'
						? t('discord_mail_router', 'Discord Channel ID (snowflake)')
						: t('discord_mail_router', 'Discord User ID (snowflake)')"
					placeholder="193737921407221760"
					maxlength="20"
					:helper-text="testTargetType === 'channel'
						? t('discord_mail_router', 'The bot must be in the server and have View Channel, Send Messages, and Embed Links permissions on this channel.')
						: t('discord_mail_router', 'The bot and recipient must share at least one Discord server and allow DMs from server members.')" />

				<NcButton
					type="submit"
					variant="secondary"
					:disabled="testing || !botTokenConfigured">
					{{ testing
						? t('discord_mail_router', 'Sending…')
						: (testTargetType === 'channel'
							? t('discord_mail_router', 'Send test channel message')
							: t('discord_mail_router', 'Send test DM')) }}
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

<script setup lang="ts">
import { computed, ref } from 'vue'
import axios, { isAxiosError } from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import type {
	ApiErrorBody,
	AttachmentMode,
	DiscordTargetType,
	FeedbackMessage,
	RouterSettingsState,
	SaveSettingsPayload,
	TestDmResponse,
} from '../types'

const DEFAULT_SETTINGS: RouterSettingsState = {
	enabled: true,
	botTokenConfigured: false,
	targetDomain: 'id.discord',
	channelTargetDomain: 'channel.discord',
	allowedChannelIds: [],
	attachmentMode: 'transfer',
	embedColor: '#0082C9',
}

function normalizeAttachmentMode(value: unknown): AttachmentMode {
	if (value === 'transfer' || value === 'list_only' || value === 'ignore') {
		return value
	}
	return 'transfer'
}

function extractErrorMessage(error: unknown, fallback: string): string {
	if (isAxiosError<ApiErrorBody>(error)) {
		return error.response?.data?.error ?? error.message ?? fallback
	}
	if (error instanceof Error && error.message !== '') {
		return error.message
	}
	return fallback
}

const initial = loadState<RouterSettingsState>('discord_mail_router', 'settings', DEFAULT_SETTINGS)

const enabled = ref<boolean>(Boolean(initial.enabled))
const botTokenConfigured = ref<boolean>(Boolean(initial.botTokenConfigured))
const botTokenInput = ref<string>('')
const targetDomain = ref<string>(String(initial.targetDomain ?? DEFAULT_SETTINGS.targetDomain))
const channelTargetDomain = ref<string>(String(initial.channelTargetDomain ?? DEFAULT_SETTINGS.channelTargetDomain))
const allowedChannelIdsInput = ref<string>(
	Array.isArray(initial.allowedChannelIds) ? initial.allowedChannelIds.join('\n') : '',
)
const attachmentMode = ref<AttachmentMode>(normalizeAttachmentMode(initial.attachmentMode))
const embedColor = ref<string>(String(initial.embedColor ?? DEFAULT_SETTINGS.embedColor))

const saving = ref<boolean>(false)
const saveFeedback = ref<FeedbackMessage | null>(null)

const testTargetType = ref<DiscordTargetType>('dm')
const testDiscordId = ref<string>('')
const testing = ref<boolean>(false)
const testFeedback = ref<FeedbackMessage | null>(null)

const embedColorPicker = computed<string>({
	get(): string {
		return /^#[0-9A-Fa-f]{6}$/.test(embedColor.value) ? embedColor.value : DEFAULT_SETTINGS.embedColor
	},
	set(val: string): void {
		embedColor.value = val.toUpperCase()
	},
})

function applyServerState(data: Partial<RouterSettingsState>): void {
	enabled.value = Boolean(data.enabled)
	botTokenConfigured.value = Boolean(data.botTokenConfigured)
	targetDomain.value = String(data.targetDomain ?? DEFAULT_SETTINGS.targetDomain)
	channelTargetDomain.value = String(data.channelTargetDomain ?? DEFAULT_SETTINGS.channelTargetDomain)
	allowedChannelIdsInput.value = Array.isArray(data.allowedChannelIds) ? data.allowedChannelIds.join('\n') : ''
	attachmentMode.value = normalizeAttachmentMode(data.attachmentMode)
	embedColor.value = String(data.embedColor ?? DEFAULT_SETTINGS.embedColor)
}

async function saveSettings(): Promise<void> {
	saving.value = true
	saveFeedback.value = null

	try {
		const payload: SaveSettingsPayload = {
			enabled: enabled.value,
			targetDomain: targetDomain.value.trim(),
			channelTargetDomain: channelTargetDomain.value.trim(),
			allowedChannelIds: allowedChannelIdsInput.value.trim(),
			attachmentMode: attachmentMode.value,
			embedColor: embedColor.value.trim(),
		}
		if (botTokenInput.value.trim() !== '') {
			payload.botToken = botTokenInput.value.trim()
		}

		const response = await axios.put<RouterSettingsState>(
			generateUrl('/apps/discord_mail_router/api/settings'),
			payload,
		)
		applyServerState(response.data)
		botTokenInput.value = ''
		saveFeedback.value = {
			type: 'success',
			message: t('discord_mail_router', 'Settings saved successfully.'),
		}
	} catch (error: unknown) {
		saveFeedback.value = {
			type: 'error',
			message: extractErrorMessage(error, t('discord_mail_router', 'Failed to save settings.')),
		}
	} finally {
		saving.value = false
	}
}

async function clearToken(): Promise<void> {
	saving.value = true
	saveFeedback.value = null

	try {
		const payload: SaveSettingsPayload = { clearBotToken: true }
		const response = await axios.put<RouterSettingsState>(
			generateUrl('/apps/discord_mail_router/api/settings'),
			payload,
		)
		applyServerState(response.data)
		botTokenInput.value = ''
		saveFeedback.value = {
			type: 'info',
			message: t('discord_mail_router', 'Bot Token removed.'),
		}
	} catch (error: unknown) {
		saveFeedback.value = {
			type: 'error',
			message: extractErrorMessage(error, t('discord_mail_router', 'Failed to remove Bot Token.')),
		}
	} finally {
		saving.value = false
	}
}

async function sendTestMessage(): Promise<void> {
	testing.value = true
	testFeedback.value = null

	try {
		const response = await axios.post<TestDmResponse>(
			generateUrl('/apps/discord_mail_router/api/test'),
			{
				discordId: testDiscordId.value.trim(),
				targetType: testTargetType.value,
			},
		)
		testFeedback.value = {
			type: 'success',
			message: response.data?.message ?? (
				testTargetType.value === 'channel'
					? t('discord_mail_router', 'Test channel message sent successfully.')
					: t('discord_mail_router', 'Test Direct Message sent successfully.')
			),
		}
	} catch (error: unknown) {
		testFeedback.value = {
			type: 'error',
			message: extractErrorMessage(error, t('discord_mail_router', 'Failed to send test message.')),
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
