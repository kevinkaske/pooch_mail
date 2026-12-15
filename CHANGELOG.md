# Changelog

What changed in each release of pooch_mail.

## Unreleased
Nothing yet.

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
