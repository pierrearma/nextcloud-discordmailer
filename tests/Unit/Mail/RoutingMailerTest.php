<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Mail;

use OC\Mail\Message;
use OCA\DiscordMailRouter\BackgroundJob\RetryDiscordDmJob;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordDeliveryResult;
use OCA\DiscordMailRouter\Mail\DiscordMessageBuilder;
use OCA\DiscordMailRouter\Mail\DiscordPayload;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Mail\RoutingMailer;
use OCA\DiscordMailRouter\Service\AttachmentStagingService;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\Mail\IMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Email;

class RoutingMailerTest extends TestCase {
	private function createConfig(
		bool $enabled = true,
		string $token = 'bot-secret',
		string $allowedChannelIds = '',
	): RouterConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn($enabled);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => match ($key) {
				RouterConfig::KEY_BOT_TOKEN => $token,
				RouterConfig::KEY_TARGET_DOMAIN => 'id.discord',
				RouterConfig::KEY_CHANNEL_TARGET_DOMAIN => 'channel.discord',
				RouterConfig::KEY_ALLOWED_CHANNEL_IDS => $allowedChannelIds,
				default => $default,
			},
		);
		return new RouterConfig($appConfig);
	}

	public function testPureDiscordEmailNeverCallsNativeSmtpMailer(): void {
		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::never())->method('send');

		$builder = $this->createMock(DiscordMessageBuilder::class);
		$builder->method('build')->willReturn(new DiscordPayload(['title' => 'Subj', 'description' => 'Body']));

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::once())
			->method('sendDm')
			->with('193737921407221760', self::isInstanceOf(DiscordPayload::class), true)
			->willReturn(DiscordDeliveryResult::sent());

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(),
			new RecipientSplitter(),
			$builder,
			$apiClient,
			$this->createMock(AttachmentStagingService::class),
			$this->createMock(IJobList::class),
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setSubject('Partage');
		$message->setTo(['193737921407221760@id.discord' => 'Alice']);
		$message->setPlainBody('Bonjour');

		$failed = $router->send($message);

		self::assertSame([], $failed);
	}

	public function testMixedEmailStripsDiscordAddressesFromSmtpHeadersAndDeliversBothChannels(): void {
		/** @var Message|null $capturedSmtpMessage */
		$capturedSmtpMessage = null;

		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::once())
			->method('send')
			->willReturnCallback(static function (Message $msg) use (&$capturedSmtpMessage): array {
				$capturedSmtpMessage = $msg;
				return [];
			});

		$builder = $this->createMock(DiscordMessageBuilder::class);
		$builder->method('build')->willReturn(new DiscordPayload(['title' => 'Mix', 'description' => 'Hello']));

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::once())
			->method('sendDm')
			->with('193737921407221760', self::isInstanceOf(DiscordPayload::class), true)
			->willReturn(DiscordDeliveryResult::sent());

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(),
			new RecipientSplitter(),
			$builder,
			$apiClient,
			$this->createMock(AttachmentStagingService::class),
			$this->createMock(IJobList::class),
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setSubject('Mix');
		$message->setTo(['contact@sadoj-rp.fr' => 'Contact', '193737921407221760@id.discord' => 'DiscordUser']);
		$message->setCc(['193737921407221760@id.discord', 'cc@sadoj-rp.fr']);
		$message->setBcc(['bcc@sadoj-rp.fr']);
		$message->setPlainBody('Hello');

		$failed = $router->send($message);

		self::assertSame([], $failed);
		self::assertInstanceOf(Message::class, $capturedSmtpMessage);
		self::assertSame(['contact@sadoj-rp.fr' => 'Contact'], $capturedSmtpMessage->getTo());
		self::assertSame(['cc@sadoj-rp.fr'], $capturedSmtpMessage->getCc());
		self::assertSame(['bcc@sadoj-rp.fr'], $capturedSmtpMessage->getBcc());
	}

	public function testTransientDiscordFailureSchedulesRetryJobWithoutBlockingOtherRecipients(): void {
		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::never())->method('send');

		$builder = $this->createMock(DiscordMessageBuilder::class);
		$builder->method('build')->willReturn(new DiscordPayload(['title' => 'Subj', 'description' => 'Body']));

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->method('sendDm')->willReturnCallback(
			static fn (string $id): DiscordDeliveryResult => $id === '193737921407221760'
				? DiscordDeliveryResult::transientFailure('Rate limited', 429, null, 30.0)
				: DiscordDeliveryResult::permanentFailure('DM closed', 403, 50007),
		);

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::once())
			->method('scheduleAfter')
			->with(
				RetryDiscordDmJob::class,
				self::greaterThan(time()),
				self::callback(static fn (array $arg): bool => $arg['discordId'] === '193737921407221760' && $arg['attempt'] === 1),
			);

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(),
			new RecipientSplitter(),
			$builder,
			$apiClient,
			$this->createMock(AttachmentStagingService::class),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setTo(['193737921407221760@id.discord', '293737921407221761@id.discord']);
		$message->setPlainBody('Body');

		$failed = $router->send($message);

		// Only the permanent failure (50007) is returned as failed; the 429 was scheduled for retry.
		self::assertSame(['293737921407221761@id.discord'], $failed);
	}

	public function testDisabledKillSwitchNeverLeaksDiscordAddressesToSmtp(): void {
		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::never())->method('send');

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(enabled: false),
			new RecipientSplitter(),
			$this->createMock(DiscordMessageBuilder::class),
			$this->createMock(DiscordApiClient::class),
			$this->createMock(AttachmentStagingService::class),
			$this->createMock(IJobList::class),
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setTo(['193737921407221760@id.discord']);

		$failed = $router->send($message);

		self::assertSame(['193737921407221760@id.discord'], $failed);
	}

	public function testRoutesChannelRecipientsAndEnforcesOptionalAllowlist(): void {
		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::never())->method('send');

		$builder = $this->createMock(DiscordMessageBuilder::class);
		$builder->method('build')->willReturn(new DiscordPayload(['title' => 'Alert', 'description' => 'Disk full']));

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::never())->method('sendDm');
		$apiClient->expects(self::once())
			->method('sendChannelMessage')
			->with('987654321098765432', self::isInstanceOf(DiscordPayload::class), true)
			->willReturn(DiscordDeliveryResult::sent());

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(allowedChannelIds: '987654321098765432'),
			new RecipientSplitter(),
			$builder,
			$apiClient,
			$this->createMock(AttachmentStagingService::class),
			$this->createMock(IJobList::class),
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setSubject('Alert');
		$message->setTo([
			'987654321098765432@channel.discord',
			'111222333444555666@channel.discord',
		]);

		$failed = $router->send($message);

		// Allowed channel succeeded; non-allowlisted channel failed without leaking to SMTP.
		self::assertSame(['111222333444555666@channel.discord'], $failed);
	}

	public function testTransientChannelFailureSchedulesRetryJobWithChannelTargetType(): void {
		$nativeMailer = $this->createMock(IMailer::class);
		$nativeMailer->expects(self::never())->method('send');

		$builder = $this->createMock(DiscordMessageBuilder::class);
		$builder->method('build')->willReturn(new DiscordPayload(['title' => 'Alert', 'description' => 'Body']));

		$apiClient = $this->createMock(DiscordApiClient::class);
		$apiClient->expects(self::once())
			->method('sendChannelMessage')
			->with('987654321098765432', self::isInstanceOf(DiscordPayload::class), true)
			->willReturn(DiscordDeliveryResult::transientFailure('503', 503));

		$jobList = $this->createMock(IJobList::class);
		$jobList->expects(self::once())
			->method('scheduleAfter')
			->with(
				RetryDiscordDmJob::class,
				self::greaterThan(time()),
				self::callback(static fn (array $arg): bool => $arg['discordId'] === '987654321098765432'
					&& $arg['targetType'] === RecipientSplitter::TARGET_TYPE_CHANNEL
					&& $arg['attempt'] === 1),
			);

		$router = new RoutingMailer(
			$nativeMailer,
			$this->createConfig(),
			new RecipientSplitter(),
			$builder,
			$apiClient,
			$this->createMock(AttachmentStagingService::class),
			$jobList,
			$this->createMock(LoggerInterface::class),
		);

		$message = new Message(new Email(), false);
		$message->setTo(['987654321098765432@channel.discord']);

		$failed = $router->send($message);

		self::assertSame([], $failed);
	}
}
