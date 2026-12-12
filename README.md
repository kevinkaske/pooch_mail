# pooch_mail

Email for [Pooch](https://github.com/kevinkaske/pooch) apps: messages rendered from HTML and plain-text view templates,
sent over SMTP with Symfony Mailer, logged in a table, and retried by a job when sending fails. Without SMTP settings,
messages are written to a folder for development instead of being sent.

**In development: not released yet.**

Requires PHP 8.3+ and Pooch 1.6+.

## License

MIT
