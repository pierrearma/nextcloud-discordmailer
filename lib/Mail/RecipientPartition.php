<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

/**
 * Result of partitioning To, Cc and Bcc recipients into SMTP vs Discord channels.
 */
class RecipientPartition {
	/**
	 * @param array<int|string, string> $classicTo Preserved Nextcloud address array
	 * @param array<int|string, string> $classicCc Preserved Nextcloud address array
	 * @param array<int|string, string> $classicBcc Preserved Nextcloud address array
	 * @param list<array{id: string, email: string, type: 'dm'|'channel'}> $discordRecipients Deduplicated Discord snowflake recipients (DMs and channels)
	 * @param list<string> $invalidDiscordAddresses Addresses matching virtual Discord domains with invalid snowflake local-part
	 */
	public function __construct(
		public readonly array $classicTo,
		public readonly array $classicCc,
		public readonly array $classicBcc,
		public readonly array $discordRecipients,
		public readonly array $invalidDiscordAddresses,
	) {
	}

	public function hasClassicRecipients(): bool {
		return $this->classicTo !== [] || $this->classicCc !== [] || $this->classicBcc !== [];
	}

	public function hasDiscordRecipients(): bool {
		return $this->discordRecipients !== [];
	}

	public function hasInvalidDiscordAddresses(): bool {
		return $this->invalidDiscordAddresses !== [];
	}

	public function hasOnlyClassicRecipients(): bool {
		return !$this->hasDiscordRecipients() && !$this->hasInvalidDiscordAddresses();
	}

	/**
	 * @return list<string>
	 */
	public function getDiscordAddresses(): array {
		return array_map(static fn (array $entry): string => $entry['email'], $this->discordRecipients);
	}
}
