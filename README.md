# Discord Mail Router (`discord_mail_router`)

*Read this in other languages: **English** | [Français](README.fr.md)*

A custom Nextcloud app (compatible with **Nextcloud 35 / Hub 26**, PHP 8.2+) that acts as a selective outgoing mail router for all Nextcloud emails, **without any external SMTP relay or additional container**.

## Features

- **Domain-based selective routing**:
  - Standard email recipients (e.g. `contact@example.com`) are delivered through Nextcloud's native SMTP/Sendmail configuration.
  - Discord Direct Message recipients (`<discord_user_id>@id.discord`, configurable domain) are intercepted and delivered as Direct Messages (DMs) via the **Discord REST API v10** using a Discord Bot Token.
  - Discord Channel recipients (`<discord_channel_id>@channel.discord`, configurable domain, with optional channel ID allowlist) are posted directly to Discord text channels, announcement channels, or threads via the same Bot.
  - Mixed emails (`To`, `Cc`, `Bcc`) are strictly split per channel with **zero leakage** of virtual Discord addresses in SMTP headers.
- **HTML → Discord Markdown & Embed conversion**:
  - Cleanly converts Nextcloud HTML emails (`<a href>` → `[label](url)`, bold, italic, lists, blockquotes, stripping `<style>` / `<script>` / inline `cid:` logos), with automatic `PlainBody` fallback and strict enforcement of Discord API limits (256 / 4096 / 6000 characters).
  - Configurable attachment handling in Admin Settings: transfer (`transfer`, up to 10 MB per file including `.ics` calendar invites), list only (`list_only`), or ignore (`ignore`).
- **Resilience & Rate-Limit handling**:
  - DM channel caching via `OCP\ICacheFactory` (24h TTL).
  - Short synchronous retry on HTTP 429 (`Retry-After <= 3s`) and **automatic asynchronous retry** via `OCP\BackgroundJob\QueuedJob` (`cron.php`, exponential backoff, up to 5 attempts) for longer rate limits and `5xx` errors.
  - Permanent errors (`50007` DMs disabled, `10013` unknown user, `10003` unknown channel, `50001` missing access, `50013` missing permissions, `401` invalid token) are never retried and are logged cleanly.
- **Administration & Multilingual**:
  - Vue 3 / `@nextcloud/vue` Admin Settings page (**Administration settings → Discord Mail Router**) with a built-in Test DM / Channel tool and optional channel allowlist.
  - Native Nextcloud i18n/l10n: English (`l10n/en.json` & `l10n/en.js`, also the source language) and French (`l10n/fr.json` & `l10n/fr.js`).
  - CLI command: `occ discord_mail_router:test <discord_id> [--channel]`.

## Installation on Nextcloud 35

> **Important:** The deployed directory inside `custom_apps/` must be named **`discord_mail_router`** (matching the `<id>` declared in `appinfo/info.xml`).

```bash
# Option 1: from a release archive (GitHub Releases or `make appstore`)
tar -xzf discord_mail_router-1.0.0.tar.gz -C /var/www/nextcloud/custom_apps/

# Option 2: from this repository (compile frontend assets first)
git clone https://github.com/pierrearma/nextcloud-discordmailer.git /var/www/nextcloud/custom_apps/discord_mail_router
cd /var/www/nextcloud/custom_apps/discord_mail_router && npm ci && npm run build

# Permissions & enable
chown -R www-data:www-data /var/www/nextcloud/custom_apps/discord_mail_router
sudo -u www-data php /var/www/nextcloud/occ app:enable discord_mail_router
```

## Updating

> Your configuration (Bot Token, target domain, attachment mode, etc.) is stored in Nextcloud's database (`oc_appconfig`) and is preserved when replacing the app folder.

```bash
# Option 1: from a new release archive (recommended)
rm -rf /var/www/nextcloud/custom_apps/discord_mail_router
tar -xzf discord_mail_router-<version>.tar.gz -C /var/www/nextcloud/custom_apps/

# Option 2: from a Git clone
cd /var/www/nextcloud/custom_apps/discord_mail_router
git pull
npm ci && npm run build

# Fix permissions & run Nextcloud upgrade
chown -R www-data:www-data /var/www/nextcloud/custom_apps/discord_mail_router
sudo -u www-data php /var/www/nextcloud/occ upgrade
```

## Configuration via `occ` or Admin UI

```bash
# Set the Discord Bot Token
sudo -u www-data php occ config:app:set discord_mail_router bot_token --value="YOUR_BOT_TOKEN"

# Optional settings (default values shown)
sudo -u www-data php occ config:app:set discord_mail_router routing_enabled --value="true" --type=boolean
sudo -u www-data php occ config:app:set discord_mail_router target_domain --value="id.discord"
sudo -u www-data php occ config:app:set discord_mail_router channel_target_domain --value="channel.discord"
sudo -u www-data php occ config:app:set discord_mail_router allowed_channel_ids --value="" # optional comma-separated channel IDs
sudo -u www-data php occ config:app:set discord_mail_router attachment_mode --value="transfer"
sudo -u www-data php occ config:app:set discord_mail_router embed_color --value="#0082C9"

# Send a test DM or channel message from the command line
sudo -u www-data php occ discord_mail_router:test 193737921407221760
sudo -u www-data php occ discord_mail_router:test 123456789012345678 --channel
```

> - For **Direct Messages**, both the bot and the user must share at least one Discord server and the user must allow direct messages from server members.
> - For **Discord Channels**, the bot must be in the server and have `View Channel`, `Send Messages`, `Embed Links`, and `Attach Files` (when attachment transfer is enabled) permissions on the target channel.

## Development, Testing & Packaging

```bash
# Typecheck, sync l10n/*.js from l10n/*.json, and build the Vue 3 / TypeScript frontend
npm ci
npm run typecheck
npm run l10n:sync
npm run build

# Run unit tests, Psalm, and php-cs-fixer
composer install
composer test:unit
composer psalm
composer cs:check

# Build a clean release tarball (also automated via GitHub Actions)
make appstore
```

## License

Copyright © 2026 **pierrearma**.
Licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)** — see [LICENSE](LICENSE) for details.
