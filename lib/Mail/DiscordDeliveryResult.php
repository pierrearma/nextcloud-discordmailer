<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

/**
 * Result of a Discord DM delivery attempt, separating permanent errors from transient ones.
 */
class DiscordDeliveryResult {
	public const STATUS_SENT = 'sent';
	public const STATUS_TRANSIENT_ERROR = 'transient_error';
	public const STATUS_PERMANENT_ERROR = 'permanent_error';

	public function __construct(
		public readonly string $status,
		public readonly int $httpStatus = 0,
		public readonly ?int $discordErrorCode = null,
		public readonly ?float $retryAfterSeconds = null,
		public readonly string $errorMessage = '',
	) {
	}

	public static function sent(int $httpStatus = 200): self {
		return new self(self::STATUS_SENT, $httpStatus);
	}

	public static function transientFailure(
		string $errorMessage,
		int $httpStatus = 0,
		?int $discordErrorCode = null,
		?float $retryAfterSeconds = null,
	): self {
		return new self(
			self::STATUS_TRANSIENT_ERROR,
			$httpStatus,
			$discordErrorCode,
			$retryAfterSeconds,
			$errorMessage,
		);
	}

	public static function permanentFailure(
		string $errorMessage,
		int $httpStatus = 0,
		?int $discordErrorCode = null,
	): self {
		return new self(
			self::STATUS_PERMANENT_ERROR,
			$httpStatus,
			$discordErrorCode,
			null,
			$errorMessage,
		);
	}

	public function isSent(): bool {
		return $this->status === self::STATUS_SENT;
	}

	public function isTransientFailure(): bool {
		return $this->status === self::STATUS_TRANSIENT_ERROR;
	}

	public function isPermanentFailure(): bool {
		return $this->status === self::STATUS_PERMANENT_ERROR;
	}
}
