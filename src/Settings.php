<?php
declare(strict_types=1);

namespace PoochMail;

use InvalidArgumentException;

/**
 * Reads $config['mail'] and fills in defaults:
 *
 *   $config['mail'] = array(
 *       'dsn'       => env('MAIL_DSN'),     // smtp://user:pass@smtp.example.com:587
 *       'from'      => env('MAIL_FROM'),    // hello@example.com
 *       'from_name' => 'Example',
 *   );
 */
final class Settings
{
	private const DEFAULTS = [
		// Where to send: a Symfony Mailer DSN, such as smtp://user:pass@smtp.example.com:587
		'dsn' => '',
		// Who messages come from, and where replies go
		'from' => '',
		'from_name' => '',
		'reply_to' => '',
		// The table messages are kept in
		'table' => 'email_messages',
		// Templates live in views/<views>/, and HTML ones are wrapped in <layout>.html.php if it exists
		'views' => 'emails',
		'layout' => '_layout',
		// How many times a message is tried before it's given up on
		'max_attempts' => 5,
		// How many days a message that was given up on keeps its text after its last attempt, to resend() it
		'keep_failed_days' => 2,
		// Keep the text of every message until it's pruned. Messages can hold live sign-in links
		'keep_bodies' => false,
		// Without a DSN in development, messages are written here instead of sent
		'dev_folder' => null,
	];

	/** @return array<string,mixed> */
	public static function fromConfig(array $config): array
	{
		$settings = array_merge(self::DEFAULTS, is_array($config['mail'] ?? null) ? $config['mail'] : []);
		foreach (['dsn', 'from', 'from_name', 'reply_to', 'table', 'views', 'layout'] as $name) {
			$settings[$name] = trim((string) ($settings[$name] ?? ''));
		}
		$settings['env'] = (string) ($config['env'] ?? 'prod');

		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $settings['table'])) {
			throw new InvalidArgumentException('mail table must be a plain table name.');
		}
		if (!isSafeViewPath($settings['views'])) {
			throw new InvalidArgumentException("mail views must be a folder in views/, such as 'emails'.");
		}
		if ($settings['layout'] !== '' && !isSafeViewPath($settings['layout'])) {
			throw new InvalidArgumentException("mail layout must be a template name such as '_layout', or '' for none.");
		}
		foreach (['from_name', 'from', 'reply_to'] as $name) {
			if (preg_match('/[\r\n]/', $settings[$name])) {
				throw new InvalidArgumentException("mail {$name} can't contain line breaks.");
			}
		}
		$attempts = $settings['max_attempts'];
		if (!is_int($attempts) || $attempts < 1 || $attempts > 100) {
			throw new InvalidArgumentException('mail max_attempts must be a whole number from 1 to 100.');
		}
		if (!is_int($settings['keep_failed_days']) || $settings['keep_failed_days'] < 1) {
			throw new InvalidArgumentException('mail keep_failed_days must be a whole number of days, at least 1.');
		}
		if (!is_bool($settings['keep_bodies'])) {
			throw new InvalidArgumentException('mail keep_bodies must be true or false.');
		}
		$settings['dev_folder'] = (string) ($settings['dev_folder'] ?? (defined('ROOT') ? ROOT.'/storage/mail' : sys_get_temp_dir().'/pooch_mail'));
		return $settings;
	}
}
