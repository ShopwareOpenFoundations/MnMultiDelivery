---
id: LRN-0006
type: gotcha
scope: global
status: accepted
created: 2026-12-03
source: FEAT-0001 (T9c)
seen: 1
---
# Plugin uninstall code runs on a container without the plugin and may run inside an admin HTTP request

## Context
`PluginLifecycleService::uninstallPlugin()` deactivates the plugin and rebuilds the container before calling `uninstall()`: the plugin's own services are gone, and core's `CartPersister`, `CartCompressor` service, `CartSerializationCleaner` and loggers are private (`ServiceNotFoundException`, probed on 6.7.16.0). Only `Doctrine\DBAL\Connection` and container parameters are reachable (FEAT-0001 T9c, `src/Service/StoredCartCleaner.php`). Shopware autoloads deactivated plugins too (`DbalKernelPluginLoader`), so stored objects break only when the code is removed, not on deactivation.

## Rule
- Lifecycle code uses only `Connection` and container parameters; construct helpers by hand (`new CartCompressor(...)` from parameters), never fetch services.
- Don't use `CartPersister::save()` for maintenance (it resets `created_at`, i.e. the expiry, and needs a context); read and write payloads with the compressor and a guarded `UPDATE ... WHERE token = ? AND created_at = ?`.
- Never log cart or context tokens (they are login tokens); log counts and ids.
- Work in keyset batches with a time limit; a large shop is told to run the CLI. Unreadable rows are skipped and logged, never fail the uninstall.

## Example
Wrong: `$this->container->get(CartPersister::class)->save($cart, $context)` in `uninstall()`.
Right: `StoredCartCleaner::fromContainer($container)` built from `Connection` and parameters, batches of 100, guarded `UPDATE`.
