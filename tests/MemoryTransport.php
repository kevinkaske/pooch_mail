<?php
declare(strict_types=1);

namespace PoochMail\Tests;

use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/** Keeps sent messages in memory, or fails every send */
final class MemoryTransport extends AbstractTransport
{
	/** @var list<Email> */
	public array $sent = [];
	public bool $fail = false;

	protected function doSend(SentMessage $message): void
	{
		if ($this->fail) {
			throw new RuntimeException('SMTP server unavailable');
		}
		$this->sent[] = $message->getOriginalMessage();
	}

	public function __toString(): string
	{
		return 'memory://';
	}
}
