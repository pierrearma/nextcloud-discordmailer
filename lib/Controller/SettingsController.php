<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Controller;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordMessageBuilder;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Admin-only REST controller for Discord Mail Router settings and test DM dispatch.
 *
 * All routes are deny-by-default (no #[NoAdminRequired], no #[PublicPage]) and CSRF-protected.
 */
class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private RouterConfig $config,
		private DiscordMessageBuilder $messageBuilder,
		private DiscordApiClient $discordApiClient,
		private IL10N $l10n,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Updates router settings. Never returns the raw Bot Token.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST, array<string, mixed>, array<string, string>>
	 */
	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function update(
		?bool $enabled = null,
		?string $botToken = null,
		bool $clearBotToken = false,
		?string $targetDomain = null,
		?string $channelTargetDomain = null,
		?string $allowedChannelIds = null,
		?string $attachmentMode = null,
		?string $embedColor = null,
	): DataResponse {
		try {
			$normalizedTargetDomain = null;
			if ($targetDomain !== null) {
				$normalizedTargetDomain = RouterConfig::normalizeDomain($targetDomain);
				if (!RouterConfig::isValidDomain($normalizedTargetDomain)) {
					return new DataResponse(
						['error' => $this->l10n->t('Invalid target domain. Use a valid domain such as "id.discord".')],
						Http::STATUS_BAD_REQUEST,
					);
				}
			}

			$normalizedChannelDomain = null;
			if ($channelTargetDomain !== null) {
				$normalizedChannelDomain = RouterConfig::normalizeDomain($channelTargetDomain);
				if (!RouterConfig::isValidDomain($normalizedChannelDomain)) {
					return new DataResponse(
						['error' => $this->l10n->t('Invalid channel target domain. Use a valid domain such as "channel.discord".')],
						Http::STATUS_BAD_REQUEST,
					);
				}
			}

			$effectiveTargetDomain = $normalizedTargetDomain ?? $this->config->getTargetDomain();
			$effectiveChannelDomain = $normalizedChannelDomain ?? $this->config->getChannelTargetDomain();
			if ($effectiveTargetDomain === $effectiveChannelDomain) {
				return new DataResponse(
					['error' => $this->l10n->t('User DM domain and channel domain must be different.')],
					Http::STATUS_BAD_REQUEST,
				);
			}

			$parsedAllowedChannelIds = null;
			if ($allowedChannelIds !== null) {
				$parsedAllowedChannelIds = RouterConfig::parseAllowedChannelIds($allowedChannelIds);
				foreach ($parsedAllowedChannelIds as $channelId) {
					if (!RecipientSplitter::isValidSnowflake($channelId)) {
						return new DataResponse(
							['error' => $this->l10n->t('Invalid Discord channel ID "%s" in allowlist. Each ID must be 17 to 20 digits.', [$channelId])],
							Http::STATUS_BAD_REQUEST,
						);
					}
				}
			}

			if ($attachmentMode !== null && !in_array($attachmentMode, RouterConfig::VALID_ATTACHMENT_MODES, true)) {
				return new DataResponse(
					['error' => $this->l10n->t('Invalid attachment handling mode.')],
					Http::STATUS_BAD_REQUEST,
				);
			}

			if ($embedColor !== null) {
				$normalizedColor = strtoupper(trim($embedColor));
				if (!str_starts_with($normalizedColor, '#')) {
					$normalizedColor = '#' . $normalizedColor;
				}
				if (!RouterConfig::isValidHexColor($normalizedColor)) {
					return new DataResponse(
						['error' => $this->l10n->t('Invalid embed color. Expected a 6-digit hex color like #0082C9.')],
						Http::STATUS_BAD_REQUEST,
					);
				}
			}

			if ($enabled !== null) {
				$this->config->setEnabled($enabled);
			}
			if ($clearBotToken) {
				$this->config->setBotToken('');
			} elseif ($botToken !== null && trim($botToken) !== '') {
				$this->config->setBotToken($botToken);
			}

			// If swapping domains in one request, write the non-colliding one first.
			if ($normalizedTargetDomain !== null && $normalizedChannelDomain !== null
				&& $normalizedTargetDomain === $this->config->getChannelTargetDomain()) {
				$this->config->setChannelTargetDomain($normalizedChannelDomain);
				$this->config->setTargetDomain($normalizedTargetDomain);
			} else {
				if ($normalizedTargetDomain !== null) {
					$this->config->setTargetDomain($normalizedTargetDomain);
				}
				if ($normalizedChannelDomain !== null) {
					$this->config->setChannelTargetDomain($normalizedChannelDomain);
				}
			}

			if ($parsedAllowedChannelIds !== null) {
				$this->config->setAllowedChannelIds($parsedAllowedChannelIds);
			}
			if ($attachmentMode !== null) {
				$this->config->setAttachmentMode($attachmentMode);
			}
			if ($embedColor !== null) {
				$this->config->setEmbedColorHex($embedColor);
			}

			return new DataResponse($this->config->toPublicArray(), Http::STATUS_OK);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	/**
	 * Sends a synchronous test message to a Discord user (DM) or channel snowflake ID.
	 *
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_BAD_GATEWAY, array<string, mixed>, array<string, string>>
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/test')]
	public function sendTest(
		string $discordId = '',
		string $targetType = RecipientSplitter::TARGET_TYPE_DM,
	): DataResponse {
		$normalizedType = strtolower(trim($targetType));
		if ($normalizedType !== RecipientSplitter::TARGET_TYPE_DM && $normalizedType !== RecipientSplitter::TARGET_TYPE_CHANNEL) {
			return new DataResponse(
				['error' => $this->l10n->t('Invalid Discord target type. Expected "dm" or "channel".')],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$isChannel = $normalizedType === RecipientSplitter::TARGET_TYPE_CHANNEL;
		$trimmedId = trim($discordId);
		if (!RecipientSplitter::isValidSnowflake($trimmedId)) {
			return new DataResponse(
				[
					'error' => $isChannel
						? $this->l10n->t('Invalid Discord channel ID. Enter a numeric ID between 17 and 20 digits.')
						: $this->l10n->t('Invalid Discord user ID. Enter a numeric ID between 17 and 20 digits.'),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!$this->config->hasBotToken()) {
			return new DataResponse(
				['error' => $this->l10n->t('Save a Discord Bot Token before sending a test message.')],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$payload = $this->messageBuilder->buildTestPayload($normalizedType);
		$result = $isChannel
			? $this->discordApiClient->sendChannelMessage($trimmedId, $payload, true)
			: $this->discordApiClient->sendDm($trimmedId, $payload, true);

		if ($result->isSent()) {
			return new DataResponse(
				[
					'message' => $isChannel
						? $this->l10n->t('Test message sent successfully to Discord channel %s.', [$trimmedId])
						: $this->l10n->t('Test Direct Message sent successfully to %s.', [$trimmedId]),
				],
				Http::STATUS_OK,
			);
		}

		$errorText = match (true) {
			$result->httpStatus === 401 => $this->l10n->t('Discord rejected the Bot Token (401 Unauthorized). Check that your token is valid.'),
			!$isChannel && $result->discordErrorCode === DiscordApiClient::DISCORD_ERR_CANNOT_DM_USER => $this->l10n->t('Cannot send messages to this user (code 50007). They may have disabled DMs or share no server with the bot.'),
			!$isChannel && $result->discordErrorCode === DiscordApiClient::DISCORD_ERR_UNKNOWN_USER => $this->l10n->t('Discord user ID %s was not found (code 10013).', [$trimmedId]),
			$isChannel && $result->discordErrorCode === DiscordApiClient::DISCORD_ERR_UNKNOWN_CHANNEL => $this->l10n->t('Discord channel ID %s was not found (code 10003).', [$trimmedId]),
			$isChannel && $result->discordErrorCode === DiscordApiClient::DISCORD_ERR_MISSING_ACCESS => $this->l10n->t('Bot lacks access to Discord channel %s (code 50001). Ensure the bot is in the server and can view the channel.', [$trimmedId]),
			$isChannel && $result->discordErrorCode === DiscordApiClient::DISCORD_ERR_MISSING_PERMISSIONS => $this->l10n->t('Bot lacks permissions to post in Discord channel %s (code 50013). Grant Send Messages and Embed Links.', [$trimmedId]),
			$result->httpStatus === 429 => $this->l10n->t('Discord rate limit reached. Please wait a moment and try again.'),
			default => $this->l10n->t('Discord delivery failed: %s', [$result->errorMessage]),
		};

		return new DataResponse(
			[
				'error' => $errorText,
				'httpStatus' => $result->httpStatus,
				'discordCode' => $result->discordErrorCode,
			],
			Http::STATUS_BAD_GATEWAY,
		);
	}
}
