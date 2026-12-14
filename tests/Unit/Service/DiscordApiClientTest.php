<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DiscordMailRouter\Tests\Unit\Service;

use OCA\DiscordMailRouter\Config\RouterConfig;
use OCA\DiscordMailRouter\Mail\DiscordAttachment;
use OCA\DiscordMailRouter\Mail\DiscordPayload;
use OCA\DiscordMailRouter\Service\DiscordApiClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DiscordApiClientTest extends TestCase {
	/**
	 * @param array<string, mixed> $cacheStore
	 */
	private function createClient(
		IClient $httpClient,
		array &$cacheStore,
		string $botToken = 'test-bot-token',
		?callable $sleepHook = null,
	): DiscordApiClient {
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($httpClient);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(static function (string $key) use (&$cacheStore) {
			return $cacheStore[$key] ?? null;
		});
		$cache->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$cacheStore): bool {
			$cacheStore[$key] = $value;
			return true;
		});
		$cache->method('remove')->willReturnCallback(static function (string $key) use (&$cacheStore): bool {
			unset($cacheStore[$key]);
			return true;
		});

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => $key === RouterConfig::KEY_BOT_TOKEN ? $botToken : $default,
		);

		$logger = $this->createMock(LoggerInterface::class);

		return new DiscordApiClient(
			$clientService,
			$cacheFactory,
			new RouterConfig($appConfig),
			$logger,
			$sleepHook ?? static function (int $us): void {
			},
		);
	}

	private function mockResponse(int $status, array $body = [], array $headers = []): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body === [] ? '' : (string)json_encode($body));
		$response->method('getHeader')->willReturnCallback(
			static fn (string $name): string => (string)($headers[$name] ?? ''),
		);
		return $response;
	}

	public function testCreatesAndCachesDmChannelThenSendsJsonEmbed(): void {
		$cacheStore = [];
		$calls = [];

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('post')->willReturnCallback(function (string $url, array $options) use (&$calls): IResponse {
			$calls[] = [$url, $options];
			if (str_ends_with($url, '/users/@me/channels')) {
				return $this->mockResponse(200, ['id' => '999888777']);
			}
			return $this->mockResponse(200, ['id' => 'msg_1']);
		});

		$client = $this->createClient($httpClient, $cacheStore);
		$payload = new DiscordPayload(['title' => 'Hello', 'description' => 'World']);

		$res1 = $client->sendDm('193737921407221760', $payload);
		$res2 = $client->sendDm('193737921407221760', $payload);

		self::assertTrue($res1->isSent());
		self::assertTrue($res2->isSent());
		self::assertSame('999888777', $cacheStore['dm_193737921407221760']);
		// 1st call: create DM + post message; 2nd call: post message only (cache hit).
		self::assertCount(3, $calls);
	}

	public function testSendsMultipartWhenAttachmentsArePresent(): void {
		$cacheStore = ['dm_193737921407221760' => '999888777'];
		$capturedOptions = null;

		$httpClient = $this->createMock(IClient::class);
		$httpClient->expects(self::once())->method('post')->willReturnCallback(
			function (string $url, array $options) use (&$capturedOptions): IResponse {
				$capturedOptions = $options;
				return $this->mockResponse(200, ['id' => 'msg_2']);
			},
		);

		$client = $this->createClient($httpClient, $cacheStore);
		$payload = new DiscordPayload(
			['title' => 'Calendar', 'description' => 'Invite'],
			[new DiscordAttachment('invite.ics', 'text/calendar', 'BEGIN:VCALENDAR', 15)],
		);

		$result = $client->sendDm('193737921407221760', $payload);

		self::assertTrue($result->isSent());
		self::assertIsArray($capturedOptions);
		self::assertArrayHasKey('multipart', $capturedOptions);
		self::assertSame('payload_json', $capturedOptions['multipart'][0]['name']);
		self::assertSame('files[0]', $capturedOptions['multipart'][1]['name']);
		self::assertSame('invite.ics', $capturedOptions['multipart'][1]['filename']);
	}

	public function testClassifiesDmClosed50007AsPermanentFailure(): void {
		$cacheStore = ['dm_193737921407221760' => '999888777'];

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('post')->willReturn(
			$this->mockResponse(403, ['code' => 50007, 'message' => 'Cannot send messages to this user']),
		);

		$client = $this->createClient($httpClient, $cacheStore);
		$result = $client->sendDm('193737921407221760', new DiscordPayload(['title' => 'T']));

		self::assertTrue($result->isPermanentFailure());
		self::assertSame(403, $result->httpStatus);
		self::assertSame(50007, $result->discordErrorCode);
	}

	public function testQuickRetriesShortRateLimitAndSucceeds(): void {
		$cacheStore = ['dm_193737921407221760' => '999888777'];
		$sleptMicros = [];
		$attempts = 0;

		$httpClient = $this->createMock(IClient::class);
		$httpClient->method('post')->willReturnCallback(function () use (&$attempts): IResponse {
			$attempts++;
			if ($attempts === 1) {
				return $this->mockResponse(429, ['message' => 'You are being rate limited.', 'retry_after' => 1.5]);
			}
			return $this->mockResponse(200, ['id' => 'msg_ok']);
		});

		$client = $this->createClient(
			$httpClient,
			$cacheStore,
			'token',
			static function (int $us) use (&$sleptMicros): void {
				$sleptMicros[] = $us;
			},
		);

		$result = $client->sendDm('193737921407221760', new DiscordPayload(['title' => 'T']), true);

		self::assertTrue($result->isSent());
		self::assertSame(2, $attempts);
		self::assertCount(1, $sleptMicros);
	}

	public function testLongRateLimitReturnsTransientFailureWithoutBlocking(): void {
		$cacheStore = ['dm_193737921407221760' => '999888777'];
		$slept = false;

		$httpClient = $this->createMock(IClient::class);
		$httpClient->expects(self::once())->method('post')->willReturn(
			$this->mockResponse(429, ['message' => 'Rate limited', 'retry_after' => 45.0]),
		);

		$client = $this->createClient(
			$httpClient,
			$cacheStore,
			'token',
			static function () use (&$slept): void {
				$slept = true;
			},
		);

		$result = $client->sendDm('193737921407221760', new DiscordPayload(['title' => 'T']), true);

		self::assertFalse($slept);
		self::assertTrue($result->isTransientFailure());
		self::assertSame(429, $result->httpStatus);
		self::assertSame(45.0, $result->retryAfterSeconds);
	}

	public function testSendChannelMessagePostsDirectlyWithoutCreatingDmChannel(): void {
		$cacheStore = [];
		$capturedUrls = [];

		$httpClient = $this->createMock(IClient::class);
		$httpClient->expects(self::once())->method('post')->willReturnCallback(
			function (string $url, array $options) use (&$capturedUrls): IResponse {
				$capturedUrls[] = $url;
				return $this->mockResponse(200, ['id' => 'msg_chan_1']);
			},
		);

		$client = $this->createClient($httpClient, $cacheStore);
		$result = $client->sendChannelMessage('987654321098765432', new DiscordPayload(['title' => 'Alert', 'description' => 'Server event']));

		self::assertTrue($result->isSent());
		self::assertSame(['https://discord.com/api/v10/channels/987654321098765432/messages'], $capturedUrls);
		self::assertSame([], $cacheStore);
	}

	public function testSendChannelMessageClassifiesMissingPermissions50013AsPermanentFailure(): void {
		$cacheStore = [];

		$httpClient = $this->createMock(IClient::class);
		$httpClient->expects(self::once())->method('post')->willReturn(
			$this->mockResponse(403, ['code' => DiscordApiClient::DISCORD_ERR_MISSING_PERMISSIONS, 'message' => 'Missing Permissions']),
		);

		$client = $this->createClient($httpClient, $cacheStore);
		$result = $client->sendChannelMessage('987654321098765432', new DiscordPayload(['title' => 'Alert']));

		self::assertTrue($result->isPermanentFailure());
		self::assertSame(403, $result->httpStatus);
		self::assertSame(DiscordApiClient::DISCORD_ERR_MISSING_PERMISSIONS, $result->discordErrorCode);
	}
}
