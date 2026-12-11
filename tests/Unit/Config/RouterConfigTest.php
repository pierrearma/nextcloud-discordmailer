<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Config;

use OCA\DiscordMailRouter\Config\RouterConfig;
use PHPUnit\Framework\TestCase;

class RouterConfigTest extends TestCase {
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
}
