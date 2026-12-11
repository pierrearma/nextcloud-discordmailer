<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 pierrearma
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Minimal Nextcloud 35 internal class stubs for standalone PHPUnit and Psalm runs
 * outside a full Nextcloud server checkout.
 */

namespace OC\Mail {
	use OCP\Defaults;
	use OCP\EventDispatcher\IEventDispatcher;
	use OCP\IConfig;
	use OCP\IL10N;
	use OCP\IURLGenerator;
	use OCP\L10N\IFactory;
	use OCP\Mail\IAttachment;
	use OCP\Mail\IEMailTemplate;
	use OCP\Mail\IEmailValidator;
	use OCP\Mail\IMailer;
	use OCP\Mail\IMessage;
	use Psr\Log\LoggerInterface;
	use Symfony\Component\Mime\Email;

	if (!class_exists(Message::class, false)) {
		class Message implements IMessage {
			/** @var array<int|string, string> */
			private array $to = [];
			/** @var array<int|string, string> */
			private array $from = [];
			/** @var array<int|string, string> */
			private array $replyTo = [];
			/** @var array<int|string, string> */
			private array $cc = [];
			/** @var array<int|string, string> */
			private array $bcc = [];

			public function __construct(
				private Email $symfonyEmail,
				private bool $plainTextOnly = false,
			) {
			}

			public function attach(IAttachment $attachment): IMessage {
				return $this;
			}

			public function attachInline(string $body, string $name, ?string $contentType = null): IMessage {
				$this->symfonyEmail->embed($body, $name, $contentType);
				return $this;
			}

			public function setFrom(array $addresses): IMessage {
				$this->from = $addresses;
				return $this;
			}

			/** @return array<int|string, string> */
			public function getFrom(): array {
				return $this->from;
			}

			public function setReplyTo(array $addresses): IMessage {
				$this->replyTo = $addresses;
				return $this;
			}

			/** @return array<int|string, string> */
			public function getReplyTo(): array {
				return $this->replyTo;
			}

			public function setTo(array $recipients): IMessage {
				$this->to = $recipients;
				return $this;
			}

			/** @return array<int|string, string> */
			public function getTo(): array {
				return $this->to;
			}

			public function setCc(array $recipients): IMessage {
				$this->cc = $recipients;
				return $this;
			}

			/** @return array<int|string, string> */
			public function getCc(): array {
				return $this->cc;
			}

			public function setBcc(array $recipients): IMessage {
				$this->bcc = $recipients;
				return $this;
			}

			/** @return array<int|string, string> */
			public function getBcc(): array {
				return $this->bcc;
			}

			public function setSubject(string $subject): IMessage {
				$this->symfonyEmail->subject($subject);
				return $this;
			}

			public function getSubject(): string {
				return $this->symfonyEmail->getSubject() ?? '';
			}

			public function setPlainBody(string $body): IMessage {
				$this->symfonyEmail->text($body);
				return $this;
			}

			public function getPlainBody(): string {
				$body = $this->symfonyEmail->getTextBody();
				return is_string($body) ? $body : '';
			}

			public function setHtmlBody(string $body): IMessage {
				if (!$this->plainTextOnly) {
					$this->symfonyEmail->html($body);
				}
				return $this;
			}

			public function getSymfonyEmail(): Email {
				return $this->symfonyEmail;
			}

			public function useTemplate(IEMailTemplate $emailTemplate): IMessage {
				$this->setSubject($emailTemplate->renderSubject());
				$this->setPlainBody($emailTemplate->renderText());
				if (!$this->plainTextOnly) {
					$this->setHtmlBody($emailTemplate->renderHtml());
				}
				return $this;
			}

			public function setAutoSubmitted(string $value): IMessage {
				return $this;
			}
		}
	}

	if (!class_exists(Mailer::class, false)) {
		class Mailer implements IMailer {
			public function __construct(
				private IConfig $config,
				private LoggerInterface $logger,
				private Defaults $defaults,
				private IURLGenerator $urlGenerator,
				private IL10N $l10n,
				private IEventDispatcher $dispatcher,
				private IFactory $l10nFactory,
				private IEmailValidator $emailValidator,
			) {
			}

			public function createMessage(): IMessage {
				return new Message(new Email(), false);
			}

			public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
				throw new \BadMethodCallException('Stub only');
			}

			public function createAttachmentFromPath(string $path, $contentType = null): IAttachment {
				throw new \BadMethodCallException('Stub only');
			}

			public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate {
				throw new \BadMethodCallException('Stub only');
			}

			public function send(IMessage $message): array {
				return [];
			}

			public function validateMailAddress(string $email): bool {
				return true;
			}
		}
	}
}

namespace OC {
	use Closure;
	use OCP\IContainer;
	use Psr\Container\ContainerInterface;

	if (!class_exists(Server::class, false)) {
		abstract class Server implements ContainerInterface, IContainer {
			/**
			 * @param string $name
			 * @param Closure $closure
			 * @param bool $shared
			 */
			abstract public function registerService($name, Closure $closure, $shared = true);
		}
	}
}

namespace OC\AppFramework\DependencyInjection {
	use OC\Server;
	use Psr\Container\ContainerInterface;

	if (!class_exists(DIContainer::class, false)) {
		abstract class DIContainer implements ContainerInterface {
			abstract public function getServer(): Server;
		}
	}
}
