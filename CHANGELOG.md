# Changelog

What changed in each release of pooch_mail.

## Unreleased
Nothing yet.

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

[0.2.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.2.0
[0.1.0]: https://github.com/kevinkaske/pooch_mail/releases/tag/v0.1.0
