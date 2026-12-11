<?php
/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Mount point for the Vue 3 / @nextcloud/vue admin settings component.
 * Settings travel via IInitialState (never printed into HTML, bot token never exposed).
 */
?>
<div id="discord-mail-router-admin" class="section">
	<noscript>
		<p><?php p($l->t('JavaScript is required to configure Discord Mail Router from the web interface. You can also configure it using occ config:app:set discord_mail_router.')); ?></p>
	</noscript>
</div>
