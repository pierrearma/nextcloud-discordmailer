<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Config;

use OCA\DiscordMailRouter\AppInfo\Application;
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
	public const KEY_ATTACHMENT_MODE = 'attachment_mode';
	public const KEY_EMBED_COLOR = 'embed_color';

	public const DEFAULT_TARGET_DOMAIN = 'id.discord';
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
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_TARGET_DOMAIN, $normalized);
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
	 * @return array{enabled: bool, botTokenConfigured: bool, targetDomain: string, attachmentMode: string, embedColor: string}
	 */
	public function toPublicArray(): array {
		return [
			'enabled' => $this->isEnabled(),
			'botTokenConfigured' => $this->hasBotToken(),
			'targetDomain' => $this->getTargetDomain(),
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
