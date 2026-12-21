# Differences from upstream

- Custom image drivers and transformation handlers must be registered during worker boot. Registrations affect every subsequent request handled by that worker.
