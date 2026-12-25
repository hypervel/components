# PHPStan Level 8 Sweep: Inline Ignores for the Level Switch

Sites where the code is correct and PHPStan cannot see why. Each gets `// @phpstan-ignore <identifier> (<reason>)` in the commit that sets `level: 8`. See the [plan](2026-12-25-1930-phpstan-level-8.md#inline-ignores-for-the-level-switch) for when a site belongs here.

Paths are relative to `src/`. A count after the method means that many lines in it.

## Collections

| File | Site | Identifier | Reason |
|---|---|---|---|
| `collections/src/Collection.php` | `pop()` | `return.type` | the loop pops no more items than the collection holds |
| `collections/src/functions.php` | `enum_try_from()` | `method.nonObject` | a backed enum always has a backing type |

## Support

| File | Site | Identifier | Reason |
|---|---|---|---|
| `support/src/Optional.php` | `offsetSet()` | `offsetAccess.invalidOffset` | a null offset appends to an ArrayAccess value |
| `support/src/Stringable.php` | `offsetSet()` | `offsetAssign.dimType` | PHP rejects appending to a string |
| `support/src/Testing/Fakes/QueueFake.php` | `pushToConnection()` | `method.nonObject` | a fake that lets jobs through is created with the queue factory |

## Container

| File | Site | Identifier | Reason |
|---|---|---|---|
| `container/src/Container.php` | `resolveClass()` ×2, `resolveVariadicClass()` ×2 | `argument.type` | called only for parameters with a class |
| `container/src/Container.php` | `beforeResolving()`, `resolving()`, `afterResolving()` | add `assign.propertyType` to the existing ignore | a type is always given with its callback |

## Console

| File | Site | Identifier | Reason |
|---|---|---|---|
| `console/src/Command.php` | `configureUsingFluentDefinition()` | `argument.type` | called only when a signature is set |
| `console/src/Command.php` | `resolveCommand()` | `method.nonObject` | a command that calls another by name runs inside a console application |
| `console/src/Commands/ScheduleTestCommand.php` | `handle()` | `argument.type` | only callback events have no command |
| `console/src/Scheduling/Event.php` | `execute()`, `runProcess()` | `argument.type` | only callback events have no command, and they override `execute()` |
| `console/src/Scheduling/Event.php` | `getSummaryForDisplay()` | `return.type` | only callback events have no command, and they override this method |
| `console/src/Scheduling/Schedule.php` | `command()` | `argument.type` | a command without a name fails on `exec()`'s string parameter |
