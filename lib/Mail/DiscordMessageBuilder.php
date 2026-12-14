<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

use OC\Mail\Message;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCP\Defaults;
use OCP\IL10N;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Builds a Discord API v10 Embed payload and filtered attachment list from a Nextcloud Message.
 *
 * Strictly enforces all Discord Embed character limits:
 *  - title       <= 256
 *  - description <= 4096
 *  - field.name  <= 256, field.value <= 1024, max 25 fields
 *  - footer.text <= 2048
 *  - total embed <= 6000
 */
class DiscordMessageBuilder {
	public const MAX_TITLE_LENGTH = 256;
	public const MAX_DESCRIPTION_LENGTH = 4096;
	public const MAX_FIELD_NAME_LENGTH = 256;
	public const MAX_FIELD_VALUE_LENGTH = 1024;
	public const MAX_FIELDS_COUNT = 25;
	public const MAX_FOOTER_LENGTH = 2048;
	public const MAX_TOTAL_EMBED_LENGTH = 6000;

	/** Standard Discord Bot API upload limits (non-boosted DM channel). */
	public const MAX_ATTACHMENTS_COUNT = 10;
	public const MAX_SINGLE_ATTACHMENT_BYTES = 10 * 1024 * 1024; // 10 MiB
	public const MAX_TOTAL_ATTACHMENTS_BYTES = 25 * 1024 * 1024; // 25 MiB

	public function __construct(
		private HtmlToDiscordMarkdownConverter $htmlConverter,
		private RouterConfig $config,
		private Defaults $defaults,
		private IL10N $l10n,
	) {
	}

	public function build(Message $message): DiscordPayload {
		$symfonyEmail = $message->getSymfonyEmail();

		$subject = trim($message->getSubject());
		if ($subject === '') {
			$subject = $this->defaults->getName();
		}
		$title = $this->truncateSimple($subject, self::MAX_TITLE_LENGTH);

		$description = $this->extractBodyMarkdown($message);
		if ($description === '') {
			$description = $this->l10n->t('(Empty message)');
		}

		$fields = [];
		$uploadAttachments = [];

		$attachmentMode = $this->config->getAttachmentMode();
		if ($attachmentMode !== RouterConfig::ATTACHMENT_MODE_IGNORE) {
			$extracted = $this->extractEligibleAttachments($symfonyEmail->getAttachments());
			if ($extracted !== []) {
				if ($attachmentMode === RouterConfig::ATTACHMENT_MODE_LIST_ONLY) {
					$fields[] = $this->buildAttachmentListField(
						$this->l10n->t('Attachments'),
						$extracted,
					);
				} else {
					[$uploadAttachments, $skipped] = $this->partitionAttachmentsForUpload($extracted);
					if ($skipped !== []) {
						$fields[] = $this->buildAttachmentListField(
							$this->l10n->t('Attachments not uploaded (exceeded Discord limit)'),
							$skipped,
						);
					}
				}
			}
		}

		$footerText = $this->buildFooterText($message);
		$footerText = $this->truncateSimple($footerText, self::MAX_FOOTER_LENGTH);

		// Truncate description to fit both MAX_DESCRIPTION_LENGTH and MAX_TOTAL_EMBED_LENGTH.
		$otherChars = mb_strlen($title, 'UTF-8') + mb_strlen($footerText, 'UTF-8');
		foreach ($fields as $field) {
			$otherChars += mb_strlen($field['name'], 'UTF-8') + mb_strlen($field['value'], 'UTF-8');
		}
		$descriptionBudget = min(
			self::MAX_DESCRIPTION_LENGTH,
			max(64, self::MAX_TOTAL_EMBED_LENGTH - $otherChars),
		);
		$description = $this->truncateMarkdown($description, $descriptionBudget);

		$embed = [
			'title' => $title,
			'description' => $description,
			'color' => $this->config->getEmbedColorInt(),
			'timestamp' => gmdate('c'),
			'footer' => [
				'text' => $footerText,
			],
		];

		if ($fields !== []) {
			$embed['fields'] = array_slice($fields, 0, self::MAX_FIELDS_COUNT);
		}

		return new DiscordPayload($embed, $uploadAttachments);
	}

	/**
	 * Builds a simple localized test Embed used by the admin UI test button and occ command.
	 */
	public function buildTestPayload(string $targetType = RecipientSplitter::TARGET_TYPE_DM): DiscordPayload {
		$instanceName = $this->defaults->getName();
		$isChannel = $targetType === RecipientSplitter::TARGET_TYPE_CHANNEL;
		$description = $isChannel
			? $this->l10n->t(
				'Your Discord Mail Router configuration is working properly. Outgoing Nextcloud notifications targeting `@%s` will be delivered to Discord channels.',
				[$this->config->getChannelTargetDomain()],
			)
			: $this->l10n->t(
				'Your Discord Mail Router configuration is working properly. Outgoing Nextcloud notifications targeting `@%s` will be delivered as Discord Direct Messages.',
				[$this->config->getTargetDomain()],
			);

		$embed = [
			'title' => $this->truncateSimple(
				$this->l10n->t('%s — Test notification', [$instanceName]),
				self::MAX_TITLE_LENGTH,
			),
			'description' => $description,
			'color' => $this->config->getEmbedColorInt(),
			'timestamp' => gmdate('c'),
			'footer' => [
				'text' => $this->truncateSimple($instanceName, self::MAX_FOOTER_LENGTH),
			],
		];

		return new DiscordPayload($embed, []);
	}

	private function extractBodyMarkdown(Message $message): string {
		$htmlBody = $this->readBodyValue($message->getSymfonyEmail()->getHtmlBody());
		if ($htmlBody !== '') {
			$converted = $this->htmlConverter->convert($htmlBody);
			if ($converted !== '') {
				return $converted;
			}
		}

		$plainBody = $message->getPlainBody();
		if ($plainBody !== '') {
			return $this->htmlConverter->normalizePlainText($plainBody);
		}

		return '';
	}

	/**
	 * @param string|resource|null $body
	 */
	private function readBodyValue(mixed $body): string {
		if (is_string($body)) {
			return $body;
		}
		if (is_resource($body)) {
			$pos = ftell($body);
			rewind($body);
			$content = stream_get_contents($body);
			if ($pos !== false) {
				fseek($body, $pos);
			}
			return is_string($content) ? $content : '';
		}
		return '';
	}

	/**
	 * Filters out inline images (Nextcloud template logos / cid: graphics) while keeping
	 * true attachments and calendar invitations (text/calendar).
	 *
	 * @param array<int, DataPart> $parts
	 * @return list<DiscordAttachment>
	 */
	private function extractEligibleAttachments(array $parts): array {
		$result = [];
		$index = 1;

		foreach ($parts as $part) {
			$disposition = strtolower($part->getDisposition() ?? 'attachment');
			$mediaType = strtolower($part->getMediaType());
			$mediaSubtype = strtolower($part->getMediaSubtype());
			$contentType = $mediaType . '/' . $mediaSubtype;

			// Skip inline template images (e.g. Nextcloud header logo embedded via cid:).
			if ($disposition === 'inline' && $mediaType === 'image') {
				continue;
			}

			// Skip other inline parts unless they are calendar invites (text/calendar).
			if ($disposition === 'inline' && $contentType !== 'text/calendar') {
				continue;
			}

			$body = $part->getBody();
			$filename = $part->getFilename();
			if ($filename === null || trim($filename) === '') {
				$ext = $contentType === 'text/calendar' ? 'ics' : 'bin';
				$filename = 'attachment-' . $index . '.' . $ext;
			}

			$result[] = new DiscordAttachment(
				$filename,
				$contentType,
				$body,
				strlen($body),
			);
			$index++;
		}

		return $result;
	}

	/**
	 * @param list<DiscordAttachment> $attachments
	 * @return array{0: list<DiscordAttachment>, 1: list<DiscordAttachment>} [eligibleForUpload, skipped]
	 */
	private function partitionAttachmentsForUpload(array $attachments): array {
		$upload = [];
		$skipped = [];
		$totalBytes = 0;

		foreach ($attachments as $attachment) {
			if (
				count($upload) < self::MAX_ATTACHMENTS_COUNT
				&& $attachment->size <= self::MAX_SINGLE_ATTACHMENT_BYTES
				&& ($totalBytes + $attachment->size) <= self::MAX_TOTAL_ATTACHMENTS_BYTES
			) {
				$upload[] = $attachment;
				$totalBytes += $attachment->size;
			} else {
				$skipped[] = $attachment;
			}
		}

		return [$upload, $skipped];
	}

	/**
	 * @param list<DiscordAttachment> $attachments
	 * @return array{name: string, value: string, inline: bool}
	 */
	private function buildAttachmentListField(string $fieldName, array $attachments): array {
		$lines = [];
		foreach ($attachments as $attachment) {
			$lines[] = sprintf('• `%s` (%s)', str_replace('`', "'", $attachment->filename), $this->formatBytes($attachment->size));
		}

		$value = $this->truncateSimple(implode("\n", $lines), self::MAX_FIELD_VALUE_LENGTH);

		return [
			'name' => $this->truncateSimple('📎 ' . $fieldName, self::MAX_FIELD_NAME_LENGTH),
			'value' => $value,
			'inline' => false,
		];
	}

	private function buildFooterText(Message $message): string {
		$instanceName = $this->defaults->getName();
		$from = $message->getFrom();
		if ($from === []) {
			return $instanceName;
		}

		$firstKey = array_key_first($from);
		$firstVal = $from[$firstKey];
		$senderLabel = is_int($firstKey) ? $firstVal : (trim($firstVal) !== '' ? $firstVal : $firstKey);

		if ($senderLabel === '' || strcasecmp($senderLabel, $instanceName) === 0) {
			return $instanceName;
		}

		return $instanceName . ' • ' . $senderLabel;
	}

	private function truncateSimple(string $text, int $maxLength): string {
		if (mb_strlen($text, 'UTF-8') <= $maxLength) {
			return $text;
		}
		return rtrim(mb_substr($text, 0, max(1, $maxLength - 1), 'UTF-8')) . '…';
	}

	private function truncateMarkdown(string $text, int $maxLength): string {
		if (mb_strlen($text, 'UTF-8') <= $maxLength) {
			return $text;
		}

		$suffix = "\n\n*(" . $this->l10n->t('Message truncated') . ')*';
		$suffixLen = mb_strlen($suffix, 'UTF-8');
		$budget = max(1, $maxLength - $suffixLen);

		$candidate = mb_substr($text, 0, $budget, 'UTF-8');

		// Avoid cutting inside an open Markdown link `[label](url)`.
		$lastOpenBracket = mb_strrpos($candidate, '[', 0, 'UTF-8');
		if ($lastOpenBracket !== false) {
			$tail = mb_substr($candidate, $lastOpenBracket, null, 'UTF-8');
			if (!str_contains($tail, ')')) {
				$candidate = mb_substr($candidate, 0, $lastOpenBracket, 'UTF-8');
			}
		}

		// Prefer breaking cleanly on a newline or space near the end of the budget.
		$minBoundary = max(0, mb_strlen($candidate, 'UTF-8') - 80);
		$lastNewline = mb_strrpos($candidate, "\n", 0, 'UTF-8');
		$lastSpace = mb_strrpos($candidate, ' ', 0, 'UTF-8');

		if ($lastNewline !== false && $lastNewline >= $minBoundary) {
			$candidate = mb_substr($candidate, 0, $lastNewline, 'UTF-8');
		} elseif ($lastSpace !== false && $lastSpace >= $minBoundary) {
			$candidate = mb_substr($candidate, 0, $lastSpace, 'UTF-8');
		}

		return rtrim($candidate) . $suffix;
	}

	private function formatBytes(int $bytes): string {
		if ($bytes < 1024) {
			return $bytes . ' B';
		}
		if ($bytes < 1024 * 1024) {
			return sprintf('%.1f KB', (float)$bytes / 1024.0);
		}
		return sprintf('%.2f MB', (float)$bytes / (1024.0 * 1024.0));
	}
}
