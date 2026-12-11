<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

/**
 * Built Discord DM payload ready for transmission via DiscordApiClient.
 */
class DiscordPayload {
	/**
	 * @param array<string, mixed> $embed Discord API v10 Embed object
	 * @param list<DiscordAttachment> $attachments Attachments eligible for multipart upload
	 */
	public function __construct(
		public readonly array $embed,
		public readonly array $attachments = [],
	) {
	}
}
