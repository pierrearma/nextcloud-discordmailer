<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Command;

use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordMessageBuilder;
use OCA\DiscordMailRouter\Mail\RecipientSplitter;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command: `occ discord_mail_router:test <discord-id>`
 *
 * Allows administrators to verify the configured Bot Token and DM delivery directly from the shell.
 */
class TestDmCommand extends Command {
	public function __construct(
		private RouterConfig $config,
		private DiscordMessageBuilder $messageBuilder,
		private DiscordApiClient $discordApiClient,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('discord_mail_router:test')
			->setDescription('Send a test Direct Message to a Discord user ID using the configured Bot Token')
			->addArgument(
				'discord-id',
				InputArgument::REQUIRED,
				'Target Discord numeric user ID (17-20 digit snowflake)',
			);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$discordId = trim((string)$input->getArgument('discord-id'));

		if (!RecipientSplitter::isValidSnowflake($discordId)) {
			$output->writeln('<error>Invalid Discord user ID. Expected a 17-20 digit numeric snowflake.</error>');
			return Command::FAILURE;
		}

		if (!$this->config->hasBotToken()) {
			$output->writeln('<error>Discord Bot Token is not configured. Set it via admin settings or: occ config:app:set discord_mail_router bot_token --value="YOUR_TOKEN"</error>');
			return Command::FAILURE;
		}

		$payload = $this->messageBuilder->buildTestPayload();
		$result = $this->discordApiClient->sendDm($discordId, $payload, true);

		if ($result->isSent()) {
			$output->writeln(sprintf('<info>Test DM successfully delivered to Discord user %s.</info>', $discordId));
			return Command::SUCCESS;
		}

		$output->writeln(sprintf(
			'<error>Failed to deliver test DM to %s (HTTP %d%s): %s</error>',
			$discordId,
			$result->httpStatus,
			$result->discordErrorCode !== null ? ', Discord code ' . $result->discordErrorCode : '',
			$result->errorMessage,
		));

		return Command::FAILURE;
	}
}
