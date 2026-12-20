Mail for Hypervel
===

[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/hypervel/mail)

Documentation: https://hypervel.org/docs/mail

## Differences From Laravel

Subclasses of `MailServiceProvider` should override `registerHypervelMailer()` in place of Laravel's `registerIlluminateMailer()`.

Hypervel uses `mail.default` and named `mail.mailers` entries. Laravel 6-style `mail.driver` and top-level transport configuration are not supported.

Hypervel omits Laravel's legacy `Attachment::fromCloudStorage()` helper. Use `Attachment::fromStorageDisk(...)` with a named disk instead.

Hypervel supports Amazon SES through SES v2 only. The `ses` mailer uses the `ses-v2` transport.

The Postmark and Cloudflare transports read their credential only from `key`. Laravel's legacy `token` name is not supported in mailer or `services` configuration.

Ported from: https://github.com/laravel/framework
