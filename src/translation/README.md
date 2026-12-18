Translation for Hypervel
===

[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/hypervel/translation)

Documentation: https://hypervel.org/docs/localization

## Differences From Laravel

- `Translator::setLocale()` changes the locale only for the current coroutine and does not affect other concurrent requests in the worker. Use the boot-only `setBaseLocale()` method to change the worker's default locale. The `setFallback()` method likewise changes the fallback shared by the worker.
- `Translator` rejects JSON translation files whose top-level values are not strings or arrays, naming the file and key. A `null` value is allowed and means the key is untranslated.
- `setLocale()`, `setBaseLocale()`, `setFallback()` and `FileLoader::load()` throw `InvalidArgumentException` for locales containing path separators, `..` or null bytes, or equal to `.`. A locale passed directly to `get()` is therefore rejected when it is loaded from files. Laravel's file loader returns no lines for them instead. Validate user-supplied locales before using them.
- `Translator::localeForChoice()` returns `?string` (`null` when no allowed candidate has the key) so `choice()` never reads a fallback locale excluded by `determineLocalesUsing()`. Non-delegating overrides returning `string` remain compatible; delegating subclasses calling `parent::localeForChoice()` must handle and propagate `null` on a miss.
- `FileLoader` reads each language directory once per worker when it uses the stock `Filesystem`, so translation files added while a worker is running are not loaded until it restarts. A custom `Filesystem` subclass is asked on every lookup, as in Laravel.

Ported from: https://github.com/laravel/framework
