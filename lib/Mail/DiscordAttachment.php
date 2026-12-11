<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

/**
 * Immutable representation of an email attachment prepared for Discord delivery.
 */
class DiscordAttachment {
	public function __construct(
		public readonly string $filename,
		public readonly string $contentType,
		public readonly string $body,
		public readonly int $size,
	) {
	}
}
