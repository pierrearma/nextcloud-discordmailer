<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Mail;

use OC\Mail\Message;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordMessageBuilder;
use OCA\DiscordMailRouter\Mail\HtmlToDiscordMarkdownConverter;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

class DiscordMessageBuilderTest extends TestCase {
	private function createBuilder(string $attachmentMode = RouterConfig::ATTACHMENT_MODE_TRANSFER): DiscordMessageBuilder {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($attachmentMode): string {
				return match ($key) {
					RouterConfig::KEY_ATTACHMENT_MODE => $attachmentMode,
					RouterConfig::KEY_EMBED_COLOR => '#0082C9',
					RouterConfig::KEY_TARGET_DOMAIN => 'id.discord',
					default => $default,
				};
			},
		);

		$defaults = $this->createMock(Defaults::class);
		$defaults->method('getName')->willReturn('Sadoj Cloud');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, array $params = []): string => $params === [] ? $text : vsprintf($text, $params),
		);

		return new DiscordMessageBuilder(
			new HtmlToDiscordMarkdownConverter(),
			new RouterConfig($appConfig),
			$defaults,
			$l10n,
		);
	}

	public function testFallsBackToPlainBodyWhenHtmlIsEmpty(): void {
		$builder = $this->createBuilder();
		$message = new Message(new Email(), false);
		$message->setSubject('Alerte sécurité');
		$message->setFrom(['no-reply@sadoj-rp.fr' => 'Nextcloud Security']);
		$message->setPlainBody("Nouvelle connexion détectée.\n\nAdresse IP : 1.2.3.4");

		$payload = $builder->build($message);

		self::assertSame('Alerte sécurité', $payload->embed['title']);
		self::assertSame("Nouvelle connexion détectée.\n\nAdresse IP : 1.2.3.4", $payload->embed['description']);
		self::assertSame(0x0082C9, $payload->embed['color']);
		self::assertSame('Sadoj Cloud • Nextcloud Security', $payload->embed['footer']['text']);
		self::assertSame([], $payload->attachments);
	}

	public function testTruncatesLongDescriptionWithoutBreakingMarkdownLinksOrTotalLimit(): void {
		$builder = $this->createBuilder();
		$message = new Message(new Email(), false);
		$message->setSubject(str_repeat('A', 300));

		// Build a description over 4500 chars ending with a markdown link right at the boundary.
		$longHtml = '<p>' . str_repeat('Texte de notification assez long. ', 125)
			. '<a href="https://cloud.sadoj-rp.fr/apps/files/12345">Ouvrir le fichier</a></p>';
		$message->setHtmlBody($longHtml);

		$payload = $builder->build($message);

		self::assertLessThanOrEqual(DiscordMessageBuilder::MAX_TITLE_LENGTH, mb_strlen($payload->embed['title'], 'UTF-8'));
		self::assertLessThanOrEqual(DiscordMessageBuilder::MAX_DESCRIPTION_LENGTH, mb_strlen($payload->embed['description'], 'UTF-8'));
		self::assertStringContainsString('*(Message truncated)*', $payload->embed['description']);
		// Verify no dangling unclosed markdown link bracket remains.
		self::assertSame(
			substr_count($payload->embed['description'], '['),
			substr_count($payload->embed['description'], ']'),
		);
	}

	public function testFiltersInlineLogoButKeepsCalendarIcsAndRegularAttachmentsInTransferMode(): void {
		$builder = $this->createBuilder(RouterConfig::ATTACHMENT_MODE_TRANSFER);
		$email = new Email();
		$email->embed('fake-png-bytes', 'logo.png', 'image/png');
		$email->embed("BEGIN:VCALENDAR\r\nEND:VCALENDAR", 'invite.ics', 'text/calendar');
		$email->attach('pdf-content', 'document.pdf', 'application/pdf');

		$message = new Message($email, false);
		$message->setSubject('Réunion');
		$message->setPlainBody('Invitation jointe.');

		$payload = $builder->build($message);

		self::assertCount(2, $payload->attachments);
		self::assertSame('invite.ics', $payload->attachments[0]->filename);
		self::assertSame('text/calendar', $payload->attachments[0]->contentType);
		self::assertSame('document.pdf', $payload->attachments[1]->filename);
	}

	public function testListOnlyModeAddsEmbedFieldAndUploadsZeroBinaries(): void {
		$builder = $this->createBuilder(RouterConfig::ATTACHMENT_MODE_LIST_ONLY);
		$email = new Email();
		$email->attach('hello-world', 'notes.txt', 'text/plain');

		$message = new Message($email, false);
		$message->setSubject('Notes');
		$message->setPlainBody('Voir pièce jointe.');

		$payload = $builder->build($message);

		self::assertSame([], $payload->attachments);
		self::assertArrayHasKey('fields', $payload->embed);
		self::assertStringContainsString('`notes.txt`', $payload->embed['fields'][0]['value']);
	}

	public function testIgnoreModeDropsAllAttachmentsAndFields(): void {
		$builder = $this->createBuilder(RouterConfig::ATTACHMENT_MODE_IGNORE);
		$email = new Email();
		$email->attach('hello-world', 'notes.txt', 'text/plain');

		$message = new Message($email, false);
		$message->setSubject('Notes');
		$message->setPlainBody('Contenu.');

		$payload = $builder->build($message);

		self::assertSame([], $payload->attachments);
		self::assertArrayNotHasKey('fields', $payload->embed);
	}
}
