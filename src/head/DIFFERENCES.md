# Differences from upstream

- Head configuration is shared for the worker lifetime. Register defaults and error pages during boot; use the runtime resolvers for request-specific values. See [runtime defaults](https://hypervel.org/docs/head#runtime-defaults).
- Livewire integration is not provided. Use Blade or Inertia for page rendering.
