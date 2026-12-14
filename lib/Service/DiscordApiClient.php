<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Service;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordDeliveryResult;
use OCA\DiscordMailRouter\Mail\DiscordPayload;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * Discord REST API v10 client for delivering Direct Messages via a Discord Bot Token.
 *
 * - Caches DM channel IDs via OCP\ICacheFactory (TTL 24h) to halve API calls.
 * - Automatically invalidates and recreates the DM channel if Discord returns 10003 (Unknown Channel).
 * - Performs one quick synchronous retry on HTTP 429 when Retry-After <= 3s, and classifies longer
 *   rate-limits / 5xx / network failures as transient so RoutingMailer can schedule a background retry.
 * - Never logs the Bot Token or Authorization header.
 */
class DiscordApiClient {
	public const API_BASE_URL = 'https://discord.com/api/v10';
	public const DM_CACHE_PREFIX = 'discord_mail_router_dm_channels';
	public const DM_CACHE_TTL_SECONDS = 86400;
	public const HTTP_TIMEOUT_SECONDS = 10;
	public const MAX_SYNC_RATE_LIMIT_WAIT_SECONDS = 3.0;

	public const DISCORD_ERR_UNKNOWN_CHANNEL = 10003;
	public const DISCORD_ERR_UNKNOWN_USER = 10013;
	public const DISCORD_ERR_MISSING_ACCESS = 50001;
	public const DISCORD_ERR_CANNOT_DM_USER = 50007;
	public const DISCORD_ERR_MISSING_PERMISSIONS = 50013;

	/** @var callable(int): void */
	private $sleepMicros;

	/**
	 * @param (callable(int): void)|null $sleepMicros Optional sleep hook for deterministic unit testing
	 */
	public function __construct(
		private IClientService $clientService,
		private ICacheFactory $cacheFactory,
		private RouterConfig $config,
		private LoggerInterface $logger,
		?callable $sleepMicros = null,
	) {
		$this->sleepMicros = $sleepMicros ?? static function (int $microseconds): void {
			if ($microseconds > 0) {
				usleep($microseconds);
			}
		};
	}

	public function sendDm(string $discordUserId, DiscordPayload $payload, bool $allowQuickRetry = true): DiscordDeliveryResult {
		$token = $this->config->getBotToken();
		if ($token === '') {
			$this->logger->error(
				'Cannot send Discord DM to user {userId}: Bot Token is not configured.',
				['app' => Application::APP_ID, 'userId' => $discordUserId],
			);
			return DiscordDeliveryResult::permanentFailure('Discord Bot Token is not configured.');
		}

		$channelResult = $this->resolveDmChannelId($discordUserId, $token, $allowQuickRetry);
		if ($channelResult instanceof DiscordDeliveryResult) {
			return $channelResult;
		}
		$channelId = $channelResult;

		$result = $this->postMessage($channelId, $payload, $token, $allowQuickRetry);

		// If the cached channel no longer exists (10003), invalidate cache and recreate once.
		if ($result->httpStatus === 404 && $result->discordErrorCode === self::DISCORD_ERR_UNKNOWN_CHANNEL) {
			$this->invalidateCachedChannel($discordUserId);
			$refreshedChannel = $this->resolveDmChannelId($discordUserId, $token, false);
			if ($refreshedChannel instanceof DiscordDeliveryResult) {
				return $refreshedChannel;
			}
			$result = $this->postMessage($refreshedChannel, $payload, $token, false);
		}

		$this->logDeliveryOutcome($discordUserId, $result, RecipientSplitter::TARGET_TYPE_DM);

		return $result;
	}

	/**
	 * Posts a Discord message directly to a guild text channel, announcement channel, or thread.
	 */
	public function sendChannelMessage(string $discordChannelId, DiscordPayload $payload, bool $allowQuickRetry = true): DiscordDeliveryResult {
		$token = $this->config->getBotToken();
		if ($token === '') {
			$this->logger->error(
				'Cannot send Discord message to channel {channelId}: Bot Token is not configured.',
				['app' => Application::APP_ID, 'channelId' => $discordChannelId],
			);
			return DiscordDeliveryResult::permanentFailure('Discord Bot Token is not configured.');
		}

		$result = $this->postMessage($discordChannelId, $payload, $token, $allowQuickRetry);
		$this->logDeliveryOutcome($discordChannelId, $result, RecipientSplitter::TARGET_TYPE_CHANNEL);

		return $result;
	}

	/**
	 * @return string|DiscordDeliveryResult Channel ID on success, or failure result
	 */
	private function resolveDmChannelId(string $discordUserId, string $token, bool $allowQuickRetry): string|DiscordDeliveryResult {
		$cache = $this->cacheFactory->createDistributed(self::DM_CACHE_PREFIX);
		$cacheKey = 'dm_' . $discordUserId;
		$cached = $cache->get($cacheKey);
		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$url = self::API_BASE_URL . '/users/@me/channels';
		$options = [
			'headers' => $this->buildAuthHeaders($token),
			'json' => ['recipient_id' => $discordUserId],
			'timeout' => self::HTTP_TIMEOUT_SECONDS,
			'http_errors' => false,
		];

		$responseOrFailure = $this->executePostWithQuickRateLimitRetry($url, $options, $allowQuickRetry);
		if ($responseOrFailure instanceof DiscordDeliveryResult) {
			$this->logDeliveryOutcome($discordUserId, $responseOrFailure);
			return $responseOrFailure;
		}

		$status = $responseOrFailure->getStatusCode();
		$decoded = $this->decodeJsonBody($responseOrFailure);

		if ($status >= 200 && $status < 300 && isset($decoded['id']) && is_string($decoded['id'])) {
			$channelId = $decoded['id'];
			$cache->set($cacheKey, $channelId, self::DM_CACHE_TTL_SECONDS);
			return $channelId;
		}

		$failure = $this->classifyErrorResponse($responseOrFailure, $decoded);
		$this->logDeliveryOutcome($discordUserId, $failure);
		return $failure;
	}

	private function postMessage(string $channelId, DiscordPayload $payload, string $token, bool $allowQuickRetry): DiscordDeliveryResult {
		$url = self::API_BASE_URL . '/channels/' . rawurlencode($channelId) . '/messages';
		$options = [
			'headers' => $this->buildAuthHeaders($token),
			'timeout' => self::HTTP_TIMEOUT_SECONDS,
			'http_errors' => false,
		];

		if ($payload->attachments === []) {
			$options['json'] = [
				'embeds' => [$payload->embed],
			];
		} else {
			$attachmentsMeta = [];
			$multipart = [];

			foreach ($payload->attachments as $index => $attachment) {
				$attachmentsMeta[] = [
					'id' => $index,
					'filename' => $attachment->filename,
				];
				$multipart[] = [
					'name' => 'files[' . $index . ']',
					'contents' => $attachment->body,
					'filename' => $attachment->filename,
					'headers' => [
						'Content-Type' => $attachment->contentType,
					],
				];
			}

			$payloadJson = json_encode([
				'embeds' => [$payload->embed],
				'attachments' => $attachmentsMeta,
			], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

			array_unshift($multipart, [
				'name' => 'payload_json',
				'contents' => $payloadJson,
				'headers' => [
					'Content-Type' => 'application/json',
				],
			]);

			$options['multipart'] = $multipart;
		}

		$responseOrFailure = $this->executePostWithQuickRateLimitRetry($url, $options, $allowQuickRetry);
		if ($responseOrFailure instanceof DiscordDeliveryResult) {
			return $responseOrFailure;
		}

		$status = $responseOrFailure->getStatusCode();
		if ($status >= 200 && $status < 300) {
			return DiscordDeliveryResult::sent($status);
		}

		$decoded = $this->decodeJsonBody($responseOrFailure);
		return $this->classifyErrorResponse($responseOrFailure, $decoded);
	}

	/**
	 * Executes a POST request and performs one short synchronous retry if Discord returns 429
	 * with a Retry-After duration <= MAX_SYNC_RATE_LIMIT_WAIT_SECONDS.
	 *
	 * @param array<string, mixed> $options
	 */
	private function executePostWithQuickRateLimitRetry(string $url, array $options, bool $allowQuickRetry): IResponse|DiscordDeliveryResult {
		$client = $this->clientService->newClient();

		for ($attempt = 0; $attempt < 2; $attempt++) {
			try {
				$response = $client->post($url, $options);
			} catch (\Throwable $e) {
				return DiscordDeliveryResult::transientFailure(
					'Discord HTTP request failed: ' . $e->getMessage(),
				);
			}

			if ($response->getStatusCode() !== 429 || !$allowQuickRetry || $attempt > 0) {
				return $response;
			}

			$decoded = $this->decodeJsonBody($response);
			$retryAfter = $this->extractRetryAfter($response, $decoded);
			if ($retryAfter === null || $retryAfter > self::MAX_SYNC_RATE_LIMIT_WAIT_SECONDS) {
				return $response;
			}

			// Sleep the exact Retry-After + 50ms safety margin, then retry once immediately.
			($this->sleepMicros)((int)ceil(($retryAfter + 0.05) * 1_000_000.0));
		}

		return DiscordDeliveryResult::transientFailure('Discord request exhausted synchronous retry.');
	}

	/**
	 * @param array<string, mixed> $decoded
	 */
	private function classifyErrorResponse(IResponse $response, array $decoded): DiscordDeliveryResult {
		$status = $response->getStatusCode();
		$discordCode = isset($decoded['code']) && is_int($decoded['code']) ? $decoded['code'] : null;
		$message = isset($decoded['message']) && is_string($decoded['message'])
			? $decoded['message']
			: ('HTTP ' . $status);

		if ($status === 429) {
			$retryAfter = $this->extractRetryAfter($response, $decoded) ?? 10.0;
			return DiscordDeliveryResult::transientFailure(
				'Discord rate limit hit: ' . $message,
				$status,
				$discordCode,
				$retryAfter,
			);
		}

		if ($status >= 500 || $status === 408) {
			return DiscordDeliveryResult::transientFailure(
				'Discord server error (' . $status . '): ' . $message,
				$status,
				$discordCode,
			);
		}

		return DiscordDeliveryResult::permanentFailure(
			$message,
			$status,
			$discordCode,
		);
	}

	/**
	 * @param array<string, mixed> $decoded
	 */
	private function extractRetryAfter(IResponse $response, array $decoded): ?float {
		if (isset($decoded['retry_after']) && is_numeric($decoded['retry_after'])) {
			return max(0.0, (float)$decoded['retry_after']);
		}

		$header = $response->getHeader('Retry-After');
		if ($header !== '' && is_numeric($header)) {
			return max(0.0, (float)$header);
		}

		$resetAfter = $response->getHeader('X-RateLimit-Reset-After');
		if ($resetAfter !== '' && is_numeric($resetAfter)) {
			return max(0.0, (float)$resetAfter);
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJsonBody(IResponse $response): array {
		try {
			$raw = $response->getBody();
			if (!is_string($raw) || $raw === '') {
				return [];
			}
			$decoded = json_decode($raw, true);
			return is_array($decoded) ? $decoded : [];
		} catch (\Throwable) {
			return [];
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function buildAuthHeaders(string $token): array {
		return [
			'Authorization' => 'Bot ' . $token,
			'User-Agent' => 'DiscordBot (https://github.com/sadoj-rp/nextcloud-discordmailer, 1.0)',
		];
	}

	private function invalidateCachedChannel(string $discordUserId): void {
		$cache = $this->cacheFactory->createDistributed(self::DM_CACHE_PREFIX);
		$cache->remove('dm_' . $discordUserId);
	}

	private function logDeliveryOutcome(
		string $targetId,
		DiscordDeliveryResult $result,
		string $targetType = RecipientSplitter::TARGET_TYPE_DM,
	): void {
		$isChannel = $targetType === RecipientSplitter::TARGET_TYPE_CHANNEL;
		$context = [
			'app' => Application::APP_ID,
			$isChannel ? 'channelId' : 'userId' => $targetId,
			'targetType' => $targetType,
			'httpStatus' => $result->httpStatus,
			'discordCode' => $result->discordErrorCode,
		];

		if ($result->isSent()) {
			$this->logger->debug(
				$isChannel
					? 'Delivered Discord message to channel {channelId}.'
					: 'Delivered Discord DM to user {userId}.',
				$context,
			);
			return;
		}

		if ($result->isTransientFailure()) {
			$context['retryAfter'] = $result->retryAfterSeconds;
			$this->logger->warning(
				($isChannel
					? 'Transient Discord delivery error for channel {channelId}: '
					: 'Transient Discord delivery error for user {userId}: ') . $result->errorMessage,
				$context,
			);
			return;
		}

		if (!$isChannel && $result->discordErrorCode === self::DISCORD_ERR_CANNOT_DM_USER) {
			$this->logger->warning(
				'Discord user {userId} does not accept DMs from this bot (code 50007).',
				$context,
			);
			return;
		}

		if (!$isChannel && $result->discordErrorCode === self::DISCORD_ERR_UNKNOWN_USER) {
			$this->logger->warning(
				'Discord user {userId} does not exist (code 10013).',
				$context,
			);
			return;
		}

		if ($isChannel && $result->discordErrorCode === self::DISCORD_ERR_UNKNOWN_CHANNEL) {
			$this->logger->warning(
				'Discord channel {channelId} does not exist (code 10003).',
				$context,
			);
			return;
		}

		if ($isChannel && $result->discordErrorCode === self::DISCORD_ERR_MISSING_ACCESS) {
			$this->logger->warning(
				'Bot lacks access to Discord channel {channelId} (code 50001).',
				$context,
			);
			return;
		}

		if ($isChannel && $result->discordErrorCode === self::DISCORD_ERR_MISSING_PERMISSIONS) {
			$this->logger->warning(
				'Bot lacks permissions to post in Discord channel {channelId} (code 50013).',
				$context,
			);
			return;
		}

		if ($result->httpStatus === 401) {
			$this->logger->error(
				'Discord API rejected the configured Bot Token (HTTP 401 Unauthorized).',
				$context,
			);
			return;
		}

		$this->logger->error(
			($isChannel
				? 'Permanent Discord delivery error for channel {channelId}: '
				: 'Permanent Discord delivery error for user {userId}: ') . $result->errorMessage,
			$context,
		);
	}
}
