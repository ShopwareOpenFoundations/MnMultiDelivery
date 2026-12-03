# Knowledge index
One line per entry. Agents read this file first, then open only the entries relevant to their module or task.
Maintained by /learn, /retro and /tidy. Keep it short: retired entries are removed from this index.

## Learnings
| ID | Type | Scope | Summary | Status |
|---|---|---|---|---|
| [LRN-0001](learnings/LRN-0001-observe-lifecycle-steps-before-documenting-them.md) | mistake | planning | Observe install, uninstall and code removal in a throwaway shop before planning or documenting them | accepted |
| [LRN-0002](learnings/LRN-0002-check-behaviour-claims-against-code-before-planning.md) | mistake | planning | Back every behaviour claim (error code, refusal, "no effect") with code or a test before plan or docs | accepted |
| [LRN-0003](learnings/LRN-0003-run-suites-locally-the-way-ci-runs-them.md) | gotcha | tests-ci | Run suites locally as CI does: example plugin active, lowest core and lowest PHPStan leg; containment asserts on registries | accepted |
| [LRN-0004](learnings/LRN-0004-order-route-persists-the-context.md) | gotcha | separate-orders | The order route persists every context; snapshot and restore the shopper's context around secondary orders | accepted |
| [LRN-0005](learnings/LRN-0005-integration-kernel-and-cart-persistence-quirks.md) | gotcha | tests-ci | Integration kernel quirks: memoized config, cart/context persistence; clean by token, restore settings | accepted |
| [LRN-0006](learnings/LRN-0006-uninstall-runs-without-the-plugins-container.md) | gotcha | global | Uninstall runs on a container without the plugin: only Connection and parameters, no tokens in logs, batches | accepted |
| [LRN-0007](learnings/LRN-0007-verify-history-rewrites-per-commit.md) | convention | release | Verify a history rewrite per commit; compare remote and local refs by command; neutral demo names | accepted |
| [LRN-0008](learnings/LRN-0008-close-releases-only-after-the-post-publish-task.md) | mistake | planning | A release isn't closed until the after-publish task ran; owner steps get a checkable line each | accepted |

## Decisions
| ID | Title | Scope | Status |
|---|---|---|---|
| [ADR-0001](decisions/ADR-0001-shopware-plugin.md) | Built as a Shopware plugin, not an app | global | accepted |
| [ADR-0002](decisions/ADR-0002-cart-processor-split.md) | Split deliveries in a cart processor at priority −5050 | cart-delivery-plan | accepted |
| [ADR-0003](decisions/ADR-0003-no-own-tables.md) | No own tables: cart extensions, config, custom fields | global | accepted |
| [ADR-0004](decisions/ADR-0004-separate-orders-compensation.md) | Separate orders: decorate CartOrderRoute, compensate by cancelling (hardening decided; context restore 2.0.0) | separate-orders | accepted |
| [ADR-0005](decisions/ADR-0005-public-api-policy.md) | Public extension API with a semver compatibility policy (binding from 2.0.0, ADR-0014) | extension-surface | accepted |
| [ADR-0006](decisions/ADR-0006-prebuilt-assets.md) | Ship prebuilt storefront and admin assets | global | superseded by ADR-0007 |
| [ADR-0007](decisions/ADR-0007-release-zip-builds.md) | Build assets at release (shopware-cli zip); no builds in git (postponed by ADR-0015) | global | accepted |
| [ADR-0008](decisions/ADR-0008-commercial-optional-manual-check.md) | SwagCommercial optional; compatibility checked by hand before releases | global | accepted |
| [ADR-0009](decisions/ADR-0009-paypal-blocks-splitting.md) | PayPal blocks splitting by default | cart-delivery-plan | accepted |
| [ADR-0010](decisions/ADR-0010-third-party-rules-always-offered.md) | Third-party splitting rules always offered; they decide via isAvailable() | splitting-strategies | accepted |
| [ADR-0011](decisions/ADR-0011-reference-showcase.md) | Reference / showcase plugin; compatibility policy best effort | global | superseded by ADR-0014 |
| [ADR-0012](decisions/ADR-0012-extra-delivery-costs.md) | Extra deliveries: most expensive charged in full; flat cap pre-filled 4.90 | cart-delivery-plan | accepted |
| [ADR-0013](decisions/ADR-0013-errors-instead-of-silent-fallback.md) | Invalid delivery address or shipping method: error instead of silent fallback | cart-delivery-plan | accepted |
| [ADR-0014](decisions/ADR-0014-binding-semver-promise.md) | Binding SemVer promise from 2.0.0; 2.x supported 12 months after 3.0.0 | global | accepted |
| [ADR-0015](decisions/ADR-0015-committed-builds-source-hash.md) | Committed builds until release zips exist; CI checks a source hash | global | accepted |
| [ADR-0016](decisions/ADR-0016-uninstall-cleans-stored-carts.md) | Uninstall strips the plugin's extensions from stored carts with a direct, batched pass | global | accepted |
