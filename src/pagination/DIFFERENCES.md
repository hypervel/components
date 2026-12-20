# Differences from upstream

- Hypervel ships Tailwind pagination views only; Laravel's Bootstrap view selectors are intentionally omitted. Use `Paginator::defaultView()` and `Paginator::defaultSimpleView()` to configure custom pagination views.
- Length-aware paginator JSON includes `current_page_url`.
- Default request resolvers read `RequestContext`; replacing the container's `request` binding does not change pagination state.
