<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Config;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCP\IAppConfig;

/**
 * Typed configuration facade backed by OCP\IAppConfig.
 *
 * All keys can be configured both from the Nextcloud admin settings UI and via:
 *   occ config:app:set discord_mail_router <key> --value="..."
 */
class RouterConfig {
	// Never use 'enabled' — it is reserved by Nextcloud Core in oc_appconfig (string 'yes'/'no').
	public const KEY_ENABLED = 'routing_enabled';
	public const KEY_BOT_TOKEN = 'bot_token';
	public const KEY_TARGET_DOMAIN = 'target_domain';
	public const KEY_CHANNEL_TARGET_DOMAIN = 'channel_target_domain';
	public const KEY_ALLOWED_CHANNEL_IDS = 'allowed_channel_ids';
	public const KEY_ATTACHMENT_MODE = 'attachment_mode';
	public const KEY_EMBED_COLOR = 'embed_color';

	public const DEFAULT_TARGET_DOMAIN = 'id.discord';
	public const DEFAULT_CHANNEL_TARGET_DOMAIN = 'channel.discord';
	public const DEFAULT_EMBED_COLOR = '#0082C9';

	public const ATTACHMENT_MODE_TRANSFER = 'transfer';
	public const ATTACHMENT_MODE_LIST_ONLY = 'list_only';
	public const ATTACHMENT_MODE_IGNORE = 'ignore';

	/** @var list<string> */
	public const VALID_ATTACHMENT_MODES = [
		self::ATTACHMENT_MODE_TRANSFER,
		self::ATTACHMENT_MODE_LIST_ONLY,
		self::ATTACHMENT_MODE_IGNORE,
	];

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::KEY_ENABLED, true);
	}

	public function setEnabled(bool $enabled): void {
		$this->appConfig->setValueBool(Application::APP_ID, self::KEY_ENABLED, $enabled);
	}

	public function getBotToken(): string {
		return trim($this->appConfig->getValueString(Application::APP_ID, self::KEY_BOT_TOKEN, ''));
	}

	public function hasBotToken(): bool {
		return $this->getBotToken() !== '';
	}

	/**
	 * Stores the bot token marked as sensitive so Nextcloud hides it from system reports.
	 * Passing an empty string removes the stored token.
	 */
	public function setBotToken(string $token): void {
		$normalized = trim($token);
		if ($normalized === '') {
			$this->appConfig->deleteKey(Application::APP_ID, self::KEY_BOT_TOKEN);
			return;
		}

		// If the key was previously set via `occ config:app:set` without the sensitive flag,
		// flip the sensitive bit first so setValueString(..., sensitive: true) succeeds.
		if ($this->appConfig->hasKey(Application::APP_ID, self::KEY_BOT_TOKEN)
			&& !$this->appConfig->isSensitive(Application::APP_ID, self::KEY_BOT_TOKEN)) {
			$this->appConfig->updateSensitive(Application::APP_ID, self::KEY_BOT_TOKEN, true);
		}

		$this->appConfig->setValueString(Application::APP_ID, self::KEY_BOT_TOKEN, $normalized, false, true);
	}

	public function getTargetDomain(): string {
		$raw = $this->appConfig->getValueString(
			Application::APP_ID,
			self::KEY_TARGET_DOMAIN,
			self::DEFAULT_TARGET_DOMAIN,
		);
		$normalized = self::normalizeDomain($raw);
		return $normalized !== '' ? $normalized : self::DEFAULT_TARGET_DOMAIN;
	}

	public function setTargetDomain(string $domain): void {
		$normalized = self::normalizeDomain($domain);
		if (!self::isValidDomain($normalized)) {
			throw new \InvalidArgumentException('Invalid target domain.');
		}
		if ($normalized === $this->getChannelTargetDomain()) {
			throw new \InvalidArgumentException('Target domain must differ from channel target domain.');
		}
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_TARGET_DOMAIN, $normalized);
	}

	public function getChannelTargetDomain(): string {
		$raw = $this->appConfig->getValueString(
			Application::APP_ID,
			self::KEY_CHANNEL_TARGET_DOMAIN,
			self::DEFAULT_CHANNEL_TARGET_DOMAIN,
		);
		$normalized = self::normalizeDomain($raw);
		return $normalized !== '' ? $normalized : self::DEFAULT_CHANNEL_TARGET_DOMAIN;
	}

	public function setChannelTargetDomain(string $domain): void {
		$normalized = self::normalizeDomain($domain);
		if (!self::isValidDomain($normalized)) {
			throw new \InvalidArgumentException('Invalid channel target domain.');
		}
		if ($normalized === $this->getTargetDomain()) {
			throw new \InvalidArgumentException('Channel target domain must differ from user target domain.');
		}
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_CHANNEL_TARGET_DOMAIN, $normalized);
	}

	/**
	 * Returns the optional allowlist of Discord channel snowflake IDs.
	 * An empty array means all channels accessible to the bot are allowed.
	 *
	 * @return list<string>
	 */
	public function getAllowedChannelIds(): array {
		$raw = $this->appConfig->getValueString(Application::APP_ID, self::KEY_ALLOWED_CHANNEL_IDS, '');
		$tokens = self::parseAllowedChannelIds($raw);
		$valid = [];
		foreach ($tokens as $token) {
			if (RecipientSplitter::isValidSnowflake($token)) {
				$valid[] = $token;
			}
		}
		return array_values(array_unique($valid));
	}

	/**
	 * Sets the optional allowlist of Discord channel snowflake IDs.
	 * Passing an empty list clears the allowlist (allowing any channel the bot can access).
	 *
	 * @param list<string> $channelIds
	 */
	public function setAllowedChannelIds(array $channelIds): void {
		$normalized = [];
		foreach ($channelIds as $rawId) {
			$trimmed = trim($rawId);
			if ($trimmed === '') {
				continue;
			}
			if (!RecipientSplitter::isValidSnowflake($trimmed)) {
				throw new \InvalidArgumentException('Invalid Discord channel ID: ' . $trimmed);
			}
			$normalized[] = $trimmed;
		}

		$unique = array_values(array_unique($normalized));
		if ($unique === []) {
			$this->appConfig->deleteKey(Application::APP_ID, self::KEY_ALLOWED_CHANNEL_IDS);
			return;
		}

		$this->appConfig->setValueString(
			Application::APP_ID,
			self::KEY_ALLOWED_CHANNEL_IDS,
			implode(',', $unique),
		);
	}

	/**
	 * Checks whether a Discord channel snowflake ID is permitted by the allowlist.
	 * When no allowlist is configured (empty), every channel is allowed.
	 */
	public function isChannelAllowed(string $channelId): bool {
		$allowed = $this->getAllowedChannelIds();
		if ($allowed === []) {
			return true;
		}
		return in_array($channelId, $allowed, true);
	}

	/**
	 * Splits a raw comma/semicolon/whitespace-separated list of channel IDs into trimmed tokens.
	 *
	 * @return list<string>
	 */
	public static function parseAllowedChannelIds(string $raw): array {
		$trimmed = trim($raw);
		if ($trimmed === '') {
			return [];
		}
		$parts = preg_split('/[\s,;]+/', $trimmed);
		if ($parts === false) {
			return [];
		}
		$result = [];
		foreach ($parts as $part) {
			$token = trim($part);
			if ($token !== '') {
				$result[] = $token;
			}
		}
		return array_values(array_unique($result));
	}

	public function getAttachmentMode(): string {
		$mode = $this->appConfig->getValueString(
			Application::APP_ID,
			self::KEY_ATTACHMENT_MODE,
			self::ATTACHMENT_MODE_TRANSFER,
		);
		return in_array($mode, self::VALID_ATTACHMENT_MODES, true)
			? $mode
			: self::ATTACHMENT_MODE_TRANSFER;
	}

	public function setAttachmentMode(string $mode): void {
		if (!in_array($mode, self::VALID_ATTACHMENT_MODES, true)) {
			throw new \InvalidArgumentException('Invalid attachment mode.');
		}
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_ATTACHMENT_MODE, $mode);
	}

	public function getEmbedColorHex(): string {
		$raw = strtoupper(trim($this->appConfig->getValueString(
			Application::APP_ID,
			self::KEY_EMBED_COLOR,
			self::DEFAULT_EMBED_COLOR,
		)));
		return self::isValidHexColor($raw) ? $raw : self::DEFAULT_EMBED_COLOR;
	}

	public function getEmbedColorInt(): int {
		$hex = ltrim($this->getEmbedColorHex(), '#');
		return (int)hexdec($hex);
	}

	public function setEmbedColorHex(string $hex): void {
		$normalized = strtoupper(trim($hex));
		if (!str_starts_with($normalized, '#')) {
			$normalized = '#' . $normalized;
		}
		if (!self::isValidHexColor($normalized)) {
			throw new \InvalidArgumentException('Invalid hex color.');
		}
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_EMBED_COLOR, $normalized);
	}

	/**
	 * Returns admin-safe settings payload for initial state and API responses.
	 * Never includes the raw bot token.
	 *
	 * @return array{enabled: bool, botTokenConfigured: bool, targetDomain: string, channelTargetDomain: string, allowedChannelIds: list<string>, attachmentMode: string, embedColor: string}
	 */
	public function toPublicArray(): array {
		return [
			'enabled' => $this->isEnabled(),
			'botTokenConfigured' => $this->hasBotToken(),
			'targetDomain' => $this->getTargetDomain(),
			'channelTargetDomain' => $this->getChannelTargetDomain(),
			'allowedChannelIds' => $this->getAllowedChannelIds(),
			'attachmentMode' => $this->getAttachmentMode(),
			'embedColor' => $this->getEmbedColorHex(),
		];
	}

	public static function normalizeDomain(string $domain): string {
		$trimmed = strtolower(trim($domain));
		return ltrim($trimmed, '@');
	}

	public static function isValidDomain(string $domain): bool {
		if ($domain === '' || strlen($domain) > 253) {
			return false;
		}
		// Require at least two dot-separated DNS-like labels so Nextcloud's email validator accepts it.
		return (bool)preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain);
	}

	public static function isValidHexColor(string $color): bool {
		return (bool)preg_match('/^#[0-9A-Fa-f]{6}$/', $color);
	}
}
