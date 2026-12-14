<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

use OC\Mail\Message;
use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\BackgroundJob\RetryDiscordDmJob;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Service\AttachmentStagingService;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\BackgroundJob\IJobList;
use OCP\Mail\IAttachment;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use Psr\Log\LoggerInterface;

/**
 * Selective IMailer decorator that splits outgoing Nextcloud emails between:
 *  - Native SMTP delivery (OC\Mail\Mailer) for standard email addresses
 *  - Discord Direct Messages (REST API v10) for <snowflake>@<target_domain> addresses
 *
 * Mixed To/Cc/Bcc emails are strictly isolated so virtual Discord addresses never leak into SMTP headers.
 */
class RoutingMailer implements IMailer {
	public function __construct(
		private IMailer $nativeMailer,
		private RouterConfig $config,
		private RecipientSplitter $splitter,
		private DiscordMessageBuilder $messageBuilder,
		private DiscordApiClient $discordApiClient,
		private AttachmentStagingService $stagingService,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
	}

	public function createMessage(): IMessage {
		return $this->nativeMailer->createMessage();
	}

	public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
		return $this->nativeMailer->createAttachment($data, $filename, $contentType);
	}

	public function createAttachmentFromPath(string $path, $contentType = null): IAttachment {
		return $this->nativeMailer->createAttachmentFromPath($path, $contentType);
	}

	public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate {
		return $this->nativeMailer->createEMailTemplate($emailId, $data);
	}

	public function validateMailAddress(string $email): bool {
		/** @psalm-suppress DeprecatedMethod */
		return $this->nativeMailer->validateMailAddress($email);
	}

	/**
	 * @return string[] Failed recipient addresses across both SMTP and Discord channels
	 */
	public function send(IMessage $message): array {
		if (!($message instanceof Message)) {
			return $this->nativeMailer->send($message);
		}

		$targetDomain = $this->config->getTargetDomain();
		$channelTargetDomain = $this->config->getChannelTargetDomain();
		$partition = $this->splitter->partition(
			$message->getTo(),
			$message->getCc(),
			$message->getBcc(),
			$targetDomain,
			$channelTargetDomain,
		);

		// Fast path: pure classic email with zero Discord recipients.
		if ($partition->hasOnlyClassicRecipients()) {
			return $this->nativeMailer->send($message);
		}

		$failedRecipients = [];

		// 1. Report syntactically invalid virtual-domain addresses without forwarding them to SMTP.
		foreach ($partition->invalidDiscordAddresses as $invalidAddress) {
			$this->logger->warning(
				'Skipped invalid Discord address "{address}": local-part must be a 17-20 digit snowflake ID.',
				['app' => Application::APP_ID, 'address' => $invalidAddress],
			);
			$failedRecipients[] = $invalidAddress;
		}

		// 2. Deliver classic recipients via native SMTP using a clean isolated clone (zero @id.discord header leak).
		if ($partition->hasClassicRecipients()) {
			$smtpMessage = $this->cloneMessageForSmtp($message, $partition);
			try {
				$smtpFailed = $this->nativeMailer->send($smtpMessage);
				array_push($failedRecipients, ...$smtpFailed);
			} catch (\Throwable $e) {
				$this->logger->error(
					'Native SMTP delivery threw an unexpected exception during mixed routing: ' . $e->getMessage(),
					['app' => Application::APP_ID, 'exception' => $e],
				);
				array_push($failedRecipients, ...$this->extractFlatAddresses(
					$partition->classicTo,
					$partition->classicCc,
					$partition->classicBcc,
				));
			}
		}

		// 3. Deliver Discord recipients via Discord REST API v10 (never leak to SMTP even if disabled/unconfigured).
		if ($partition->hasDiscordRecipients()) {
			if (!$this->config->isEnabled()) {
				$this->logger->warning(
					'Discord Mail Router is disabled; blocking {count} Discord recipient(s) from leaking to SMTP.',
					['app' => Application::APP_ID, 'count' => count($partition->discordRecipients)],
				);
				array_push($failedRecipients, ...$partition->getDiscordAddresses());
				return array_values(array_unique($failedRecipients));
			}

			if (!$this->config->hasBotToken()) {
				$this->logger->error(
					'Discord Bot Token is missing; cannot deliver to {count} Discord recipient(s).',
					['app' => Application::APP_ID, 'count' => count($partition->discordRecipients)],
				);
				array_push($failedRecipients, ...$partition->getDiscordAddresses());
				return array_values(array_unique($failedRecipients));
			}

			$payload = $this->messageBuilder->build($message);

			foreach ($partition->discordRecipients as $recipient) {
				$discordId = $recipient['id'];
				$originalEmail = $recipient['email'];
				$targetType = $recipient['type'];

				if ($targetType === RecipientSplitter::TARGET_TYPE_CHANNEL) {
					if (!$this->config->isChannelAllowed($discordId)) {
						$this->logger->warning(
							'Blocked Discord channel "{channelId}" ({address}): not in allowed_channel_ids allowlist.',
							[
								'app' => Application::APP_ID,
								'channelId' => $discordId,
								'address' => $originalEmail,
							],
						);
						$failedRecipients[] = $originalEmail;
						continue;
					}
					$result = $this->discordApiClient->sendChannelMessage($discordId, $payload, true);
				} else {
					$result = $this->discordApiClient->sendDm($discordId, $payload, true);
				}

				if ($result->isSent()) {
					continue;
				}

				if ($result->isTransientFailure()) {
					$this->scheduleRetry($discordId, $originalEmail, $targetType, $payload, $result);
					continue;
				}

				$failedRecipients[] = $originalEmail;
			}
		}

		return array_values(array_unique($failedRecipients));
	}

	/**
	 * Creates an isolated Message clone with only classic SMTP recipients so no virtual
	 * Discord addresses ever appear in To, Cc, or Bcc headers.
	 */
	private function cloneMessageForSmtp(Message $original, RecipientPartition $partition): Message {
		$clonedSymfonyEmail = clone $original->getSymfonyEmail();

		// Ensure no stale recipient headers exist on the cloned Symfony Email.
		$headers = $clonedSymfonyEmail->getHeaders();
		$headers->remove('To');
		$headers->remove('Cc');
		$headers->remove('Bcc');

		$smtpMessage = new Message($clonedSymfonyEmail, false);
		if ($original->getFrom() !== []) {
			$smtpMessage->setFrom($original->getFrom());
		}
		if ($original->getReplyTo() !== []) {
			$smtpMessage->setReplyTo($original->getReplyTo());
		}
		$smtpMessage->setTo($partition->classicTo);
		$smtpMessage->setCc($partition->classicCc);
		$smtpMessage->setBcc($partition->classicBcc);

		return $smtpMessage;
	}

	private function scheduleRetry(
		string $discordId,
		string $originalEmail,
		string $targetType,
		DiscordPayload $payload,
		DiscordDeliveryResult $result,
	): void {
		$delaySeconds = RetryDiscordDmJob::computeDelaySeconds(1, $result->retryAfterSeconds);
		$staged = $this->stagingService->stage($payload->attachments);

		$argument = [
			'discordId' => $discordId,
			'originalEmail' => $originalEmail,
			'targetType' => $targetType,
			'embed' => $payload->embed,
			'attempt' => 1,
			'stagingBatchId' => $staged['batchId'] ?? null,
			'stagedAttachments' => $staged['items'] ?? [],
		];

		$isChannel = $targetType === RecipientSplitter::TARGET_TYPE_CHANNEL;
		$idKey = $isChannel ? 'channelId' : 'userId';

		try {
			$this->jobList->scheduleAfter(RetryDiscordDmJob::class, time() + $delaySeconds, $argument);
			$this->logger->info(
				$isChannel
					? 'Scheduled background retry #{attempt} for Discord channel {channelId} in {delay}s.'
					: 'Scheduled background retry #{attempt} for Discord user {userId} in {delay}s.',
				[
					'app' => Application::APP_ID,
					'attempt' => 1,
					'targetType' => $targetType,
					$idKey => $discordId,
					'delay' => $delaySeconds,
				],
			);
		} catch (\Throwable $e) {
			if (isset($staged['batchId'])) {
				$this->stagingService->cleanup($staged['batchId']);
			}
			$this->logger->error(
				($isChannel
					? 'Failed to schedule RetryDiscordDmJob for channel {channelId}: '
					: 'Failed to schedule RetryDiscordDmJob for user {userId}: ') . $e->getMessage(),
				['app' => Application::APP_ID, 'targetType' => $targetType, $idKey => $discordId, 'exception' => $e],
			);
		}
	}

	/**
	 * @param array<int|string, string> ...$recipientGroups
	 * @return list<string>
	 */
	private function extractFlatAddresses(array ...$recipientGroups): array {
		$flat = [];
		foreach ($recipientGroups as $group) {
			foreach ($group as $key => $value) {
				$flat[] = is_int($key) ? $value : $key;
			}
		}
		return $flat;
	}
}
