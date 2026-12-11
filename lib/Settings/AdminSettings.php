<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Settings;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Admin settings form provider.
 *
 * Supplies public settings (never the raw bot token) via IInitialState and loads
 * the compiled Vue 3 / @nextcloud/vue bundle + l10n catalog.
 */
class AdminSettings implements ISettings {
	public function __construct(
		private RouterConfig $config,
		private IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('settings', $this->config->toPublicArray());

		Util::addTranslations(Application::APP_ID);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-admin');

		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 50;
	}
}
