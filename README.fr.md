# Discord Mail Router (`discord_mail_router`)

*Lire dans d'autres langues : [English](README.md) | **Français***

Extension Nextcloud (compatible **Nextcloud 35 / Hub 26**, PHP 8.2+) agissant comme un routeur sélectif pour tous les e-mails sortants de Nextcloud, **sans serveur SMTP intermédiaire ni conteneur supplémentaire**.

## Fonctionnalités

- **Routage sélectif basé sur le domaine** :
  - Destinataires classiques (ex. `contact@example.com`) → envoyés via la configuration SMTP/Sendmail native de Nextcloud.
  - Destinataires Messages privés Discord (`<discord_user_id>@id.discord`, domaine configurable) → interceptés et envoyés en message privé (DM) via l'**API REST Discord v10** (Bot Token).
  - Destinataires Canaux Discord (`<discord_channel_id>@channel.discord`, domaine configurable, avec liste blanche optionnelle d'IDs de canaux) → publiés directement dans les salons textuels, salons d'annonces ou fils (threads) Discord via le même Bot.
  - E-mails mixtes (`To`, `Cc`, `Bcc`) → séparation stricte des canaux, **zéro fuite** d'adresses virtuelles Discord dans les en-têtes SMTP.
- **Conversion HTML → Markdown & Embed Discord** :
  - Conversion propre du HTML Nextcloud (`<a href>` → `[texte](url)`, gras, italique, listes, citations, nettoyage `<style>` / `<script>` / logo `cid:`), fallback sur `PlainBody`, respect strict des limites Discord (256 / 4096 / 6000 caractères).
  - Gestion des pièces jointes configurable en administration : transfert (`transfer`, jusqu'à 10 Mo par fichier, invitations `.ics` incluses), liste seule (`list_only`), ou ignoré (`ignore`).
- **Résilience & Rate-Limit** :
  - Cache des canaux DM via `OCP\ICacheFactory` (TTL 24 h).
  - Retry immédiat court sur HTTP 429 (`Retry-After <= 3s`) et **rattrapage asynchrone automatique** via `OCP\BackgroundJob\QueuedJob` (`cron.php`, backoff exponentiel, 5 tentatives max) pour les rate-limits prolongés et erreurs `5xx`.
  - Aucun retry sur les erreurs permanentes (`50007` DM fermés, `10013` utilisateur inconnu, `10003` canal introuvable, `50001` accès manquant, `50013` permissions manquantes, `401` token invalide).
- **Administration & Multilingue** :
  - Page d'administration Vue 3 / `@nextcloud/vue` (**Paramètres d'administration → Routeur Mail Discord**) avec outil de test DM / Canal et liste blanche optionnelle de canaux.
  - Multilingue natif Nextcloud : anglais (`l10n/en.json` & `l10n/en.js`, également langue source) et français (`l10n/fr.json` & `l10n/fr.js`).
  - Commande CLI `occ discord_mail_router:test <discord_id> [--channel]`.

## Installation sur Nextcloud 35

> **Important :** le dossier déployé dans `custom_apps/` doit s'appeler **`discord_mail_router`** (identifiant `<id>` déclaré dans `appinfo/info.xml`).

```bash
# Option 1 : depuis une archive release (GitHub Releases ou `make appstore`)
tar -xzf discord_mail_router-1.0.0.tar.gz -C /var/www/nextcloud/custom_apps/

# Option 2 : depuis ce dépôt (compiler d'abord le frontend)
git clone https://github.com/pierrearma/nextcloud-discordmailer.git /var/www/nextcloud/custom_apps/discord_mail_router
cd /var/www/nextcloud/custom_apps/discord_mail_router && npm ci && npm run build

# Permissions & activation
chown -R www-data:www-data /var/www/nextcloud/custom_apps/discord_mail_router
sudo -u www-data php /var/www/nextcloud/occ app:enable discord_mail_router
```

## Mise à jour

> Ta configuration (token du Bot, domaine cible, gestion des pièces jointes, etc.) est stockée dans la base de données Nextcloud (`oc_appconfig`) et est conservée lors du remplacement du dossier de l'extension.

```bash
# Option 1 : depuis une nouvelle archive release (recommandé)
rm -rf /var/www/nextcloud/custom_apps/discord_mail_router
tar -xzf discord_mail_router-<version>.tar.gz -C /var/www/nextcloud/custom_apps/

# Option 2 : depuis un clone Git
cd /var/www/nextcloud/custom_apps/discord_mail_router
git pull
npm ci && npm run build

# Permissions & mise à jour Nextcloud
chown -R www-data:www-data /var/www/nextcloud/custom_apps/discord_mail_router
sudo -u www-data php /var/www/nextcloud/occ upgrade
```

## Configuration via `occ` ou Interface Admin

```bash
# Définir le token du Bot Discord
sudo -u www-data php occ config:app:set discord_mail_router bot_token --value="VOTRE_BOT_TOKEN"

# Options facultatives (valeurs par défaut ci-dessous)
sudo -u www-data php occ config:app:set discord_mail_router routing_enabled --value="true" --type=boolean
sudo -u www-data php occ config:app:set discord_mail_router target_domain --value="id.discord"
sudo -u www-data php occ config:app:set discord_mail_router channel_target_domain --value="channel.discord"
sudo -u www-data php occ config:app:set discord_mail_router allowed_channel_ids --value="" # liste optionnelle d'IDs séparés par des virgules
sudo -u www-data php occ config:app:set discord_mail_router attachment_mode --value="transfer"
sudo -u www-data php occ config:app:set discord_mail_router embed_color --value="#0082C9"

# Tester l'envoi d'un DM ou d'un message de canal depuis la ligne de commande
sudo -u www-data php occ discord_mail_router:test 193737921407221760
sudo -u www-data php occ discord_mail_router:test 123456789012345678 --channel
```

> - Pour les **Messages privés (DM)**, le bot et l'utilisateur doivent partager au moins un serveur Discord et l'utilisateur doit autoriser les messages privés des membres du serveur.
> - Pour les **Canaux Discord**, le bot doit être présent sur le serveur et disposer des permissions `Voir le salon`, `Envoyer des messages`, `Intégrer des liens`, et `Joindre des fichiers` (si le transfert de pièces jointes est activé) sur le canal cible.

## Développement, Tests & Packaging

```bash
# Vérifier les types TS, synchroniser l10n/*.js depuis l10n/*.json et compiler le frontend Vue 3
npm ci
npm run typecheck
npm run l10n:sync
npm run build

# Lancer les tests unitaires, Psalm et php-cs-fixer
composer install
composer test:unit
composer psalm
composer cs:check

# Générer une archive release propre (également automatisé via GitHub Actions)
make appstore
```

## Licence

Copyright © 2026 **pierrearma**.
Distribué sous licence **GNU Affero General Public License v3.0 ou ultérieure (AGPL-3.0-or-later)** — voir [LICENSE](LICENSE) pour plus de détails.
