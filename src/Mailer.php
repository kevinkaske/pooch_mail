<?php
declare(strict_types=1);

namespace PoochMail;

use Closure;
use InvalidArgumentException;
use MysqliDb;
use RuntimeException;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Outgoing email for a Pooch app.
 *
 * send() renders a message from view templates, saves it in the email_messages table and
 * sends it straight away. A message that can't be sent stays in the table and the
 * send_email job tries it again, up to max_attempts times. Without a DSN, development
 * writes messages to storage/mail/ so you can read them, and production keeps them
 * waiting until email is set up.
 *
 * queue() saves a message without sending it, so it can be saved in the same database
 * transaction as the change it's about, and sent with deliver() after the commit.
 *
 * A message's text can hold sign-in links, so it's cleared once the message is sent, or
 * keep_failed_days after the last attempt if it's given up on (until then, resend() can
 * send it), unless keep_bodies is on.
 *
 * Each try first claims the message in the table, so a message is never sent by two
 * requests or jobs at once.
 */
final class Mailer
{
	/** A message stuck "sending" this long (its process died) can be tried again. */
	public const STALE_AFTER = 900;

	/** The longest address and subject the table holds, in characters */
	private const MAX_ADDRESS = 320;
	private const MAX_SUBJECT = 255;

	/** A message whose text was cleared. One waiting to be sent always has text: render() ends it with a line break */
	private const CLEARED = '(body_text = \'\' AND body_html IS NULL)';
	private const CLEAR = 'body_text = \'\', body_html = NULL';

	/** @var array<string,mixed> */
	private array $settings;
	private Closure $clock;

	/**
	 * @param array<string,mixed> $config the app's $config, with $config['mail'] and $config['env']
	 * @param TransportInterface|null $transport sends instead of the DSN (for tests)
	 */
	public function __construct(private MysqliDb $db, array $config, private ?TransportInterface $transport = null, ?Closure $clock = null)
	{
		$this->settings = Settings::fromConfig($config);
		$this->clock = $clock ?? static fn (): int => time();
	}

	/** True when messages can be sent: a from address and a DSN (or a transport). */
	public function isConfigured(): bool
	{
		return $this->settings['from'] !== '' && ($this->transport !== null || $this->settings['dsn'] !== '');
	}

	/**
	 * Render views/emails/<template>.text.php (and .html.php, if there is one) with $vars,
	 * save the message and try to send it. Returns the message's id.
	 *
	 * A problem sending doesn't throw: the message stays in the table to be tried again. A
	 * bad address, subject or template does throw, since that's a mistake in the code.
	 *
	 * @param array<string,mixed> $vars variables for the templates; $subject is added
	 */
	public function send(string $to, string $subject, string $template, array $vars = []): int
	{
		$id = $this->queue($to, $subject, $template, $vars);
		$this->deliver($id);
		return $id;
	}

	/**
	 * Render and save a message like send(), but don't send it yet. Returns the message's id.
	 *
	 * The message is saved with the database connection the Mailer was built with, so inside
	 * a transaction on that connection it's saved, or rolled back, with the rest of the
	 * change. Call deliver($id) after the commit; if that never happens (the process stops),
	 * the send_email job's retry() sends it. Don't deliver() before the commit: a rollback
	 * would leave an email sent for a change that never happened.
	 *
	 * Throws like send() for a bad address, subject or template, and saves nothing then.
	 *
	 * @param array<string,mixed> $vars variables for the templates; $subject is added
	 */
	public function queue(string $to, string $subject, string $template, array $vars = []): int
	{
		$to = trim($to);
		try {
			new Address($to);
		} catch (Throwable) {
			throw new InvalidArgumentException('Not an email address: '.$to);
		}
		if (mb_strlen($to, 'UTF-8') > self::MAX_ADDRESS) {
			throw new InvalidArgumentException('An email address can be at most '.self::MAX_ADDRESS.' characters.');
		}
		$subject = trim(preg_replace('/[\r\n\t]+/', ' ', $subject));
		if ($subject === '') {
			throw new InvalidArgumentException('An email needs a subject.');
		}
		if (mb_strlen($subject, 'UTF-8') > self::MAX_SUBJECT) {
			throw new InvalidArgumentException('An email subject can be at most '.self::MAX_SUBJECT.' characters.');
		}
		[$text, $html] = $this->render($template, ['subject' => $subject] + $vars);

		// Not $this->db->insert(): when that throws, MysqliDb keeps its values and breaks the next query
		$this->db->rawQuery('INSERT INTO `'.$this->settings['table'].'` (to_email, subject, body_text, body_html, status, attempts, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
			[$to, $subject, $text, $html, 'pending', 0, $this->timestamp()]);
		if ((int) $this->db->count !== 1) {
			throw new RuntimeException('Could not save the email: '.$this->db->getLastError());
		}
		return (int) $this->db->getInsertId();
	}

	/**
	 * The plain text and HTML (or null) of a message, without saving or sending it.
	 * $subject is empty in the templates unless $vars has one.
	 *
	 * @return array{string,string|null}
	 */
	public function render(string $template, array $vars = []): array
	{
		if (!isSafeViewPath($template)) {
			throw new InvalidArgumentException('Not a template name: '.$template.'. Use a name like "welcome" or "orders/shipped".');
		}
		$vars += ['subject' => ''];
		$dir = ROOT.'/views/'.$this->settings['views'].'/';
		if (!is_file($dir.$template.'.text.php')) {
			throw new InvalidArgumentException('Missing email template views/'.$this->settings['views'].'/'.$template.'.text.php');
		}

		// Plain text: drop trailing spaces (templates often leave a space after a closing
		// tag so PHP keeps the line break) and squeeze runs of blank lines
		$text = self::include($dir.$template.'.text.php', $vars);
		$text = preg_replace('/[ \t]+$/m', '', $text);
		$text = trim(preg_replace("/\n{3,}/", "\n\n", $text))."\n";

		$html = null;
		if (is_file($dir.$template.'.html.php')) {
			$html = self::include($dir.$template.'.html.php', $vars);
			$layout = $this->settings['layout'];
			if ($layout !== '' && is_file($dir.$layout.'.html.php')) {
				$html = self::include($dir.$layout.'.html.php', ['body' => $html] + $vars);
			}
		}
		return [$text, $html];
	}

	/**
	 * Try to send one saved message now. Returns true when it was sent. Returns false when it
	 * failed (it will be tried again), when it's already sent, being sent or out of attempts,
	 * and in production while email isn't set up.
	 */
	public function deliver(int $id): bool
	{
		return $this->attempt($id) === true;
	}

	/**
	 * Try a message that was given up on again, with a new set of attempts: once now, and if that
	 * fails, from retry() as usual. Returns true when it was sent now. Returns false for a message
	 * that was already sent or whose text has been cleared; those are never sent again.
	 *
	 * Check last_error first: if the last attempt stopped before it finished, the message may
	 * already have arrived.
	 */
	public function resend(int $id): bool
	{
		$this->db->rawQuery('UPDATE `'.$this->settings['table'].'` SET status = ?, attempts = 0, locked_at = NULL WHERE id = ? AND status = ? AND attempts >= ? AND NOT '.self::CLEARED,
			['pending', $id, 'failed', $this->settings['max_attempts']]);
		return $this->deliver($id);
	}

	/**
	 * Try every message that is waiting or failed (oldest first, at most $limit). Run it from
	 * the send_email job every few minutes. Returns [sent, failed]. Also gives up on messages
	 * whose last attempt never finished.
	 *
	 * @return array{int,int}
	 */
	public function retry(int $limit = 100): array
	{
		if ($limit < 0) {
			throw new InvalidArgumentException('The retry limit can\'t be negative.');
		}
		// locked_at stays, so prune() counts from that attempt
		$this->db->rawQuery('UPDATE `'.$this->settings['table'].'` SET status = ?, last_error = ? WHERE status = ? AND attempts >= ? AND locked_at < ?',
			['failed', 'The last attempt stopped before it finished, so the message may or may not have been sent.',
				'sending', $this->settings['max_attempts'], $this->timestamp($this->now() - self::STALE_AFTER)]);

		[$where, $params] = $this->triable();
		$rows = $this->db->rawQuery('SELECT id FROM `'.$this->settings['table'].'` WHERE '.$where.' ORDER BY id LIMIT '.$limit, $params);
		$sent = 0;
		$failed = 0;
		foreach ((array) $rows as $row) {
			$result = $this->attempt((int) $row['id']);
			if ($result === true) {
				$sent++;
			} elseif ($result === false) {
				$failed++;
			}
		}
		return [$sent, $failed];
	}

	/**
	 * Delete messages sent, or last tried before being given up on, more than $days days ago.
	 * Returns how many were deleted. Also clears the text of messages given up on whose last
	 * attempt was more than keep_failed_days ago, so run it at least daily.
	 */
	public function prune(int $days = 30): int
	{
		if ($days < 0) {
			throw new InvalidArgumentException('The number of days to keep messages can\'t be negative.');
		}
		if (!$this->settings['keep_bodies']) {
			$this->db->rawQuery('UPDATE `'.$this->settings['table'].'` SET '.self::CLEAR.' WHERE status = ? AND attempts >= ? AND COALESCE(locked_at, created_at) < ?',
				['failed', $this->settings['max_attempts'], $this->daysAgo($this->settings['keep_failed_days'])]);
		}
		$before = $this->daysAgo($days);
		$this->db->rawQuery('DELETE FROM `'.$this->settings['table'].'` WHERE (status = ? AND sent_at < ?) OR (status = ? AND (attempts >= ? OR '.self::CLEARED.') AND COALESCE(locked_at, created_at) < ?)',
			['sent', $before, 'failed', $this->settings['max_attempts'], $before]);
		return (int) $this->db->count;
	}

	/** null: not tried (already sent, being sent, out of attempts, or waiting for email to be set up) */
	private function attempt(int $id): ?bool
	{
		$table = $this->settings['table'];
		$developmentFile = !$this->isConfigured() && $this->settings['env'] === 'dev';
		if (!$this->isConfigured() && !$developmentFile) {
			// Waiting for email to be set up doesn't use up attempts
			$this->db->rawQuery('UPDATE `'.$table.'` SET last_error = ? WHERE id = ? AND status = ?',
				['Email isn\'t set up: set dsn and from in $config[\'mail\'].', $id, 'pending']);
			return null;
		}

		// Claim the message, so no other request or job sends it at the same time
		[$where, $params] = $this->triable();
		$this->db->rawQuery('UPDATE `'.$table.'` SET status = ?, attempts = attempts + 1, locked_at = ? WHERE id = ? AND '.$where,
			array_merge(['sending', $this->timestamp(), $id], $params));
		if ((int) $this->db->count !== 1) {
			return null;
		}
		$message = $this->db->rawQueryOne('SELECT * FROM `'.$table.'` WHERE id = ?', [$id]);

		try {
			if ($developmentFile) {
				$this->writeToFolder($message);
			} else {
				$email = (new Email())
					->from(new Address($this->settings['from'], $this->settings['from_name']))
					->to($message['to_email'])
					->subject($message['subject'])
					->text($message['body_text']);
				if ($message['body_html'] !== null) {
					$email->html($message['body_html']);
				}
				if ($this->settings['reply_to'] !== '') {
					$email->replyTo($this->settings['reply_to']);
				}
				(new SymfonyMailer($this->transport ?? Transport::fromDsn($this->settings['dsn'])))->send($email);
			}
			$this->db->rawQuery('UPDATE `'.$table.'` SET status = ?, sent_at = ?, last_error = NULL, locked_at = NULL'.($this->settings['keep_bodies'] ? '' : ', '.self::CLEAR).' WHERE id = ?',
				['sent', $this->timestamp(), $id]);
			return true;
		} catch (Throwable $e) {
			error_log('pooch_mail: email '.$id.' to '.$message['to_email'].' failed (attempt '.$message['attempts'].'): '.$e->getMessage());
			// locked_at stays as the time of the last attempt, for prune()
			$this->db->rawQuery('UPDATE `'.$table.'` SET status = ?, last_error = ? WHERE id = ?',
				['failed', substr($e->getMessage(), 0, 2000), $id]);
			return false;
		}
	}

	/**
	 * The condition for a message that may be tried now: waiting or failed with attempts left,
	 * or stuck "sending" for longer than STALE_AFTER. Never one whose text was cleared: raising
	 * max_attempts, or resend(), would otherwise send it blank.
	 *
	 * @return array{string,list<mixed>}
	 */
	private function triable(): array
	{
		return ['attempts < ? AND (status IN (?, ?) OR (status = ? AND locked_at < ?)) AND NOT '.self::CLEARED,
			[$this->settings['max_attempts'], 'pending', 'failed', 'sending', $this->timestamp($this->now() - self::STALE_AFTER)]];
	}

	/** Development without a DSN: save the message where you can open it */
	private function writeToFolder(array $message): void
	{
		$dir = $this->settings['dev_folder'];
		if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
			throw new RuntimeException('Could not create '.$dir);
		}
		$name = $dir.'/'.gmdate('Ymd-His', $this->now()).'-'.(int) $message['id'];
		$from = $this->settings['from'] !== '' ? $this->settings['from'] : '(no from address set)';
		self::write($name.'.txt', 'From: '.$from."\nTo: ".$message['to_email']."\nSubject: ".$message['subject']."\n\n".$message['body_text']);
		if ($message['body_html'] !== null) {
			self::write($name.'.html', $message['body_html']);
		}
	}

	private static function write(string $file, string $contents): void
	{
		if (@file_put_contents($file, $contents) !== strlen($contents)) {
			throw new RuntimeException('Could not write '.$file.': '.(error_get_last()['message'] ?? 'unknown error'));
		}
	}

	private function now(): int
	{
		return ($this->clock)();
	}

	/** No further back than 1970, so a huge number can't overflow */
	private function daysAgo(int $days): string
	{
		return $this->timestamp($this->now() - min($days, intdiv($this->now(), 86400)) * 86400);
	}

	/** Times are stored in UTC */
	private function timestamp(?int $time = null): string
	{
		return gmdate('Y-m-d H:i:s', $time ?? $this->now());
	}

	/** Render a template file with only $vars in scope */
	private static function include(string $poochMailFile, array $poochMailVars): string
	{
		extract($poochMailVars, EXTR_SKIP);
		ob_start();
		try {
			include $poochMailFile;
			return (string) ob_get_clean();
		} catch (Throwable $e) {
			ob_end_clean();
			throw $e;
		}
	}
}
