<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Service;

use OCA\DiscordMailRouter\AppInfo\Application;
use OCA\DiscordMailRouter\Mail\DiscordAttachment;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use Psr\Log\LoggerInterface;

/**
 * Temporarily persists binary attachments inside OCP\Files\IAppData when a Discord DM
 * is deferred to RetryDiscordDmJob, keeping oc_jobs.argument small and clean.
 */
class AttachmentStagingService {
	public const STAGING_ROOT = 'pending_attachments';

	public function __construct(
		private IAppData $appData,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Saves attachments into a unique subfolder and returns serializable metadata references.
	 *
	 * @param list<DiscordAttachment> $attachments
	 * @return array{batchId: string, items: list<array{file: string, filename: string, contentType: string, size: int}>}|null
	 */
	public function stage(array $attachments): ?array {
		if ($attachments === []) {
			return null;
		}

		try {
			$root = $this->getOrCreateRootFolder();
			$batchId = bin2hex(random_bytes(16));
			$batchFolder = $root->newFolder($batchId);

			$items = [];
			foreach ($attachments as $index => $attachment) {
				$storedName = $index . '.bin';
				$file = $batchFolder->newFile($storedName);
				$file->putContent($attachment->body);

				$items[] = [
					'file' => $storedName,
					'filename' => $attachment->filename,
					'contentType' => $attachment->contentType,
					'size' => $attachment->size,
				];
			}

			return [
				'batchId' => $batchId,
				'items' => $items,
			];
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Failed to stage attachments for Discord retry job: ' . $e->getMessage(),
				['app' => Application::APP_ID, 'exception' => $e],
			);
			return null;
		}
	}

	/**
	 * Loads previously staged attachments back into DiscordAttachment DTOs.
	 *
	 * @param list<array{file: string, filename: string, contentType: string, size: int}> $items
	 * @return list<DiscordAttachment>
	 */
	public function load(string $batchId, array $items): array {
		if ($batchId === '' || $items === []) {
			return [];
		}

		try {
			$root = $this->appData->getFolder(self::STAGING_ROOT);
			$batchFolder = $root->getFolder($batchId);
		} catch (NotFoundException) {
			return [];
		}

		$loaded = [];
		foreach ($items as $item) {
			try {
				$file = $batchFolder->getFile($item['file']);
				$content = $file->getContent();
				$loaded[] = new DiscordAttachment(
					$item['filename'],
					$item['contentType'],
					$content,
					strlen($content),
				);
			} catch (NotFoundException) {
				$this->logger->warning(
					'Staged attachment file missing for batch {batchId}: {file}',
					['app' => Application::APP_ID, 'batchId' => $batchId, 'file' => $item['file']],
				);
			}
		}

		return $loaded;
	}

	/**
	 * Deletes a staged attachment batch once delivered or permanently abandoned.
	 */
	public function cleanup(string $batchId): void {
		if ($batchId === '') {
			return;
		}

		try {
			$root = $this->appData->getFolder(self::STAGING_ROOT);
			$batchFolder = $root->getFolder($batchId);
			$batchFolder->delete();
		} catch (NotFoundException) {
			// Already cleaned up.
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Failed to clean up staged Discord attachments for batch {batchId}: ' . $e->getMessage(),
				['app' => Application::APP_ID, 'batchId' => $batchId, 'exception' => $e],
			);
		}
	}

	private function getOrCreateRootFolder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::STAGING_ROOT);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::STAGING_ROOT);
		}
	}
}
