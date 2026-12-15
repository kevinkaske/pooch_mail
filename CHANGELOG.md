# Changelog

What changed in each release of pooch_mail.

## Unreleased
Nothing yet.

## [0.4.0] - 2026-12-15

### Security
- A message's text (`body_text` and `body_html`) is cleared as soon as it's sent, and 2 days after the last attempt if it's
  given up on. It used to stay in the table for 30 days, so anyone who could read the table or a backup could use the sign-in
  and password reset links in it. The address, subject, status, attempts and times are kept as before.

### Added
- `resend($id)` tries a message that was given up on again, with a new set of attempts, while it still has its text.
- The `keep_failed_days` setting: how many days a message that was given up on keeps its text. 2 by default, at least 1.
- The `keep_bodies` setting, off by default, keeps the text of every message until it's pruned, for apps that need a copy of
  what was sent. The README explains the risk.

### Changed
- `prune()` also clears the text of messages given up on more than `keep_failed_days` ago. The `send_email` job already runs
  it; if your app doesn't, run it at least daily.
- A message whose text was cleared is never sent, even if you raise `max_attempts`. If your app emails something it can't show
  again, such as a code it stores only as a hash, resend the message or issue a new code within those 2 days.

### Upgrading
There's no change to the table, but messages already sent keep their text until you clear it. Once the new version is
running, run this once (change the table name, the 5 or the 2 if you set `table`, `max_attempts` or `keep_failed_days`):

```sql
UPDATE email_messages SET body_text = '', body_html = NULL
WHERE status = 'sent'
   OR (status = 'failed' AND attempts >= 5 AND COALESCE(locked_at, created_at) < UTC_TIMESTAMP() - INTERVAL 2 DAY);
```

Don't clear other failed messages: they're still being retried, or can still be resent. Backups made before this still hold
the text.

## [0.3.0] - 2026-12-14

### Changed
- `retry()` and `prune()` throw `InvalidArgumentException` for a negative number. `retry(0)` sends nothing; it used to send
  one message.

### Fixed
- In development, a message that couldn't be written to `storage/mail/` was marked sent. It's now kept as failed and tried
  again.
- `prune()` with a negative number deleted recent messages, and with a huge one it threw a `TypeError`.
- A message whose last attempt was cut off stayed `sending` forever. `retry()` now marks it `failed` after 15 minutes, so
  `prune()` can delete it later.
- `prune()` counted a message that was given up on from when it was created, so it could be deleted straight after its last
  attempt. It now counts from that attempt. `locked_at` is kept on failed messages for this; no migration is needed.
- `render()` without a `subject` warned about an undefined variable in the layout.
- A subject over 255 characters, or an address over 320, throws `InvalidArgumentException` before anything is saved.
- A message the database refused to save broke the next query on the same connection.

## [0.2.0] - 2026-12-14

### Added
- `Mailer::queue($to, $subject, $template, $vars)`: renders and saves a message like `send()`, without sending it, so it can be
  saved in the same database transaction as the change it's about. Send it after the commit with `deliver($id)`; the
  `send_email` job sends any that never were.

## [0.1.0] - 2026-12-12
The first release.

### Added
- `PoochMail\Mailer`: renders a message from plain-text and HTML view templates (with a shared HTML layout), saves it
  in an `email_messages` table and sends it over SMTP with Symfony Mailer.
- Failed messages are kept and retried by the `send_email` job, up to `max_attempts` times. Each try claims the message
  first, so it's never sent twice at once, and a message stuck sending for 15 minutes is tried again.
- Without a DSN, development writes messages to `storage/mail/`, and production keeps them waiting without using up
  attempts.
- `prune()` deletes old messages, which hold their full text.
- `PoochMail\SendsMail` for controllers and jobs, and a migration, job and example templates in `setup/`.

[0.4.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.4.0
[0.3.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.3.0
[0.2.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.2.0
[0.1.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.1.0
