# Differences from upstream

- Hypervel commands declare `$signature` or `$name`, `$aliases`, `$description`, `$help` and `$hidden` so lazy lookup and construction agree on inherited defaults. `Signature`, `Aliases`, `Description`, `Help`, `Hidden` and Symfony's `AsCommand` are rejected. Plain Symfony commands still use `AsCommand`. See [command properties](https://hypervel.org/docs/porting-from-laravel#inherited-properties).
- `CommandInput::all([])` returns an empty array. Use `all()` to retrieve all command input.
- Laravel's deprecated `GeneratorCommand::possibleModels()` alias is not ported. Generator commands should call `findAvailableModels()` instead.
- `schedule:run` is a long-running process by default and replaces `schedule:work`. Use `schedule:run --once` in cron entries. See the [scheduling documentation](https://hypervel.org/docs/scheduling#running-the-scheduler).
- Scheduled tasks do not support `user()`. Run the scheduler as the required OS user, or use `exec()` with an explicit command to run an individual task as another user.
- `schedule:list --timezone` converts next-due timestamps but leaves cron expressions in their evaluation timezone because a single converted expression cannot stay correct across daylight-saving changes and month boundaries. See the [timezone documentation](https://hypervel.org/docs/scheduling#timezones).
- `GeneratorCommand` adds a `--module` (`-M`) option to every generator to write files under a local [module](https://hypervel.org/docs/modules), and forwards it to nested generator calls through `runCommand()`. Custom generators must not define a conflicting `module` option or `-M` shortcut.
