<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Mail;

use OCA\DiscordMailRouter\Mail\HtmlToDiscordMarkdownConverter;
use PHPUnit\Framework\TestCase;

class HtmlToDiscordMarkdownConverterTest extends TestCase {
	private HtmlToDiscordMarkdownConverter $converter;

	protected function setUp(): void {
		$this->converter = new HtmlToDiscordMarkdownConverter();
	}

	public function testConvertsNextcloudEmailTemplateHtmlCleanly(): void {
		$html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
	<style>body { font-family: sans-serif; }</style>
	<title>Ignored title</title>
</head>
<body>
	<span style="display:none">Invisible preheader text</span>
	<table>
		<tr><td><img src="cid:logo.png" alt="Nextcloud"></td></tr>
		<tr><td><h1>Nouveau partage</h1></td></tr>
		<tr><td>
			<p>Bonjour <strong>Jean-Luc</strong>, <em>Alice</em> a partagé un dossier avec vous.</p>
			<p><a href="https://cloud.sadoj-rp.fr/s/abc(123)">Ouvrir [le dossier]</a></p>
			<ul>
				<li>Rapport d'intervention</li>
				<li>Pièces justificatives</li>
			</ul>
		</td></tr>
	</table>
	<script>alert('xss')</script>
</body>
</html>
HTML;

		$markdown = $this->converter->convert($html);

		self::assertStringNotContainsString('font-family', $markdown);
		self::assertStringNotContainsString('Ignored title', $markdown);
		self::assertStringNotContainsString('Invisible preheader', $markdown);
		self::assertStringNotContainsString('alert', $markdown);
		self::assertStringNotContainsString('cid:logo.png', $markdown);

		self::assertStringContainsString('## Nouveau partage', $markdown);
		self::assertStringContainsString('**Jean-Luc**', $markdown);
		self::assertStringContainsString('*Alice*', $markdown);
		self::assertStringContainsString('[Ouvrir (le dossier)](https://cloud.sadoj-rp.fr/s/abc%28123%29)', $markdown);
		self::assertStringContainsString('• Rapport d\'intervention', $markdown);
		self::assertStringContainsString('• Pièces justificatives', $markdown);
	}

	public function testStripsUnsafeSchemesAndDeduplicatesRawUrlLinks(): void {
		$html = '<p><a href="https://cloud.sadoj-rp.fr/login">https://cloud.sadoj-rp.fr/login</a></p>'
			. '<p><a href="javascript:alert(1)">Click</a></p>'
			. '<p><a href="mailto:contact@sadoj-rp.fr">contact@sadoj-rp.fr</a></p>';

		$markdown = $this->converter->convert($html);

		self::assertStringContainsString('https://cloud.sadoj-rp.fr/login', $markdown);
		self::assertStringNotContainsString('[https://cloud.sadoj-rp.fr/login]', $markdown);
		self::assertStringNotContainsString('javascript:', $markdown);
		self::assertStringContainsString('Click', $markdown);
		self::assertStringContainsString('contact@sadoj-rp.fr', $markdown);
	}

	public function testHandlesCodeBlocksAndBlockquotes(): void {
		$html = '<blockquote><p>Note importante</p></blockquote><p>Utilisez <code>occ status</code>.</p><pre>line 1' . "\n" . 'line 2</pre>';

		$markdown = $this->converter->convert($html);

		self::assertStringContainsString('> Note importante', $markdown);
		self::assertStringContainsString('`occ status`', $markdown);
		self::assertStringContainsString("```\nline 1\nline 2\n```", $markdown);
	}
}
