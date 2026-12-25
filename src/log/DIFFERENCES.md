# Differences from upstream

- `LogManager`'s protected `get()` method returns `Hypervel\Log\Logger`, because every channel is wrapped in the framework logger. Declare that return type when overriding it. A plain PSR logger returned by an overridden `createEmergencyLogger()` is wrapped the same way.
