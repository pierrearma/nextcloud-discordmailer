<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Mail;

use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use PHPUnit\Framework\TestCase;

class RecipientSplitterTest extends TestCase {
	private RecipientSplitter $splitter;

	protected function setUp(): void {
		$this->splitter = new RecipientSplitter();
	}

	public function testSplitsMixedToCcBccPreservingClassicFormats(): void {
		$partition = $this->splitter->partition(
			['contact@sadoj-rp.fr' => 'Contact Sadoj', '193737921407221760@id.discord' => 'Alice RP'],
			['admin@sadoj-rp.fr', '293737921407221761@ID.DISCORD'],
			['193737921407221760@id.discord', 'audit@sadoj-rp.fr' => 'Audit'],
			'id.discord',
		);

		self::assertTrue($partition->hasClassicRecipients());
		self::assertTrue($partition->hasDiscordRecipients());
		self::assertFalse($partition->hasInvalidDiscordAddresses());
		self::assertFalse($partition->hasOnlyClassicRecipients());

		self::assertSame(['contact@sadoj-rp.fr' => 'Contact Sadoj'], $partition->classicTo);
		self::assertSame(['admin@sadoj-rp.fr'], $partition->classicCc);
		self::assertSame(['audit@sadoj-rp.fr' => 'Audit'], $partition->classicBcc);

		// Deduplicated across To and Bcc
		self::assertSame([
			['id' => '193737921407221760', 'email' => '193737921407221760@id.discord'],
			['id' => '293737921407221761', 'email' => '293737921407221761@ID.DISCORD'],
		], $partition->discordRecipients);
	}

	public function testSeparatesInvalidSnowflakesOnTargetDomainWithoutLeakingToClassic(): void {
		$partition = $this->splitter->partition(
			['notanumber@id.discord', '12345@id.discord', '193737921407221760@id.discord'],
			[],
			[],
			'id.discord',
		);

		self::assertFalse($partition->hasClassicRecipients());
		self::assertTrue($partition->hasDiscordRecipients());
		self::assertTrue($partition->hasInvalidDiscordAddresses());
		self::assertSame(['notanumber@id.discord', '12345@id.discord'], $partition->invalidDiscordAddresses);
		self::assertSame([['id' => '193737921407221760', 'email' => '193737921407221760@id.discord']], $partition->discordRecipients);
	}

	public function testClassicOnlyEmailSetsOnlyClassicFlag(): void {
		$partition = $this->splitter->partition(
			['alice@sadoj-rp.fr' => 'Alice'],
			['bob@example.org'],
			[],
			'id.discord',
		);

		self::assertTrue($partition->hasOnlyClassicRecipients());
		self::assertTrue($partition->hasClassicRecipients());
		self::assertFalse($partition->hasDiscordRecipients());
	}

	public function testCustomTargetDomainSupport(): void {
		$partition = $this->splitter->partition(
			['193737921407221760@discord.sadoj-rp.fr', '193737921407221760@id.discord'],
			[],
			[],
			'@Discord.Sadoj-RP.FR',
		);

		self::assertSame(['193737921407221760@id.discord'], $partition->classicTo);
		self::assertSame([['id' => '193737921407221760', 'email' => '193737921407221760@discord.sadoj-rp.fr']], $partition->discordRecipients);
	}
}
