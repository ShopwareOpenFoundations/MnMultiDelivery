# Security policy

## A foundation, not a supported product

This plugin is an Open Foundation of the [ShopwareCommunityProjects](https://github.com/ShopwareCommunityProjects) organisation: a foundation to build on, not a production-ready, supported product. Check it like your own code before you use it in a shop, and keep it up to date.

## Reporting a vulnerability

You can report a vulnerability **privately** through Shopware's [security reporting form](https://www.shopware.com/en/contact/security-reporting/). We suggest the scope **Shopware 6** and a title starting with `MnMultiDelivery (ShopwareCommunityProjects):`. The form's page also describes Shopware's disclosure policy.

There is **no guarantee** that a report is assessed, answered or fixed, and no timeline. Any fix is made by the maintainer on a best-effort basis.

Please don't open a public issue, pull request or discussion for a vulnerability, and don't publish details before a fix is released. GitHub's private vulnerability reporting isn't used for this repository.

A vulnerability in Shopware itself, not in this plugin, goes to Shopware through the same form: see also [Shopware's security policy](https://github.com/shopware/shopware/security/policy).

## What to include

- The affected version of the plugin and the Shopware and PHP versions.
- Where the problem is: Store API route, storefront page or planner action, administration (the order's *Deliveries* tab), order or mail, or file and line.
- Steps to reproduce, ideally the smallest request or setup that shows it, and what an attacker gains (for example reading or changing another customer's cart, addresses or orders, placing orders at a wrong price or tax, injecting script).
- Any conditions it needs: settings (for example separate orders or a splitting rule), payment method, guest or logged-in customer, SwagCommercial, a headless frontend.
- Whether and how you'd like to be credited.

Please test only against a shop you own or are allowed to test, and never access or change other people's data.

## What may happen next

Nothing below is promised. If a report is confirmed and the maintainer fixes it:

- the fix is released as a patch release for the supported version lines (see below);
- a changelog entry, and where it fits a GitHub security advisory, describes the fixed versions; you are credited unless you prefer not to be.

Until a fix is released, please keep the details private.

## Supported versions

| Version | Security fixes (best effort, no guarantee) |
|---|---|
| 2.x | Yes. After 3.0.0 is released, for 12 months more. |
| 1.x | No. Please update to 2.x. |

Fixes, if any, are released for the newest minor version of a supported line; update to it to receive them.
