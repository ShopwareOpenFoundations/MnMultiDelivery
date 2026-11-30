# Data and privacy

Everything Multi Delivery stores or changes in a shop: cart data, configuration, data on orders and deliveries, addresses in customers' address books and a few other items, with purpose, retention and consent, and what uninstalling deletes. It describes what the code does; whether that fits your shop's legal requirements (for example your privacy notice) is for you to assess.

Short version:
- **No tables of its own**, no cookies, no `localStorage` or `sessionStorage`, no third-party services; no data leaves the shop.
- What the customer plans is kept **in the cart** (Shopware's cart storage) until the order is placed, the cart expires or the plugin is uninstalled.
- On orders it stores **which delivery group** each delivery belongs to and, with separate orders, **which orders were placed together**. Both are custom fields of Shopware's order data.
- **Addresses** a customer enters in the planner are added to the customer's own **address book**, as Shopware's address form does.

**Contents:** [Cart](#cart) · [Configuration](#configuration) · [Order data](#order-data) · [Addresses](#addresses) · [Other stored items](#other-stored-items) · [Cookies and browser storage](#cookies-and-browser-storage) · [Uninstalling](#uninstalling)

## Cart

Stored as cart extensions, so they are part of the cart Shopware stores for the customer's context token (the `cart` table, or Redis if the shop stores carts there). "Personal data" means data that tells something about the customer beyond the cart itself.

| Extension | Purpose | Personal data | Retention | Consent |
|---|---|---|---|---|
| `mnDeliveryPlan` | The customer's delivery plan: on or off, the chosen rule, per delivery the chosen address id and shipping method id, which items (and how many) are in which delivery, the deliveries the customer added, and the customer's adjustments per rule. | References only: ids of the customer's own addresses, no address data. | As long as Shopware keeps the cart: deleted when the order is placed; otherwise removed by Shopware's cart cleanup (`shopware.cart.expire_days`, 120 days after the last change by default). Uninstalling removes it, and the other two extensions, from stored carts (see [Uninstalling](#uninstalling)). | Not asked: written when the customer uses the planner, or by the merchant's *Split automatically* setting. |
| `mnDeliveryGroup` | On each delivery of a split cart (two or more deliveries): its group id, label, whether it is fixed, and the warehouse id and name it ships from. Becomes the order delivery's custom field (see [Order data](#order-data)). | No | As the cart. | Not needed (calculation result). |
| `mnSingleDelivery` | The shipping costs Shopware would charge for one delivery, to show what *Ship everything together* saves. | No | As the cart. | Not needed (calculation result). |

While calculating and placing separate orders, the plugin calculates copies of the cart under new, random tokens. Shopware may store such a copy while calculating it; the plugin deletes it right away, and the customer's own cart is never changed by it.

The cart hash extension the plugin adds (the delivery layout, so a plan changed in another tab is noticed when the order is placed) is only used to compute the hash and isn't stored.

## Configuration

The plugin's settings, in Shopware's system configuration (`system_config`), for all sales channels or per sales channel. They hold no personal data; consent isn't needed (shop configuration). Each stays until it is changed; uninstalling without keeping user data deletes them for every sales channel (see [Uninstalling](#uninstalling)).

| Setting key | Setting |
|---|---|
| `MnMultiDelivery.config.enabled` | Let customers split their order |
| `MnMultiDelivery.config.blockedPaymentHandlers` | Payment handlers that keep a single delivery |
| `MnMultiDelivery.config.cartHint` | Mention the option on the cart page |
| `MnMultiDelivery.config.strategies` | Rules customers can choose |
| `MnMultiDelivery.config.defaultStrategy` | Default rule |
| `MnMultiDelivery.config.autoSplit` | Split automatically |
| `MnMultiDelivery.config.deliveryTimeGroupDays` | Delivery time: ship together within (days) |
| `MnMultiDelivery.config.deliveryTimeMaxDeliveries` | Delivery time: maximum deliveries |
| `MnMultiDelivery.config.countryMode` | Deliveries to addresses in another country |
| `MnMultiDelivery.config.separateOrderPaymentHandlers` | Payment handlers that allow separate orders |
| `MnMultiDelivery.config.extraDeliveryCosts` | Shipping costs of additional deliveries |
| `MnMultiDelivery.config.extraDeliveryFlatPrice` | Maximum price per additional delivery |

## Order data

Written when a split cart becomes an order. The values are JSON in the custom fields of Shopware's `order_delivery` and `order` rows; the plugin registers them as two custom field sets so they are typed and listed under *Settings › Custom fields*: `mn_multi_delivery` (*Multi Delivery*, on order deliveries) and `mn_multi_delivery_order` (*Multi Delivery – orders placed together*, on orders).

| Custom field | Purpose | Contents and personal data | Retention | Consent |
|---|---|---|---|---|
| `order_delivery.customFields.mn_multi_delivery` | Which delivery group of the plan an order delivery came from, for the Deliveries tab, the delivery overview, the mail and extensions. Only on orders with more than one delivery. | `group`, `label`, `warehouseId`, `warehouseName`. Nothing about the customer; it is part of the order. | As long as the order delivery: deleted with the order. Uninstalling doesn't remove it. | Not asked: part of the order the customer placed. |
| `order.customFields.mn_multi_delivery_orders` | Links the orders of one checkout with separate orders, for the finish page, the customer account and extensions. On every order of that checkout. | `group` (a random id) and `orders[]` with `id`, `orderNumber`, `country`, `countryIso`, `amountTotal`, `currencyIso` of every order of the checkout. It tells which of the customer's orders belong together; no address or name. | As long as the order: deleted with the order. Uninstalling doesn't remove it. | Not asked: part of the orders the customer placed. |

Other changes to orders:
- **Deliveries:** a split cart becomes one `order_delivery` per delivery, each with its own shipping address and shipping method. These are Shopware's own fields, filled as for any order.
- **Separate orders:** with *Deliveries to addresses in another country* set to one of the separate-order modes, one checkout places several ordinary Shopware orders. If placing fails halfway, the orders already placed and their payments are cancelled (Shopware's state history records the internal comment *Multi Delivery: another order of the same checkout failed*).
- **Administration:** in the order's *Deliveries* tab, users change delivery states and tracking codes (Shopware's fields of the order delivery) and create delivery notes (see [Other stored items](#other-stored-items)).

## Addresses

| Item | Where | Purpose | Retention | Consent |
|---|---|---|---|---|
| Addresses entered in the planner | The customer's address book (`customer_address`), guests included | A customer can enter a new address in a delivery (*New address*). It is validated and saved through Shopware's own address route, added to the customer's address book, and the delivery uses it. Countries the delivery can't go to are refused before anything is saved. | Shopware's: until the customer deletes the address or the customer account is deleted. Guest accounts and their addresses are handled like any of Shopware's guest accounts. Uninstalling doesn't remove them. | The customer's own action (entering and saving the address), as with Shopware's address form. |

Headless clients create addresses with Shopware's `POST /store-api/account/address`; the plugin's Store API stores only the address id in the plan.

## Other stored items

| Item | Where | Purpose | Retention |
|---|---|---|---|
| Rule Builder condition `mnMultiDeliveryCount` | Shopware's rules (`rule_condition`) | *Number of deliveries*, where a user adds it to a rule. | Until the user removes it. Uninstalling doesn't remove it (see [Uninstalling](#uninstalling)). |
| Document config key `mnOrderDeliveryId` | Shopware's documents (`document.config`) | A delivery note created from the *Deliveries* tab (or by an Admin API client) for one delivery carries that delivery's id, so it shows only that delivery's address and items. | As long as the document. Uninstalling doesn't remove it. |
| Order confirmation mail | The mail Shopware sends | For orders with more than one delivery, a list of the deliveries with their addresses is added to the mail when it is sent. Nothing is stored in the mail templates. | Not stored by the plugin. |
| Log entries | The shop's log, as configured | Errors while placing separate orders: an order or its payment couldn't be cancelled, the orders couldn't be linked, or a listener of `SeparateOrdersPlacedEvent` failed. They name order numbers and the error message. | As the shop's log retention. |
| Public assets | `public/bundles/mnmultidelivery` and the compiled theme | The administration and storefront scripts and styles. No data. | Uninstalling and `composer remove` leave the administration build in `public/bundles/mnmultidelivery` (delete the directory by hand if you want); the compiled theme keeps the storefront script until the next `theme:compile`. |

## Cookies and browser storage

None. The plugin sets no cookies, and its storefront and administration scripts don't use `localStorage` or `sessionStorage`. Shopware's own cookies (for example the session) are unaffected.

## Uninstalling

Uninstalling first deactivates the plugin. Deactivating alone deletes nothing: the planner disappears and carts are no longer split. What follows was observed in a Shopware 6.7.16 shop (2.0.0 installed with Composer, uninstalled once with and once without keeping user data).

**Without keeping user data** (`bin/console plugin:uninstall MnMultiDelivery`, or uninstalling in the administration without the option to keep the data):
- the custom field sets `mn_multi_delivery` and `mn_multi_delivery_order` are deleted with their field definitions (by the plugin's `uninstall()`);
- the plugin configuration `MnMultiDelivery.config.*` is deleted for every sales channel (by Shopware);
- installing again starts with the default settings.

**Keeping user data** (`bin/console plugin:uninstall MnMultiDelivery --keep-user-data`, or the corresponding option in the administration): the custom field sets and the configuration stay. Installing the plugin again keeps the custom field sets and the settings made per sales channel, but Shopware writes the plugin's default values for all sales channels when it installs a plugin, so settings made for all sales channels are back at their defaults: check them after installing again.

**In both cases uninstalling cleans the stored carts.** While its code is still there, the plugin removes its cart extensions (`mnDeliveryPlan` and `mnSingleDelivery` on the cart, `mnDeliveryGroup` on its deliveries) from every cart Shopware stores in the `cart` table, compressed or not, for every sales channel. Everything else in a cart stays: its items and the cart's age (Shopware's cart expiry is unchanged). The planned split is gone; a customer who comes back finds the same items, shipped in one delivery. Carts are cleaned in batches; a cart that can't be read is skipped, and skipped carts and the number of cleaned carts are written to PHP's error log. A skipped cart still holds the plan and fails as described in the next sentence once the code is removed: install and uninstall the plugin again before removing the code (the cleanup can run any number of times). Without this, a cart holding a plan would make the Store API's cart responses for that customer fail (500) once the plugin's code is removed, until the cart is ordered, deleted or expires.

Limits:
- **Uninstall before removing the code.** If the code is deleted while the plugin is still installed (deleting `custom/plugins/MnMultiDelivery`, or `composer remove` first), nothing can clean the carts and the 500 above occurs. Put the code back (the carts work again), uninstall, then remove it.
- **Carts stored in Redis** (`shopware.cart.storage.type: redis`) aren't cleaned: once the code is removed, a Redis cart holding a plan fails as above until it expires (Shopware's cart lifetime). The uninstall logs a notice when carts are stored in Redis.
- **Many stored carts:** uninstall with `bin/console plugin:uninstall MnMultiDelivery`; an uninstall from the administration runs in a web request and may be cut off by the web server's timeout.
- **Carts saved during the uninstall:** a cart that a request running at the same time loaded before it was cleaned and saves afterwards may keep the plan.
- **Deactivating** leaves the plans in the carts, so they apply again when the plugin is activated again. The code stays on disk and Shopware keeps loading the plugin's classes, so the carts keep working.

**In both cases these stay** and can be removed by hand if you want:
- **The values on orders:** `order_delivery.customFields.mn_multi_delivery` and `order.customFields.mn_multi_delivery_orders` stay in the orders (without the field sets they are no longer listed under *Settings › Custom fields*, but the data is still there). Orders, their deliveries, addresses and separate orders are ordinary Shopware data and unchanged.
- **Addresses** customers saved in the planner stay in their address books.
- **Rule conditions** `mnMultiDeliveryCount` in your rules. Shopware marks a rule whose condition type it no longer knows as invalid, so such a rule no longer matches: remove the condition from your rules (shipping and payment methods, promotions, flows) before uninstalling.
- **Delivery notes** created per delivery keep their `mnOrderDeliveryId` in the document config.
- **Built files:** the administration build stays in `public/bundles/mnmultidelivery` (also after `composer remove`; delete the directory by hand if you want); the storefront script stays in the compiled theme until the next `theme:compile`. After `composer remove mnaczenski/multi-delivery` run `bin/console theme:compile` and `bin/console cache:clear`.
