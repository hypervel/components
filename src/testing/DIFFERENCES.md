# Differences from upstream

- `ParallelRunner` does not expose Laravel's `getExitCode()` method. ParaTest 7 returns the final exit code directly from `RunnerInterface::run()`, and Hypervel's `execute()` method returns it.
