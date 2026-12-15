# pooch_mail

Email for [Pooch](https://github.com/kevinkaske/pooch) apps.

- Messages are rendered from plain-text and HTML view templates, with a shared HTML layout.
- Every message is saved in an `email_messages` table, then sent straight away over SMTP (or any
  [Symfony Mailer](https://symfony.com/doc/current/mailer.html) transport).
- A message that can't be sent stays in the table, and a job tries it again, up to 5 times. A message is never sent by two
  requests or jobs at once.
- Without SMTP settings, development writes messages to `storage/mail/` so you can read them, and production keeps them
  waiting until email is set up.
- A message's text is cleared from the table as soon as it's sent, since it can hold sign-in or reset links. One that's given
  up on keeps its text for 2 days, so you can resend it. What's left (who it went to, the subject, status and times) is
  deleted after 30 days.

Requires PHP 8.3+, Pooch 1.6+ and MySQL.

## Contents
- [Install](#install)
- [Set up](#set-up)
- [Send email](#send-email)
- [Templates](#templates)
- [Reference](#reference)
- [Development](#development)

## Install

```shell
composer require kevinkaske/pooch_mail
```

## Set up

### 1. Config

In `config/config.php`:

```php
$config['mail'] = array(
	'dsn' => env('MAIL_DSN', ''),     // smtp://user:pass@smtp.example.com:587
	'from' => env('MAIL_FROM', ''),   // hello@example.com
	'from_name' => 'Example',
);
```

and on the server, in `.env` (see
[Keeping secrets out of your code](https://github.com/kevinkaske/pooch/blob/master/DEPLOYMENT.md#keeping-secrets-out-of-your-code)):

```shell
MAIL_DSN="smtp://apikey:YOUR_PASSWORD@smtp.example.com:587"
MAIL_FROM=hello@example.com
```

Put the DSN in quotes if it contains `#`. Characters such as `@`, `:` or `/` in the user name or password must be
percent-encoded in the DSN (`@` is `%40`).

All settings, with their defaults:

| Key | Default | |
| --- | --- | --- |
| `dsn` | `''` | Where to send: a Symfony Mailer DSN. Without one, development writes to `dev_folder` and production waits. |
| `from` | `''` | The address messages come from. Required for sending. |
| `from_name` | `''` | The name shown with it. |
| `reply_to` | `''` | Where replies go, if not to `from`. |
| `table` | `email_messages` | The table messages are kept in. |
| `views` | `emails` | Templates are in `views/emails/`. |
| `layout` | `_layout` | HTML messages are wrapped in `views/emails/_layout.html.php`, if it exists. `''` for none. |
| `max_attempts` | `5` | Tries before a message is given up on. |
| `keep_failed_days` | `2` | Days a message that was given up on keeps its text after its last attempt. At least 1. See [What's kept](#whats-kept). |
| `keep_bodies` | `false` | `true` keeps the text of every message until it's pruned. See [What's kept](#whats-kept). |
| `dev_folder` | `storage/mail` in the app | Where development writes messages when there's no `dsn`. |

In development, add `/storage/` to your `.gitignore`.

### 2. Table

Copy `setup/20260101000000_create_email_messages.php` into your `migrations/` folder, give it a current timestamp, and run
`vendor/bin/phinx migrate`.

### 3. The retry job

Copy `setup/jobs/send_email.php` to `jobs/`, and run it every few minutes from cron. It sends messages that couldn't be sent
straight away, deletes messages older than 30 days, and clears the text of ones that were given up on:

```shell
*/5 * * * * cd /var/www/example && vendor/bin/pooch-job send_email
```

### 4. Templates

Copy `setup/views/emails/` to `views/emails/`: a layout and an example `welcome` message.

## Send email

Add `PoochMail\SendsMail` to a controller (or to `ApplicationController`, for all of them):

```php
class AccountsController extends ApplicationController{
	use PoochMail\SendsMail;

	function create(){
		//...
		$this->mailer()->send($user['email'], 'Welcome to Example', 'welcome', array(
			'name' => $user['name'],
			'sign_in_url' => appUrl('/login'),
		));
		$this->redirect('/welcome');
	}
}
```

`send()` renders the message, saves it and sends it, then returns its id. A delivery problem doesn't throw: the message is
kept and the job tries it again. A mistake in your code does throw `InvalidArgumentException`: an invalid address, a subject
that's empty or over 255 characters, or a missing template. Nothing is saved then.

Each message goes to one address. To send to several people, call `send()` for each.

### Saving an email with the change it's about

`send()` sends straight away. If a message must not be lost, such as one holding a gift card code that exists nowhere
else, save it in the same database transaction as the change with `queue()`, then send it after the commit with
`deliver()`:

```php
$this->db->startTransaction();
$this->db->insert('gift_cards', array('code' => $code, 'order_id' => $order_id));
$email_id = $this->mailer()->queue($order['email'], 'Your gift card', 'gift_card', array('code' => $code));
$this->db->commit();

$this->mailer()->deliver($email_id);
```

`queue()` renders and saves the message like `send()`, and throws the same way, but doesn't send it. It uses the mailer's database
connection (`SendsMail` uses `$this->db`), so a rollback removes the message along with the change, and a commit keeps both. If the
request stops before `deliver()`, the job sends the message.

Call `deliver()` after the commit, not inside the transaction: if the transaction were rolled back, the email would already be sent.
Messages queued with a `Mailer` built on a different connection than the transaction's are saved straight away, outside it.

### Outside a controller

Create a mailer with the database and config:

```php
$mailer = new PoochMail\Mailer($db, $config);
```

### What's kept

A message's text (`body_text` and `body_html`) can hold sign-in and password reset links, so it's kept only as long as it's
needed:

- **Sent:** cleared by the same update that marks the message sent.
- **Still being tried:** kept, since the next attempt needs it.
- **Given up on** (`failed`, with no attempts left): kept for 2 days after the last attempt, so you can
  [resend it](#messages-that-were-given-up-on), then cleared by `prune()`, which the job runs. Change the 2 days with
  `keep_failed_days`.

The address, subject, status, attempts and times stay until `prune()` deletes the row. Subjects are kept, so don't put
sign-in codes or other secrets in them.

While a message has its text, anyone who can read the table, or a backup of it, can use any link in it that still works. Make
sign-in and reset links expire well before `keep_failed_days` is up.

If you need a copy of everything that was sent, set `'keep_bodies' => true`. The text of every message then stays until it's
pruned, with the same risk for all that time. Don't turn it on in an app that emails sign-in links.

In development, the files in `storage/mail/` keep the full text, and nothing deletes them.

### Messages that were given up on

With the job running every 5 minutes, a mail server that's down for half an hour can use up all 5 attempts. Once it's
working again, `resend($id)` sends a message that was given up on, with a new set of attempts. To resend all that still have
their text (use your own `max_attempts` for the 5):

```php
$rows = $this->db->rawQuery("SELECT id FROM email_messages WHERE status = 'failed' AND attempts >= 5 AND body_text <> ''");
foreach($rows as $row){
	$this->mailer()->resend($row['id']);
}
```

Links in an old message may have expired. If `last_error` says the last attempt stopped before it finished, the message may
already have arrived.

Once its text is cleared, a message can't be sent again. If your emails hold the only copy of something, such as a gift card
code your app stores only as a hash, watch for `failed` messages, and resend them or issue a new code within those 2 days.

## Templates

Each message is a template in `views/emails/`:

- `welcome.text.php`: the plain-text version. Required.
- `welcome.html.php`: the HTML version. Optional; without it the message is plain text only.

The variables you pass to `send()` are available by name, plus `$subject`. Escape values in HTML templates with `h()`;
the plain-text version shows them as they are:

```php
<p>Hi <?php echo h($name); ?>,</p>
<p><a href="<?php echo h($sign_in_url); ?>">Sign in</a></p>
```

```php
Hi <?php echo $name; ?>,

Sign in at <?php echo $sign_in_url; ?>
```

PHP removes the line break right after a closing `?>` tag. In plain-text templates, leave a space after the tag at the
end of a line to keep the break; pooch_mail removes trailing spaces and extra blank lines.

HTML messages are wrapped in `views/emails/_layout.html.php`, which gets the message's HTML as `$body`. Many email apps
ignore `<style>`, so use inline styles. Links need full addresses: use `appUrl()`.

## Reference

| Method | |
| --- | --- |
| `send($to, $subject, $template, $vars)` | Renders, saves and sends a message. Returns its id. |
| `queue($to, $subject, $template, $vars)` | Renders and saves a message without sending it, for saving it inside a transaction. Returns its id. |
| `render($template, $vars)` | The plain text and HTML (or `null`), without saving or sending. Handy for previews and tests. Pass `subject` in `$vars` if the templates show it. |
| `deliver($id)` | Tries one saved message now. `true` when it was sent. |
| `resend($id)` | Tries a message that was given up on again, with a new set of attempts. `true` when it was sent. Never sends one that was already sent or whose text was cleared. |
| `retry($limit = 100)` | Tries every waiting or failed message with attempts left. Returns `[sent, failed]`. A negative limit throws. |
| `prune($days = 30)` | Deletes messages sent, or given up on, more than `$days` days ago, counted from the last attempt. Returns how many. Negative days throw. Also clears the text of messages given up on more than `keep_failed_days` ago. |
| `isConfigured()` | `true` when `from` and `dsn` are set. |

The table's `status` is `pending` (waiting to be sent), `sending`, `sent` or `failed`, with the number of `attempts`
and the `last_error`. A message stuck in `sending` for 15 minutes (its request or job stopped) is tried again, or
marked `failed` if that was its last attempt. `locked_at` is when the last unsuccessful attempt started. Times are in UTC.

## Development

```shell
composer install
composer test
```

The tests need MySQL: they create a `pooch_mail_test` database, as `root` with no password unless
`POOCH_MAIL_TEST_DB_HOST`, `POOCH_MAIL_TEST_DB_USER` and `POOCH_MAIL_TEST_DB_PASS` are set. Sending uses an in-memory
transport.

## License

MIT
