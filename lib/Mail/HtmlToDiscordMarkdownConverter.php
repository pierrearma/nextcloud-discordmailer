<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Converts Nextcloud HTML emails into clean Discord-compatible Markdown using native DOMDocument.
 *
 * Handles Nextcloud EMailTemplate layout tables, clickable links (`<a href>` -> `[label](url)`),
 * formatting tags, lists, blockquotes, and strips non-content blocks (`<style>`, `<script>`,
 * hidden preheaders, cid: images).
 */
class HtmlToDiscordMarkdownConverter {
	/** @var list<string> */
	private const STRIPPED_TAGS = [
		'style',
		'script',
		'head',
		'title',
		'noscript',
		'meta',
		'link',
		'svg',
		'iframe',
	];

	public function convert(string $html): string {
		$trimmed = trim($html);
		if ($trimmed === '') {
			return '';
		}

		$previousUseErrors = libxml_use_internal_errors(true);
		try {
			$doc = new DOMDocument('1.0', 'UTF-8');
			// Inject explicit UTF-8 meta header so DOMDocument decodes multibyte French/UTF-8 text cleanly
			// without relying on deprecated mb_convert_encoding(..., 'HTML-ENTITIES').
			$wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
				. $trimmed
				. '</body></html>';

			$doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

			$body = $doc->getElementsByTagName('body')->item(0);
			if ($body === null) {
				return $this->normalizePlainText(strip_tags($trimmed));
			}

			$raw = $this->renderChildren($body, 0, false);
			return $this->postProcess($raw);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previousUseErrors);
		}
	}

	public function normalizePlainText(string $plain): string {
		$text = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
		return $this->postProcess($text);
	}

	private function renderChildren(DOMNode $parent, int $listDepth, bool $inPre): string {
		$output = '';
		foreach ($parent->childNodes as $child) {
			$output .= $this->renderNode($child, $listDepth, $inPre);
		}
		return $output;
	}

	private function renderNode(DOMNode $node, int $listDepth, bool $inPre): string {
		if ($node instanceof DOMText) {
			$text = $node->wholeText;
			if ($inPre) {
				return $text;
			}
			$text = str_replace(["\r\n", "\r", "\n", "\t", "\xC2\xA0"], ' ', $text);
			return preg_replace('/ {2,}/', ' ', $text) ?? $text;
		}

		if (!($node instanceof DOMElement)) {
			return '';
		}

		$tag = strtolower($node->tagName);

		if (in_array($tag, self::STRIPPED_TAGS, true) || $this->isHiddenElement($node)) {
			return '';
		}

		return match ($tag) {
			'br' => "\n",
			'hr' => "\n───\n",
			'img' => $this->renderImage($node),
			'a' => $this->renderLink($node, $listDepth),
			'strong', 'b' => $this->wrapInline($this->renderChildren($node, $listDepth, $inPre), '**'),
			'em', 'i' => $this->wrapInline($this->renderChildren($node, $listDepth, $inPre), '*'),
			's', 'del', 'strike' => $this->wrapInline($this->renderChildren($node, $listDepth, $inPre), '~~'),
			'code' => $inPre
				? $this->renderChildren($node, $listDepth, true)
				: $this->wrapCode($this->renderChildren($node, $listDepth, false)),
			'pre' => $this->renderPre($node),
			'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->renderHeading($node, $tag, $listDepth),
			'blockquote' => $this->renderBlockquote($node, $listDepth),
			'ul' => $this->renderList($node, $listDepth, false),
			'ol' => $this->renderList($node, $listDepth, true),
			'tr' => $this->renderTableRow($node, $listDepth),
			'p' => $this->wrapBlock($this->renderChildren($node, $listDepth, $inPre), true),
			'div', 'section', 'article', 'header', 'footer', 'main', 'table', 'tbody', 'thead', 'tfoot' => $this->wrapBlock($this->renderChildren($node, $listDepth, $inPre), false),
			default => $this->renderChildren($node, $listDepth, $inPre),
		};
	}

	private function isHiddenElement(DOMElement $element): bool {
		if ($element->hasAttribute('hidden')) {
			return true;
		}
		if (strtolower($element->getAttribute('aria-hidden')) === 'true') {
			return true;
		}
		$style = strtolower($element->getAttribute('style'));
		if ($style !== '') {
			if (preg_match('/display\s*:\s*none/', $style) === 1) {
				return true;
			}
			if (preg_match('/visibility\s*:\s*hidden/', $style) === 1) {
				return true;
			}
			if (preg_match('/max-height\s*:\s*0(?:px)?\b/', $style) === 1 && preg_match('/opacity\s*:\s*0\b/', $style) === 1) {
				return true;
			}
		}
		return false;
	}

	private function renderImage(DOMElement $node): string {
		$src = trim($node->getAttribute('src'));
		// Ignore embedded template logos (cid:) and tracking pixels.
		if ($src === '' || str_starts_with(strtolower($src), 'cid:') || str_starts_with(strtolower($src), 'data:')) {
			return '';
		}
		$width = $node->getAttribute('width');
		$height = $node->getAttribute('height');
		if ($width === '1' || $height === '1') {
			return '';
		}
		return '';
	}

	private function renderLink(DOMElement $node, int $listDepth): string {
		$href = trim($node->getAttribute('href'));
		$label = trim($this->renderChildren($node, $listDepth, false));
		$label = preg_replace('/\s+/', ' ', $label) ?? $label;

		if ($href === '' || str_starts_with($href, '#')) {
			return $label;
		}

		$lowerHref = strtolower($href);
		if (str_starts_with($lowerHref, 'javascript:') || str_starts_with($lowerHref, 'cid:')) {
			return $label;
		}

		if (str_starts_with($lowerHref, 'mailto:')) {
			$address = substr($href, 7);
			return $label !== '' ? $label : $address;
		}

		if (!str_starts_with($lowerHref, 'http://') && !str_starts_with($lowerHref, 'https://')) {
			return $label;
		}

		$safeUrl = str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $href);

		if ($label === '' || $label === $href || $label === $safeUrl) {
			return $safeUrl;
		}

		// Strip inner brackets so Markdown link syntax stays intact.
		$safeLabel = str_replace(['[', ']'], ['(', ')'], $label);
		return '[' . $safeLabel . '](' . $safeUrl . ')';
	}

	private function renderHeading(DOMElement $node, string $tag, int $listDepth): string {
		$text = trim($this->renderChildren($node, $listDepth, false));
		if ($text === '') {
			return '';
		}
		$prefix = match ($tag) {
			'h1' => '## ',
			'h2' => '### ',
			default => '**',
		};
		if ($prefix === '**') {
			return "\n\n**" . $text . "**\n";
		}
		return "\n\n" . $prefix . $text . "\n";
	}

	private function renderPre(DOMElement $node): string {
		$text = trim($this->renderChildren($node, 0, true), "\r\n");
		if ($text === '') {
			return '';
		}
		$safe = str_replace('```', "'''", $text);
		return "\n```\n" . $safe . "\n```\n";
	}

	private function renderBlockquote(DOMElement $node, int $listDepth): string {
		$inner = trim($this->renderChildren($node, $listDepth, false));
		if ($inner === '') {
			return '';
		}
		$lines = explode("\n", $inner);
		$quoted = array_map(static fn (string $line): string => '> ' . $line, $lines);
		return "\n\n" . implode("\n", $quoted) . "\n\n";
	}

	private function renderList(DOMElement $node, int $listDepth, bool $ordered): string {
		$lines = [];
		$index = 1;
		$indent = str_repeat('  ', $listDepth);

		foreach ($node->childNodes as $child) {
			if (!($child instanceof DOMElement) || strtolower($child->tagName) !== 'li') {
				continue;
			}
			$itemText = trim($this->renderChildren($child, $listDepth + 1, false));
			if ($itemText === '') {
				continue;
			}
			$bullet = $ordered ? ($index . '. ') : '• ';
			$lines[] = $indent . $bullet . $itemText;
			$index++;
		}

		if ($lines === []) {
			return '';
		}

		return "\n" . implode("\n", $lines) . "\n";
	}

	private function renderTableRow(DOMElement $node, int $listDepth): string {
		$cells = [];
		foreach ($node->childNodes as $child) {
			if (!($child instanceof DOMElement)) {
				continue;
			}
			$cellTag = strtolower($child->tagName);
			if ($cellTag !== 'td' && $cellTag !== 'th') {
				continue;
			}
			$cellContent = trim($this->renderChildren($child, $listDepth, false));
			if ($cellContent !== '') {
				$cells[] = $cellContent;
			}
		}

		if ($cells === []) {
			return '';
		}

		return "\n" . implode(' — ', $cells) . "\n";
	}

	private function wrapInline(string $content, string $marker): string {
		$trimmed = trim($content);
		if ($trimmed === '') {
			return '';
		}
		// Avoid double-wrapping identical markers.
		if (str_starts_with($trimmed, $marker) && str_ends_with($trimmed, $marker)) {
			return $content;
		}
		$leadingSpace = str_starts_with($content, ' ') ? ' ' : '';
		$trailingSpace = str_ends_with($content, ' ') ? ' ' : '';
		return $leadingSpace . $marker . $trimmed . $marker . $trailingSpace;
	}

	private function wrapCode(string $content): string {
		$trimmed = trim($content);
		if ($trimmed === '') {
			return '';
		}
		$safe = str_replace('`', "'", $trimmed);
		return '`' . $safe . '`';
	}

	private function wrapBlock(string $content, bool $doubleNewline): string {
		$trimmed = trim($content);
		if ($trimmed === '') {
			return '';
		}
		$sep = $doubleNewline ? "\n\n" : "\n";
		return $sep . $trimmed . $sep;
	}

	private function postProcess(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$lines = explode("\n", $text);
		$cleanedLines = array_map(static fn (string $line): string => rtrim(ltrim($line, " \t") === '' ? '' : $line), $lines);
		$joined = implode("\n", $cleanedLines);
		// Collapse 3+ consecutive newlines into a single blank line.
		$joined = preg_replace("/\n{3,}/", "\n\n", $joined) ?? $joined;
		return trim($joined);
	}
}
