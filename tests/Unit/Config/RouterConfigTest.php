<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Config;

use OCA\DiscordMailRouter\Config\RouterConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class RouterConfigTest extends TestCase {
	/**
	 * @param array<string, mixed> $store
	 */
	private function createConfig(array &$store): RouterConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$store): string {
				return isset($store[$key]) && is_string($store[$key])
					? $store[$key]
					: $default;
			},
		);
		$appConfig->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$store): bool {
				$store[$key] = $value;
				return true;
			},
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			static function (string $app, string $key) use (&$store): void {
				unset($store[$key]);
			},
		);
		$appConfig->method('getValueBool')->willReturn(true);

		return new RouterConfig($appConfig);
	}

	public function testAppConfigKeysDoNotCollideWithNextcloudCoreReservedKeys(): void {
		$reservedCoreKeys = [
			'enabled',
			'installed_version',
			'types',
			'signed',
			'ocsid',
		];

		$appKeys = [
			RouterConfig::KEY_ENABLED,
			RouterConfig::KEY_BOT_TOKEN,
			RouterConfig::KEY_TARGET_DOMAIN,
			RouterConfig::KEY_CHANNEL_TARGET_DOMAIN,
			RouterConfig::KEY_ALLOWED_CHANNEL_IDS,
			RouterConfig::KEY_ATTACHMENT_MODE,
			RouterConfig::KEY_EMBED_COLOR,
		];

		foreach ($appKeys as $key) {
			self::assertNotContains(
				$key,
				$reservedCoreKeys,
				sprintf('Config key "%s" collides with a Nextcloud core reserved oc_appconfig key.', $key),
			);
		}
	}

	public function testChannelTargetDomainDefaultsAndRejectsCollisionWithUserDomain(): void {
		$store = [];
		$config = $this->createConfig($store);

		self::assertSame('channel.discord', $config->getChannelTargetDomain());

		$config->setChannelTargetDomain('@Channels.Example.FR');
		self::assertSame('channels.example.fr', $config->getChannelTargetDomain());

		$this->expectException(\InvalidArgumentException::class);
		$config->setChannelTargetDomain('id.discord');
	}

	public function testTargetDomainRejectsCollisionWithChannelDomain(): void {
		$store = [];
		$config = $this->createConfig($store);

		$this->expectException(\InvalidArgumentException::class);
		$config->setTargetDomain('channel.discord');
	}

	public function testAllowedChannelIdsAllowlistBehavior(): void {
		$store = [];
		$config = $this->createConfig($store);

		// Empty allowlist allows any channel
		self::assertSame([], $config->getAllowedChannelIds());
		self::assertTrue($config->isChannelAllowed('123456789012345678'));

		// Configured allowlist restricts to listed channel IDs
		$config->setAllowedChannelIds(['123456789012345678', '987654321098765432', '123456789012345678']);
		self::assertSame(['123456789012345678', '987654321098765432'], $config->getAllowedChannelIds());
		self::assertTrue($config->isChannelAllowed('123456789012345678'));
		self::assertFalse($config->isChannelAllowed('555555555555555555'));

		// Clearing allowlist re-allows all channels
		$config->setAllowedChannelIds([]);
		self::assertSame([], $config->getAllowedChannelIds());
		self::assertTrue($config->isChannelAllowed('555555555555555555'));
	}

	public function testAllowedChannelIdsRejectsInvalidSnowflake(): void {
		$store = [];
		$config = $this->createConfig($store);

		$this->expectException(\InvalidArgumentException::class);
		$config->setAllowedChannelIds(['123456789012345678', 'not-a-snowflake']);
	}

	public function testParseAllowedChannelIdsSplitsWhitespaceCommasAndSemicolons(): void {
		$parsed = RouterConfig::parseAllowedChannelIds("123456789012345678, 987654321098765432\n555555555555555555;123456789012345678");
		self::assertSame([
			'123456789012345678',
			'987654321098765432',
			'555555555555555555',
		], $parsed);
	}
}
