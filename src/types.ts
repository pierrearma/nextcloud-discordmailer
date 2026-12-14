/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export type AttachmentMode = 'transfer' | 'list_only' | 'ignore'

export type DiscordTargetType = 'dm' | 'channel'

export interface RouterSettingsState {
	enabled: boolean
	botTokenConfigured: boolean
	targetDomain: string
	channelTargetDomain: string
	allowedChannelIds: string[]
	attachmentMode: AttachmentMode
	embedColor: string
}

export interface SaveSettingsPayload {
	enabled?: boolean
	botToken?: string
	clearBotToken?: boolean
	targetDomain?: string
	channelTargetDomain?: string
	allowedChannelIds?: string
	attachmentMode?: AttachmentMode
	embedColor?: string
}

export interface TestDmResponse {
	status: string
	message?: string
}

export interface ApiErrorBody {
	error?: string
}

export type FeedbackType = 'success' | 'error' | 'info' | 'warning'

export interface FeedbackMessage {
	type: FeedbackType
	message: string
}
