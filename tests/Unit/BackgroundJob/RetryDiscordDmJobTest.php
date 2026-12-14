<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\BackgroundJob;

use OCA\DiscordMailRouter\BackgroundJob\RetryDiscordDmJob;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordDeliveryResult;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Service\AttachmentStagingService;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RetryDiscordDmJobTest extends TestCase {
	private function createConfig(string $allowedChannelIds = ''): RouterConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				RouterConfig::KEY_BOT_TOKEN => 'bot-token',
				RouterConfig::KEY_ALLOWED_CHANNEL_IDS => $allowedChannelIds,
				default => $default,
			},
		);
		return new RouterConfig($appConfig);
	}

	private function invokeRun(RetryDiscordDmJob $job, array $argument): void {
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, $argument);
	}

	public function testSuccessfulRetryCleansUpStagedAttachments(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::once())
			->method('sendDm')
			->willReturn(DiscordDeliveryResult::sent());

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->expects(self::once())->method('load')->with('batch-1', [])->willReturn([]);
		$staging->expects(self::once())->method('cleanup')->with('batch-1');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('scheduleAfter');

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '193737921407221760',
			'embed' => ['title' => 'Retry'],
			'attempt' => 1,
			'stagingBatchId' => 'batch-1',
			'stagedAttachments' => [],
		]);
	}

	public function testTransientFailureReschedulesWithExponentialBackoffAndPreservesStaging(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->method('sendDm')->willReturn(DiscordDeliveryResult::transientFailure('503', 503));

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->method('load')->willReturn([]);
		$staging->expects(self::never())->method('cleanup');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::once())
			->method('scheduleAfter')
			->with(
				RetryDiscordDmJob::class,
				1_700_000_000 + 120, // attempt #2 backoff = 60 * 2^(2-1) = 120s
				self::callback(static fn (array $arg): bool => $arg['attempt'] === 2 && $arg['stagingBatchId'] === 'batch-2'),
			);

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '193737921407221760',
			'embed' => ['title' => 'Retry'],
			'attempt' => 1,
			'stagingBatchId' => 'batch-2',
			'stagedAttachments' => [],
		]);
	}

	public function testMaxAttemptsReachedCleansUpAndStopsRetrying(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->method('sendDm')->willReturn(DiscordDeliveryResult::transientFailure('503', 503));

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->method('load')->willReturn([]);
		$staging->expects(self::once())->method('cleanup')->with('batch-final');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('scheduleAfter');

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '193737921407221760',
			'embed' => ['title' => 'Retry'],
			'attempt' => RetryDiscordDmJob::MAX_ATTEMPTS,
			'stagingBatchId' => 'batch-final',
			'stagedAttachments' => [],
		]);
	}

	public function testPermanentErrorStopsImmediatelyAndCleansUp(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->method('sendDm')->willReturn(DiscordDeliveryResult::permanentFailure('DM blocked', 403, 50007));

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->method('load')->willReturn([]);
		$staging->expects(self::once())->method('cleanup')->with('batch-perm');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('scheduleAfter');

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '193737921407221760',
			'embed' => ['title' => 'Retry'],
			'attempt' => 1,
			'stagingBatchId' => 'batch-perm',
			'stagedAttachments' => [],
		]);
	}

	public function testSuccessfulChannelRetryCallsSendChannelMessage(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::never())->method('sendDm');
		$apiClient->expects(self::once())
			->method('sendChannelMessage')
			->with('987654321098765432', self::anything(), false)
			->willReturn(DiscordDeliveryResult::sent());

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->expects(self::once())->method('load')->with('batch-chan', [])->willReturn([]);
		$staging->expects(self::once())->method('cleanup')->with('batch-chan');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('scheduleAfter');

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '987654321098765432',
			'targetType' => RecipientSplitter::TARGET_TYPE_CHANNEL,
			'embed' => ['title' => 'Channel Retry'],
			'attempt' => 1,
			'stagingBatchId' => 'batch-chan',
			'stagedAttachments' => [],
		]);
	}

	public function testChannelRetryCancelsAndCleansUpWhenRemovedFromAllowlist(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_700_000_000);

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::never())->method('sendChannelMessage');
		$apiClient->expects(self::never())->method('sendDm');

		$staging = $this->createMock(AttachmentStagingService::class);
		$staging->expects(self::once())->method('cleanup')->with('batch-blocked');

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::never())->method('scheduleAfter');

		$job = new RetryDiscordDmJob(
			$time,
			$apiClient,
			$staging,
			$this->createConfig(allowedChannelIds: '111222333444555666'),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$this->invokeRun($job, [
			'discordId' => '987654321098765432',
			'targetType' => RecipientSplitter::TARGET_TYPE_CHANNEL,
			'embed' => ['title' => 'Channel Retry'],
			'attempt' => 1,
			'stagingBatchId' => 'batch-blocked',
			'stagedAttachments' => [],
		]);
	}
}
