<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

use OCA\DiscordMailRouter\Config\RouterConfig;

/**
 * Partitions Nextcloud To/Cc/Bcc recipient arrays into classic SMTP recipients,
 * deduplicated valid Discord snowflake recipients, and invalid virtual-domain addresses.
 */
class RecipientSplitter {
	/**
	 * Discord snowflake IDs are 64-bit unsigned integers represented as 17 to 20 digits.
	 */
	public const SNOWFLAKE_PATTERN = '/^\d{17,20}$/';

	public const TARGET_TYPE_DM = 'dm';
	public const TARGET_TYPE_CHANNEL = 'channel';

	/**
	 * @param array<int|string, string> $to
	 * @param array<int|string, string> $cc
	 * @param array<int|string, string> $bcc
	 */
	public function partition(
		array $to,
		array $cc,
		array $bcc,
		string $targetDomain = RouterConfig::DEFAULT_TARGET_DOMAIN,
		string $channelTargetDomain = RouterConfig::DEFAULT_CHANNEL_TARGET_DOMAIN,
	): RecipientPartition {
		$normalizedDomain = RouterConfig::normalizeDomain($targetDomain);
		$normalizedChannelDomain = RouterConfig::normalizeDomain($channelTargetDomain);

		$seenDiscordIds = [];
		$discordRecipients = [];
		$invalidDiscordAddresses = [];

		$classicTo = $this->splitField($to, $normalizedDomain, $normalizedChannelDomain, $seenDiscordIds, $discordRecipients, $invalidDiscordAddresses);
		$classicCc = $this->splitField($cc, $normalizedDomain, $normalizedChannelDomain, $seenDiscordIds, $discordRecipients, $invalidDiscordAddresses);
		$classicBcc = $this->splitField($bcc, $normalizedDomain, $normalizedChannelDomain, $seenDiscordIds, $discordRecipients, $invalidDiscordAddresses);

		return new RecipientPartition(
			$classicTo,
			$classicCc,
			$classicBcc,
			$discordRecipients,
			array_values(array_unique($invalidDiscordAddresses)),
		);
	}

	public static function isValidSnowflake(string $id): bool {
		return (bool)preg_match(self::SNOWFLAKE_PATTERN, $id);
	}

	/**
	 * Extracts the Discord user snowflake ID from an email address if it matches the DM target domain.
	 * Returns null if the address does not target the domain or has an invalid snowflake.
	 */
	public static function extractDiscordId(string $email, string $targetDomain): ?string {
		return self::extractSnowflakeForDomain($email, $targetDomain);
	}

	/**
	 * Extracts the Discord channel snowflake ID from an email address if it matches the channel target domain.
	 * Returns null if the address does not target the domain or has an invalid snowflake.
	 */
	public static function extractChannelId(string $email, string $channelTargetDomain): ?string {
		return self::extractSnowflakeForDomain($email, $channelTargetDomain);
	}

	private static function extractSnowflakeForDomain(string $email, string $expectedDomain): ?string {
		$normalizedDomain = RouterConfig::normalizeDomain($expectedDomain);
		$parts = self::splitEmail($email);
		if ($parts === null) {
			return null;
		}
		[$localPart, $domain] = $parts;
		if ($domain !== $normalizedDomain) {
			return null;
		}
		return self::isValidSnowflake($localPart) ? $localPart : null;
	}

	/**
	 * @param array<int|string, string> $addresses
	 * @param array<string, true> $seenDiscordIds
	 * @param list<array{id: string, email: string, type: 'dm'|'channel'}> $discordRecipients
	 * @param list<string> $invalidDiscordAddresses
	 * @return array<int|string, string>
	 */
	private function splitField(
		array $addresses,
		string $normalizedDomain,
		string $normalizedChannelDomain,
		array &$seenDiscordIds,
		array &$discordRecipients,
		array &$invalidDiscordAddresses,
	): array {
		$classic = [];

		foreach ($addresses as $key => $value) {
			if (is_int($key)) {
				$email = trim($value);
				$displayName = null;
			} else {
				$email = trim($key);
				$displayName = $value;
			}

			$parts = self::splitEmail($email);
			if ($parts !== null) {
				$targetType = null;
				if ($parts[1] === $normalizedDomain) {
					$targetType = self::TARGET_TYPE_DM;
				} elseif ($normalizedChannelDomain !== '' && $parts[1] === $normalizedChannelDomain) {
					$targetType = self::TARGET_TYPE_CHANNEL;
				}

				if ($targetType !== null) {
					$localPart = $parts[0];
					if (self::isValidSnowflake($localPart)) {
						$dedupKey = $targetType . '_' . $localPart;
						if (!isset($seenDiscordIds[$dedupKey])) {
							$seenDiscordIds[$dedupKey] = true;
							$discordRecipients[] = [
								'id' => $localPart,
								'email' => $email,
								'type' => $targetType,
							];
						}
					} else {
						$invalidDiscordAddresses[] = $email;
					}
					continue;
				}
			}

			if ($displayName === null) {
				$classic[] = $value;
			} else {
				$classic[$key] = $displayName;
			}
		}

		return $classic;
	}

	/**
	 * @return array{0: string, 1: string}|null [localPart, lowercaseDomain]
	 */
	private static function splitEmail(string $email): ?array {
		$atPos = strrpos($email, '@');
		if ($atPos === false || $atPos === 0) {
			return null;
		}
		$localPart = substr($email, 0, $atPos);
		$domain = strtolower(trim(substr($email, $atPos + 1)));
		if ($domain === '') {
			return null;
		}
		return [$localPart, $domain];
	}
}
