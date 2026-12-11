<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\AppInfo;

use OC\AppFramework\DependencyInjection\DIContainer;
use OC\Mail\Mailer;
use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordMessageBuilder;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Mail\RoutingMailer;
use OCA\DiscordMailRouter\Service\AttachmentStagingService;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\BackgroundJob\IJobList;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Mail\IEmailValidator;
use OCP\Mail\IMailer;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Application bootstrap for discord_mail_router.
 *
 * Registers a lazy global decorator for OCP\Mail\IMailer directly on OC\Server
 * during Coordinator::runInitialRegistration(). This ensures every outgoing
 * email (core, third-party apps, guest password resets, cron.php, occ CLI)
 * passes through RoutingMailer with zero circular dependency and zero overhead
 * on requests that do not send mail.
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'discord_mail_router';

	/**
	 * Dedicated internal server container key for the native OC\Mail\Mailer.
	 * Keeping it under a separate key breaks any circular dependency with IMailer::class.
	 */
	public const NATIVE_MAILER_SERVICE = 'OCA\\DiscordMailRouter\\NativeMailer';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		/** @psalm-suppress DeprecatedInterface */
		$appContainer = $this->getContainer();
		if (!($appContainer instanceof DIContainer)) {
			return;
		}

		/** @psalm-suppress DeprecatedInterface, DeprecatedMethod */
		$server = $appContainer->getServer();

		// 1. Register native OC\Mail\Mailer lazily under an isolated service key.
		// Mirrors OC\Server's own Nextcloud 35 registration verbatim.
		/** @psalm-suppress DeprecatedMethod */
		$server->registerService(
			self::NATIVE_MAILER_SERVICE,
			static function (ContainerInterface $c): Mailer {
				return new Mailer(
					$c->get(IConfig::class),
					$c->get(LoggerInterface::class),
					$c->get(Defaults::class),
					$c->get(IURLGenerator::class),
					$c->get(IFactory::class)->get('lib'),
					$c->get(IEventDispatcher::class),
					$c->get(IFactory::class),
					$c->get(IEmailValidator::class),
				);
			},
			true,
		);

		// 2. Replace OCP\Mail\IMailer globally on OC\Server with our lazy RoutingMailer decorator.
		/** @psalm-suppress DeprecatedMethod */
		$server->registerService(
			IMailer::class,
			static function (ContainerInterface $c) use ($appContainer): IMailer {
				/** @var IMailer $nativeMailer */
				$nativeMailer = $c->get(self::NATIVE_MAILER_SERVICE);

				return new RoutingMailer(
					$nativeMailer,
					$appContainer->get(RouterConfig::class),
					$appContainer->get(RecipientSplitter::class),
					$appContainer->get(DiscordMessageBuilder::class),
					$appContainer->get(DiscordApiClient::class),
					$appContainer->get(AttachmentStagingService::class),
					$c->get(IJobList::class),
					$c->get(LoggerInterface::class),
				);
			},
			true,
		);
	}

	public function boot(IBootContext $context): void {
		// All mail interception is already wired lazily in register().
	}
}
