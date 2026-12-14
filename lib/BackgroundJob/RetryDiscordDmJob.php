<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\BackgroundJob;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordPayload;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Service\AttachmentStagingService;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Asynchronous background retry job for transient Discord API failures (HTTP 429 rate-limits,
 * 5xx server errors, and network timeouts).
 *
 * Permanent failures (e.g. 50007 DMs closed, 10013 unknown user, 401 invalid token) are never
 * retried and immediately clean up any staged attachment batch.
 */
class RetryDiscordDmJob extends QueuedJob {
	public const MAX_ATTEMPTS = 5;
	public const BASE_BACKOFF_SECONDS = 60;
	public const MAX_BACKOFF_SECONDS = 3600;

	public function __construct(
		ITimeFactory $time,
		private DiscordApiClient $discordApiClient,
		private AttachmentStagingService $stagingService,
		private RouterConfig $config,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * Computes the retry delay in seconds using exponential backoff while respecting Discord's Retry-After.
	 */
	public static function computeDelaySeconds(int $attempt, ?float $retryAfterSeconds = null): int {
		$shift = min(10, max(0, $attempt - 1));
		$exponential = self::BASE_BACKOFF_SECONDS * (1 << $shift);
		$retryAfter = $retryAfterSeconds !== null ? (int)ceil($retryAfterSeconds) : 0;
		return min(self::MAX_BACKOFF_SECONDS, max($exponential, $retryAfter, 15));
	}

	protected function run(mixed $argument): void {
		if (!is_array($argument)) {
			$this->logger->error(
				'Invalid RetryDiscordDmJob argument type.',
				['app' => Application::APP_ID],
			);
			return;
		}

		$discordId = isset($argument['discordId']) && is_string($argument['discordId']) ? $argument['discordId'] : '';
		$targetType = isset($argument['targetType']) && $argument['targetType'] === RecipientSplitter::TARGET_TYPE_CHANNEL
			? RecipientSplitter::TARGET_TYPE_CHANNEL
			: RecipientSplitter::TARGET_TYPE_DM;
		$isChannel = $targetType === RecipientSplitter::TARGET_TYPE_CHANNEL;
		$idKey = $isChannel ? 'channelId' : 'userId';

		$embed = isset($argument['embed']) && is_array($argument['embed']) ? $argument['embed'] : [];
		$attempt = isset($argument['attempt']) && is_int($argument['attempt']) ? $argument['attempt'] : 1;
		$stagingBatchId = isset($argument['stagingBatchId']) && is_string($argument['stagingBatchId'])
			? $argument['stagingBatchId']
			: '';
		/** @var list<array{file: string, filename: string, contentType: string, size: int}> $stagedAttachments */
		$stagedAttachments = isset($argument['stagedAttachments']) && is_array($argument['stagedAttachments'])
			? $argument['stagedAttachments']
			: [];

		if ($discordId === '' || $embed === []) {
			$this->cleanupStaged($stagingBatchId);
			return;
		}

		if (!$this->config->isEnabled() || !$this->config->hasBotToken()) {
			$this->logger->warning(
				$isChannel
					? 'Cancelling RetryDiscordDmJob for channel {channelId}: router disabled or Bot Token missing.'
					: 'Cancelling RetryDiscordDmJob for user {userId}: router disabled or Bot Token missing.',
				['app' => Application::APP_ID, 'targetType' => $targetType, $idKey => $discordId],
			);
			$this->cleanupStaged($stagingBatchId);
			return;
		}

		if ($isChannel && !$this->config->isChannelAllowed($discordId)) {
			$this->logger->warning(
				'Cancelling RetryDiscordDmJob for channel {channelId}: channel is no longer in allowed_channel_ids allowlist.',
				['app' => Application::APP_ID, 'targetType' => $targetType, 'channelId' => $discordId],
			);
			$this->cleanupStaged($stagingBatchId);
			return;
		}

		$attachments = $stagingBatchId !== ''
			? $this->stagingService->load($stagingBatchId, $stagedAttachments)
			: [];

		$payload = new DiscordPayload($embed, $attachments);
		$result = $isChannel
			? $this->discordApiClient->sendChannelMessage($discordId, $payload, false)
			: $this->discordApiClient->sendDm($discordId, $payload, false);

		if ($result->isSent()) {
			$this->logger->info(
				$isChannel
					? 'Delivered deferred Discord message to channel {channelId} on retry attempt #{attempt}.'
					: 'Delivered deferred Discord DM to user {userId} on retry attempt #{attempt}.',
				['app' => Application::APP_ID, 'targetType' => $targetType, $idKey => $discordId, 'attempt' => $attempt],
			);
			$this->cleanupStaged($stagingBatchId);
			return;
		}

		if ($result->isPermanentFailure()) {
			$this->logger->warning(
				$isChannel
					? 'Dropping deferred Discord channel message for {channelId} due to permanent error (HTTP {status}, code {code}).'
					: 'Dropping deferred Discord DM for user {userId} due to permanent error (HTTP {status}, code {code}).',
				[
					'app' => Application::APP_ID,
					'targetType' => $targetType,
					$idKey => $discordId,
					'status' => $result->httpStatus,
					'code' => $result->discordErrorCode,
				],
			);
			$this->cleanupStaged($stagingBatchId);
			return;
		}

		// Transient failure: reschedule with exponential backoff if attempts remain.
		if ($attempt < self::MAX_ATTEMPTS) {
			$nextAttempt = $attempt + 1;
			$delaySeconds = self::computeDelaySeconds($nextAttempt, $result->retryAfterSeconds);
			$argument['attempt'] = $nextAttempt;

			$this->jobList->scheduleAfter(self::class, $this->time->getTime() + $delaySeconds, $argument);
			$this->logger->warning(
				$isChannel
					? 'Deferred Discord channel message for {channelId} failed transiently (attempt #{attempt}); rescheduled #{nextAttempt} in {delay}s.'
					: 'Deferred Discord DM for user {userId} failed transiently (attempt #{attempt}); rescheduled #{nextAttempt} in {delay}s.',
				[
					'app' => Application::APP_ID,
					'targetType' => $targetType,
					$idKey => $discordId,
					'attempt' => $attempt,
					'nextAttempt' => $nextAttempt,
					'delay' => $delaySeconds,
				],
			);
			return;
		}

		$this->logger->error(
			($isChannel
				? 'Giving up on deferred Discord channel message for {channelId} after {max} attempts: '
				: 'Giving up on deferred Discord DM for user {userId} after {max} attempts: ') . $result->errorMessage,
			['app' => Application::APP_ID, 'targetType' => $targetType, $idKey => $discordId, 'max' => self::MAX_ATTEMPTS],
		);
		$this->cleanupStaged($stagingBatchId);
	}

	private function cleanupStaged(string $stagingBatchId): void {
		if ($stagingBatchId !== '') {
			$this->stagingService->cleanup($stagingBatchId);
		}
	}
}
