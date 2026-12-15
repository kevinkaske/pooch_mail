<?php
declare(strict_types=1);

namespace PoochMail\Tests;

use InvalidArgumentException;
use MysqliDb;
use PHPUnit\Framework\TestCase;
use PoochMail\Mailer;
use PoochMail\SendsMail;
use PoochMail\Settings;

/**
 * Runs against a MySQL database named pooch_mail_test (created if missing), as root with
 * no password, or POOCH_MAIL_TEST_DB_* environment variables.
 */
final class MailerTest extends TestCase
{
	private static MysqliDb $db;
	/** @var list<string> host, user, password and database, for a second connection */
	private static array $connection;
	private MemoryTransport $transport;
	private string $folder;

	private const CONFIG = [
		'env' => 'prod',
		'mail' => ['from' => 'hello@example.com', 'from_name' => 'Example', 'reply_to' => 'help@example.com'],
	];

	public static function setUpBeforeClass(): void
	{
		$host = getenv('POOCH_MAIL_TEST_DB_HOST') ?: 'localhost';
		$user = getenv('POOCH_MAIL_TEST_DB_USER') ?: 'root';
		$pass = getenv('POOCH_MAIL_TEST_DB_PASS') ?: '';
		$name = 'pooch_mail_test';
		mysqli_report(MYSQLI_REPORT_OFF);
		$server = @new \mysqli($host, $user, $pass);
		if ($server->connect_errno) {
			self::markTestSkipped('MySQL is not available: '.$server->connect_error);
		}
		$server->query('CREATE DATABASE IF NOT EXISTS `'.$name.'` CHARACTER SET utf8mb4');
		$server->close();
		self::$connection = [$host, $user, $pass, $name];
		self::$db = new MysqliDb(...self::$connection);
		// The same table as setup/20260101000000_create_email_messages.php
		self::$db->rawQuery('DROP TABLE IF EXISTS email_messages');
		self::$db->rawQuery('CREATE TABLE email_messages (
			id INT AUTO_INCREMENT PRIMARY KEY,
			to_email VARCHAR(320) NOT NULL,
			subject VARCHAR(255) NOT NULL,
			body_text MEDIUMTEXT NOT NULL,
			body_html MEDIUMTEXT NULL,
			status VARCHAR(10) NOT NULL DEFAULT \'pending\',
			attempts INT NOT NULL DEFAULT 0,
			last_error TEXT NULL,
			created_at DATETIME NOT NULL,
			locked_at DATETIME NULL,
			sent_at DATETIME NULL,
			KEY status_attempts (status, attempts)
		) DEFAULT CHARSET=utf8mb4');
	}

	protected function setUp(): void
	{
		self::$db->rawQuery('DELETE FROM email_messages');
		$this->transport = new MemoryTransport();
		$this->folder = sys_get_temp_dir().'/pooch_mail_test_'.bin2hex(random_bytes(4));
	}

	protected function tearDown(): void
	{
		foreach (glob($this->folder.'/*') ?: [] as $file) {
			unlink($file);
		}
		if (is_dir($this->folder)) {
			rmdir($this->folder);
		}
	}

	private function mailer(array $config = self::CONFIG, ?int $now = null, bool $transport = true): Mailer
	{
		$config['mail']['dev_folder'] = $this->folder;
		return new Mailer(self::$db, $config, $transport ? $this->transport : null, $now === null ? null : static fn (): int => $now);
	}

	private function row(int $id): array
	{
		return self::$db->rawQueryOne('SELECT * FROM email_messages WHERE id = ?', [$id]);
	}

	public function testSendRendersSavesAndSends(): void
	{
		$id = $this->mailer()->send(' sam@example.com ', 'Your code', 'hello', ['name' => 'Sam <&>', 'code' => '42']);

		self::assertCount(1, $this->transport->sent);
		$email = $this->transport->sent[0];
		self::assertSame('sam@example.com', $email->getTo()[0]->getAddress());
		self::assertSame('hello@example.com', $email->getFrom()[0]->getAddress());
		self::assertSame('Example', $email->getFrom()[0]->getName());
		self::assertSame('help@example.com', $email->getReplyTo()[0]->getAddress());
		self::assertSame('Your code', $email->getSubject());
		// Trailing spaces dropped, blank lines squeezed
		self::assertSame("Hi Sam <&>,\n\nYour code is 42.\n", $email->getTextBody());
		// The layout wraps the HTML; the template escapes with h()
		self::assertSame("<html><title>Your code</title><body><p>Hi Sam &lt;&amp;&gt;, your code is <b>42</b>.</p>\n</body></html>\n", $email->getHtmlBody());

		$row = $this->row($id);
		self::assertSame('sent', $row['status']);
		self::assertSame(1, $row['attempts']);
		self::assertNotNull($row['sent_at']);
		self::assertNull($row['locked_at']);
	}

	public function testTextOnlyTemplate(): void
	{
		$this->mailer()->send('sam@example.com', 'Note', 'plain');
		self::assertNull($this->transport->sent[0]->getHtmlBody());
		self::assertSame("Just text.\n", $this->transport->sent[0]->getTextBody());
	}

	public function testFailedSendsAreKeptAndRetried(): void
	{
		$this->transport->fail = true;
		$id = $this->mailer()->send('x@example.com', 'Hello', 'plain');
		$row = $this->row($id);
		self::assertSame('failed', $row['status']);
		self::assertSame(1, $row['attempts']);
		self::assertStringContainsString('SMTP server unavailable', $row['last_error']);

		$this->transport->fail = false;
		self::assertSame([1, 0], $this->mailer()->retry());
		self::assertSame('sent', $this->row($id)['status']);
		self::assertNull($this->row($id)['last_error']);
		self::assertSame([0, 0], $this->mailer()->retry(), 'sent messages are not sent again');
		self::assertCount(1, $this->transport->sent);
	}

	public function testGivesUpAfterMaxAttempts(): void
	{
		$this->transport->fail = true;
		$config = self::CONFIG;
		$config['mail']['max_attempts'] = 3;
		$id = $this->mailer($config)->send('x@example.com', 'Hello', 'plain');
		self::assertSame([0, 1], $this->mailer($config)->retry());
		self::assertSame([0, 1], $this->mailer($config)->retry());
		self::assertSame([0, 0], $this->mailer($config)->retry(), 'out of attempts');
		self::assertSame(3, $this->row($id)['attempts']);
		$this->transport->fail = false;
		self::assertFalse($this->mailer($config)->deliver($id));
	}

	public function testAMessageIsNeverSentTwiceAtOnce(): void
	{
		$id = self::$db->insert('email_messages', ['to_email' => 'x@example.com', 'subject' => 'Hi', 'body_text' => 'Hi',
			'status' => 'sending', 'attempts' => 1, 'locked_at' => gmdate('Y-m-d H:i:s'), 'created_at' => gmdate('Y-m-d H:i:s')]);
		self::assertFalse($this->mailer()->deliver($id), 'another process is sending it');
		self::assertSame([0, 0], $this->mailer()->retry());
		self::assertCount(0, $this->transport->sent);

		// If that process died, the message is tried again once its claim is old
		$later = time() + Mailer::STALE_AFTER + 60;
		self::assertSame([1, 0], $this->mailer(self::CONFIG, $later)->retry());
		self::assertCount(1, $this->transport->sent);
		self::assertSame(2, $this->row($id)['attempts']);
	}

	public function testProductionWithoutEmailSetUpKeepsMessagesWaiting(): void
	{
		$config = ['env' => 'prod', 'mail' => ['from' => 'hello@example.com']];
		$id = $this->mailer($config, null, false)->send('x@example.com', 'Hello', 'plain');
		$row = $this->row($id);
		self::assertSame('pending', $row['status']);
		self::assertSame(0, $row['attempts'], 'waiting for setup does not use up attempts');
		self::assertStringContainsString('isn\'t set up', $row['last_error']);
		self::assertSame([0, 0], $this->mailer($config, null, false)->retry());

		// Once it's set up, the job sends it
		self::assertSame([1, 0], $this->mailer()->retry());
		self::assertSame('sent', $this->row($id)['status']);
	}

	public function testDevelopmentWithoutADsnWritesToAFolder(): void
	{
		$config = ['env' => 'dev', 'mail' => []];
		$id = $this->mailer($config, null, false)->send('x@example.com', 'Your code', 'hello', ['name' => 'Sam', 'code' => '7']);
		self::assertSame('sent', $this->row($id)['status']);
		$text = glob($this->folder.'/*-'.$id.'.txt');
		$html = glob($this->folder.'/*-'.$id.'.html');
		self::assertCount(1, $text);
		self::assertCount(1, $html);
		self::assertStringStartsWith("From: (no from address set)\nTo: x@example.com\nSubject: Your code\n\nHi Sam,", file_get_contents($text[0]));
		self::assertStringContainsString('<b>7</b>', file_get_contents($html[0]));
		self::assertSame('', $this->row($id)['body_text'], 'only the files keep the text');
		self::assertCount(0, $this->transport->sent);
	}

	public function testMistakesThrowAndSaveNothing(): void
	{
		$attempts = [
			'a bad address' => fn () => $this->mailer()->send('not an address', 'Hi', 'plain'),
			'two addresses' => fn () => $this->mailer()->send('a@example.com, b@example.com', 'Hi', 'plain'),
			'an empty subject' => fn () => $this->mailer()->send('a@example.com', " \r\n", 'plain'),
			'a path outside views' => fn () => $this->mailer()->send('a@example.com', 'Hi', '../secrets'),
			'a missing template' => fn () => $this->mailer()->send('a@example.com', 'Hi', 'nope'),
		];
		foreach ($attempts as $name => $attempt) {
			try {
				$attempt();
				self::fail('accepted '.$name);
			} catch (InvalidArgumentException) {
				self::assertSame(0, (int) self::$db->getValue('email_messages', 'COUNT(*)'), $name);
			}
		}
	}

	public function testQueueSavesWithoutSending(): void
	{
		$id = $this->mailer()->queue(' sam@example.com ', 'Your code', 'hello', ['name' => 'Sam', 'code' => '42']);
		self::assertCount(0, $this->transport->sent);
		$row = $this->row($id);
		self::assertSame('pending', $row['status']);
		self::assertSame(0, $row['attempts']);
		self::assertSame('sam@example.com', $row['to_email']);
		self::assertSame("Hi Sam,\n\nYour code is 42.\n", $row['body_text']);
		self::assertStringContainsString('<b>42</b>', $row['body_html']);

		self::assertTrue($this->mailer()->deliver($id));
		self::assertCount(1, $this->transport->sent);
		self::assertSame('Your code', $this->transport->sent[0]->getSubject());
		self::assertSame('sent', $this->row($id)['status']);
		self::assertFalse($this->mailer()->deliver($id), 'not sent twice');
	}

	public function testRetrySendsQueuedMessages(): void
	{
		$id = $this->mailer()->queue('sam@example.com', 'Hello', 'plain');
		self::assertSame([1, 0], $this->mailer()->retry());
		self::assertSame('sent', $this->row($id)['status']);
		self::assertCount(1, $this->transport->sent);
	}

	public function testQueueInsideATransaction(): void
	{
		// Rolled back with the change it's about
		self::$db->startTransaction();
		$this->mailer()->queue('sam@example.com', 'Hello', 'plain');
		self::$db->rollback();
		self::assertSame(0, (int) self::$db->getValue('email_messages', 'COUNT(*)'));

		// Committed with it; until the commit, other connections (the job) can't see it
		self::$db->startTransaction();
		$id = $this->mailer()->queue('sam@example.com', 'Hello', 'plain');
		$other = new MysqliDb(...self::$connection);
		self::assertSame([0, 0], (new Mailer($other, self::CONFIG, $this->transport))->retry());
		self::$db->commit();
		self::assertSame([1, 0], (new Mailer($other, self::CONFIG, $this->transport))->retry());
		self::assertSame('sent', $this->row($id)['status']);
		$other->disconnect();
	}

	public function testQueueMistakesThrowAndSaveNothing(): void
	{
		$attempts = [
			'a bad address' => fn () => $this->mailer()->queue('not an address', 'Hi', 'plain'),
			'an empty subject' => fn () => $this->mailer()->queue('a@example.com', ' ', 'plain'),
			'a path outside views' => fn () => $this->mailer()->queue('a@example.com', 'Hi', '../secrets'),
			'a missing template' => fn () => $this->mailer()->queue('a@example.com', 'Hi', 'nope'),
		];
		foreach ($attempts as $name => $attempt) {
			try {
				$attempt();
				self::fail('accepted '.$name);
			} catch (InvalidArgumentException) {
				self::assertSame(0, (int) self::$db->getValue('email_messages', 'COUNT(*)'), $name);
			}
		}
	}

	public function testLineBreaksInTheSubjectCantAddHeaders(): void
	{
		$this->mailer()->send('a@example.com', "Hi\r\nBcc: everyone@example.com", 'plain');
		$email = $this->transport->sent[0];
		self::assertSame('Hi Bcc: everyone@example.com', $email->getSubject());
		self::assertSame([], $email->getBcc());
	}

	public function testPruneDeletesOldMessages(): void
	{
		$old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
		$recent = gmdate('Y-m-d H:i:s', time() - 86400);
		$rows = [
			'old sent' => ['status' => 'sent', 'attempts' => 1, 'created_at' => $old, 'sent_at' => $old],
			'recent sent' => ['status' => 'sent', 'attempts' => 1, 'created_at' => $recent, 'sent_at' => $recent],
			'old given up' => ['status' => 'failed', 'attempts' => 5, 'created_at' => $old],
			'old still retrying' => ['status' => 'failed', 'attempts' => 2, 'created_at' => $old],
			'old waiting' => ['status' => 'pending', 'attempts' => 0, 'created_at' => $old],
		];
		foreach ($rows as $name => $row) {
			self::$db->insert('email_messages', $row + ['to_email' => 'x@example.com', 'subject' => $name, 'body_text' => 'x']);
		}
		self::assertSame(2, $this->mailer()->prune(30));
		self::assertSame(['old still retrying', 'old waiting', 'recent sent'], array_column(self::$db->rawQuery('SELECT subject FROM email_messages ORDER BY subject'), 'subject'));
	}

	public function testDevelopmentWriteFailuresAreKeptAndRetried(): void
	{
		$config = ['env' => 'dev', 'mail' => []];
		$id = $this->mailer($config, 1800000000, false)->queue('x@example.com', 'Your code', 'hello', ['name' => 'Sam', 'code' => '7']);
		// A folder where the HTML file should go makes the write fail, even as root
		$blocked = $this->folder.'/'.gmdate('Ymd-His', 1800000000).'-'.$id.'.html';
		mkdir($blocked, 0755, true);
		try {
			self::assertFalse($this->mailer($config, 1800000000, false)->deliver($id));
		} finally {
			rmdir($blocked);
		}
		$row = $this->row($id);
		self::assertSame('failed', $row['status']);
		self::assertNull($row['sent_at']);
		self::assertStringContainsString('Could not write', $row['last_error']);

		self::assertSame([1, 0], $this->mailer($config, 1800000000, false)->retry());
		self::assertFileExists($blocked);
	}

	public function testRetryLimit(): void
	{
		foreach (['One', 'Two'] as $subject) {
			$this->mailer()->queue('x@example.com', $subject, 'plain');
		}
		self::assertSame([0, 0], $this->mailer()->retry(0));
		try {
			$this->mailer()->retry(-1);
			self::fail('accepted a negative limit');
		} catch (InvalidArgumentException) {
			self::assertCount(0, $this->transport->sent);
		}
		self::assertSame([1, 0], $this->mailer()->retry(1));
		self::assertSame('One', $this->transport->sent[0]->getSubject());
	}

	public function testPruneRejectsNegativeDaysAndAllowsHugeOnes(): void
	{
		$id = $this->mailer(self::CONFIG, time() - 60)->send('x@example.com', 'Hello', 'plain');
		try {
			$this->mailer()->prune(-1);
			self::fail('accepted negative days');
		} catch (InvalidArgumentException) {
			self::assertSame('sent', $this->row($id)['status']);
		}
		self::assertSame(0, $this->mailer()->prune(PHP_INT_MAX));
		self::assertSame(1, $this->mailer()->prune(0));
	}

	public function testAMessageStuckOnItsLastAttemptIsGivenUpOn(): void
	{
		$now = time();
		$claimed = fn (int $ago): int => self::$db->insert('email_messages', ['to_email' => 'x@example.com', 'subject' => 'Hi', 'body_text' => 'Hi',
			'status' => 'sending', 'attempts' => 5, 'locked_at' => gmdate('Y-m-d H:i:s', $now - $ago), 'created_at' => gmdate('Y-m-d H:i:s', $now - $ago)]);
		$stuck = $claimed(Mailer::STALE_AFTER + 60);
		$active = $claimed(60);

		self::assertSame([0, 0], $this->mailer(self::CONFIG, $now)->retry());
		self::assertCount(0, $this->transport->sent);
		self::assertSame('failed', $this->row($stuck)['status']);
		self::assertStringContainsString('stopped', $this->row($stuck)['last_error']);
		self::assertSame('sending', $this->row($active)['status'], 'still being sent');

		self::assertSame(0, $this->mailer(self::CONFIG, $now)->prune(30));
		self::assertSame(1, $this->mailer(self::CONFIG, $now + 31 * 86400)->prune(30));
	}

	public function testPruneCountsFromTheLastAttempt(): void
	{
		$now = time();
		$id = self::$db->insert('email_messages', ['to_email' => 'x@example.com', 'subject' => 'Hi', 'body_text' => 'Hi',
			'status' => 'failed', 'attempts' => 4, 'created_at' => gmdate('Y-m-d H:i:s', $now - 40 * 86400)]);
		$this->transport->fail = true;
		self::assertSame([0, 1], $this->mailer(self::CONFIG, $now)->retry());
		self::assertSame(0, $this->mailer(self::CONFIG, $now)->prune(30));
		self::assertSame('failed', $this->row($id)['status']);
		self::assertSame(0, $this->mailer(self::CONFIG, $now + 29 * 86400)->prune(30));
		self::assertSame(1, $this->mailer(self::CONFIG, $now + 31 * 86400)->prune(30));
	}

	public function testRenderWithoutASubject(): void
	{
		$warnings = [];
		set_error_handler(function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		});
		try {
			[, $html] = $this->mailer()->render('hello', ['name' => 'Sam', 'code' => '7']);
			[, $titled] = $this->mailer()->render('hello', ['name' => 'Sam', 'code' => '7', 'subject' => 'Your code']);
		} finally {
			restore_error_handler();
		}
		self::assertSame([], $warnings);
		self::assertStringContainsString('<title></title>', $html);
		self::assertStringContainsString('<title>Your code</title>', $titled);
	}

	public function testTooLongForTheTable(): void
	{
		$id = $this->mailer()->queue('a@example.com', str_repeat('é', 255), 'plain');
		self::assertSame(str_repeat('é', 255), $this->row($id)['subject']);
		$address = 'a@'.implode('.', array_fill(0, 6, str_repeat('b', 60))).'.com';
		foreach ([['a@example.com', str_repeat('é', 256)], [$address, 'Hi']] as [$to, $subject]) {
			try {
				$this->mailer()->queue($to, $subject, 'plain');
				self::fail('accepted '.$to.' '.$subject);
			} catch (InvalidArgumentException) {
				self::assertSame(1, (int) self::$db->getValue('email_messages', 'COUNT(*)'));
			}
		}
	}

	public function testAFailedSaveLeavesTheConnectionUsable(): void
	{
		// PHP's default, which apps run with: database errors are exceptions
		mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
		try {
			try {
				// MySQL refuses text that isn't UTF-8
				$this->mailer()->queue('a@example.com', 'Hi', 'hello', ['name' => "\xff", 'code' => '7']);
				self::fail('saved text that is not UTF-8');
			} catch (\mysqli_sql_exception) {
			}
			$id = $this->mailer()->queue('a@example.com', 'Hi', 'plain');
			self::assertSame('pending', $this->row($id)['status']);
			self::assertSame(1, (int) self::$db->getValue('email_messages', 'COUNT(*)'));
		} finally {
			mysqli_report(MYSQLI_REPORT_OFF);
		}
	}

	public function testTheTextIsClearedOnceSent(): void
	{
		$id = $this->mailer()->queue('sam@example.com', 'Your code', 'hello', ['name' => 'Sam', 'code' => '42']);
		self::assertStringContainsString('42', $this->row($id)['body_text']);
		self::assertTrue($this->mailer()->deliver($id));

		// The message itself went out whole
		self::assertStringContainsString('42', $this->transport->sent[0]->getTextBody());
		self::assertStringContainsString('42', $this->transport->sent[0]->getHtmlBody());
		$row = $this->row($id);
		self::assertStringNotContainsString('42', json_encode(['id' => 0, 'created_at' => '', 'sent_at' => ''] + $row));
		self::assertSame('', $row['body_text']);
		self::assertNull($row['body_html']);
		self::assertSame(['sam@example.com', 'Your code', 'sent', 1], [$row['to_email'], $row['subject'], $row['status'], $row['attempts']]);
		self::assertNotNull($row['sent_at']);
	}

	/** A message that has just used its last attempt, at $now */
	private function givenUp(array $config, int $now): int
	{
		$this->transport->fail = true;
		$id = $this->mailer($config, $now)->send('sam@example.com', 'Your code', 'hello', ['name' => 'Sam', 'code' => '42']);
		$this->transport->fail = false;
		self::assertSame('failed', $this->row($id)['status']);
		return $id;
	}

	public function testTheTextIsKeptForRetries(): void
	{
		$now = time();
		$id = $this->givenUp(self::CONFIG, $now);
		// Attempts left: however old, it keeps its text and is sent whole
		$later = $now + 10 * 86400;
		$this->mailer(self::CONFIG, $later)->prune(30);
		self::assertSame([1, 0], $this->mailer(self::CONFIG, $later)->retry());
		self::assertStringContainsString('42', $this->transport->sent[0]->getHtmlBody());
		self::assertSame('', $this->row($id)['body_text']);
	}

	public function testGivenUpMessagesKeepTheirTextForAFewDays(): void
	{
		$now = time();
		foreach ([2 => [], 5 => ['keep_failed_days' => 5]] as $days => $setting) {
			$config = self::CONFIG;
			$config['mail'] += ['max_attempts' => 1] + $setting;
			$id = $this->givenUp($config, $now);

			$this->mailer($config, $now + $days * 86400)->prune(30);
			self::assertStringContainsString('42', $this->row($id)['body_text']);
			self::assertStringContainsString('42', $this->row($id)['body_html']);

			$this->mailer($config, $now + $days * 86400 + 1)->prune(30);
			$row = $this->row($id);
			self::assertSame(['failed', 1, '', null], [$row['status'], $row['attempts'], $row['body_text'], $row['body_html']]);
			self::assertNotNull($row['last_error']);
		}
	}

	public function testClearedMessagesAreNeverSentAndStillPruned(): void
	{
		$now = time();
		$config = self::CONFIG;
		$config['mail']['max_attempts'] = 1;
		$id = $this->givenUp($config, $now);
		$this->mailer($config, $now + 3 * 86400)->prune(30);
		self::assertSame('', $this->row($id)['body_text']);

		self::assertFalse($this->mailer($config)->resend($id));
		$config['mail']['max_attempts'] = 10;
		self::assertSame([0, 0], $this->mailer($config)->retry());
		self::assertFalse($this->mailer($config)->deliver($id));
		self::assertFalse($this->mailer($config)->resend($id));
		self::assertCount(0, $this->transport->sent);
		self::assertSame(1, $this->mailer($config, $now + 31 * 86400)->prune(30));
	}

	public function testResend(): void
	{
		$now = time();
		$config = self::CONFIG;
		$config['mail']['max_attempts'] = 2;
		$id = $this->givenUp($config, $now);
		$this->transport->fail = true;
		self::assertSame([0, 1], $this->mailer($config, $now)->retry());
		self::assertSame([0, 0], $this->mailer($config, $now)->retry(), 'given up on');

		// Still failing a day later: it gets a new set of attempts, and its 2 days start again
		$later = $now + 86400;
		self::assertFalse($this->mailer($config, $later)->resend($id));
		self::assertSame(1, $this->row($id)['attempts']);
		self::assertSame([0, 1], $this->mailer($config, $later)->retry());
		$this->mailer($config, $now + 2 * 86400 + 60)->prune(30);
		self::assertStringContainsString('42', $this->row($id)['body_text']);

		$this->transport->fail = false;
		self::assertTrue($this->mailer($config, $later)->resend($id));
		self::assertStringContainsString('42', $this->transport->sent[0]->getTextBody());
		self::assertSame(['sent', ''], [$this->row($id)['status'], $this->row($id)['body_text']]);

		self::assertFalse($this->mailer($config, $later)->resend($id), 'already sent');
		self::assertFalse($this->mailer($config, $later)->resend(0), 'no such message');
		self::assertCount(1, $this->transport->sent);
	}

	public function testALastAttemptThatWasCutOffKeepsItsTextForAFewDays(): void
	{
		$now = time();
		$id = self::$db->insert('email_messages', ['to_email' => 'x@example.com', 'subject' => 'Hi', 'body_text' => 'secret',
			'status' => 'sending', 'attempts' => 5, 'locked_at' => gmdate('Y-m-d H:i:s', $now), 'created_at' => gmdate('Y-m-d H:i:s', $now)]);
		self::assertFalse($this->mailer(self::CONFIG, $now)->resend($id), 'still being sent');
		foreach ([[3600, 'secret'], [2 * 86400 + 1, '']] as [$after, $text]) {
			$this->mailer(self::CONFIG, $now + $after)->retry();
			$this->mailer(self::CONFIG, $now + $after)->prune(30);
			self::assertSame(['failed', $text], [$this->row($id)['status'], $this->row($id)['body_text']]);
		}
		self::assertCount(0, $this->transport->sent);
	}

	public function testKeepBodies(): void
	{
		$config = self::CONFIG;
		$config['mail'] += ['keep_bodies' => true, 'max_attempts' => 1];
		$vars = ['name' => 'Sam', 'code' => '42'];
		$sent = $this->mailer($config)->send('sam@example.com', 'Your code', 'hello', $vars);
		$this->transport->fail = true;
		$failed = $this->mailer($config)->send('sam@example.com', 'Your code', 'hello', $vars);
		$this->mailer($config, time() + 10 * 86400)->prune(30);
		foreach ([$sent => 'sent', $failed => 'failed'] as $id => $status) {
			$row = $this->row($id);
			self::assertSame($status, $row['status']);
			self::assertStringContainsString('42', $row['body_text']);
			self::assertStringContainsString('42', $row['body_html']);
		}
	}

	public function testSettings(): void
	{
		$defaults = Settings::fromConfig([]);
		self::assertSame('email_messages', $defaults['table']);
		self::assertSame(5, $defaults['max_attempts']);
		self::assertSame(ROOT.'/storage/mail', $defaults['dev_folder']);
		self::assertSame('prod', $defaults['env']);
		foreach ([['table' => 'x; DROP'], ['views' => '../x'], ['layout' => '/etc/x'], ['max_attempts' => 0],
			['max_attempts' => '5'], ['keep_bodies' => 'false'],
			['keep_failed_days' => 0], ['keep_failed_days' => -1], ['keep_failed_days' => '2'], ['keep_failed_days' => 1.5], ['keep_failed_days' => null], ['from_name' => "A\r\nBcc: x@example.com"]] as $bad) {
			try {
				Settings::fromConfig(['mail' => $bad]);
				self::fail('accepted '.json_encode($bad));
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testControllerTrait(): void
	{
		$controller = new class(self::$db) {
			use SendsMail;
			public array $config = ['env' => 'dev', 'mail' => ['dev_folder' => '']];
			public function __construct(public MysqliDb $db)
			{
			}
			public function get(): Mailer
			{
				return $this->mailer();
			}
		};
		self::assertSame($controller->get(), $controller->get());
		self::assertFalse($controller->get()->isConfigured());
	}
}
