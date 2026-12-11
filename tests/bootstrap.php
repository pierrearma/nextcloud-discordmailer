<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($vendorAutoload)) {
	require_once $vendorAutoload;
}

// When running unit tests standalone outside a Nextcloud server checkout, load minimal
// OC\Mail\Message and OC\ServerContainer stubs that match Nextcloud 35's exact signatures.
if (!class_exists(\OC\Mail\Message::class, false)) {
	require_once __DIR__ . '/stubs/OCServerStubs.php';
}
