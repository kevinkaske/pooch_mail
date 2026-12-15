# Changelog

What changed in each release of pooch_mail.

## Unreleased

### Security
- A message's text (`body_text` and `body_html`) is cleared as soon as it's sent or given up on. It used to stay in the table
  for 30 days, so anyone who could read the table or a backup could use the sign-in and password reset links in it. The
  address, subject, status, attempts and times are kept as before.

### Added
- The `keep_bodies` setting, off by default, keeps the text for apps that need a copy of what was sent. The README explains
  the risk.

### Changed
- A message that was given up on isn't tried again if you raise `max_attempts` later, since its text is gone. If your app
  emails something it can't show again, such as a code it stores only as a hash, make sure it can issue a new one.

### Upgrading
There's no change to the table, but messages already in it keep their text until you clear it. Once the new version is
running, run this once (change the table name, or the 5, if you set `table` or `max_attempts`):

```sql
UPDATE email_messages SET body_text = '', body_html = NULL
WHERE status = 'sent' OR (status = 'failed' AND attempts >= 5);
```

Don't clear other failed messages: they're still being retried and need their text. Backups made before this still hold it.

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

[0.3.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.3.0
[0.2.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.2.0
[0.1.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.1.0
