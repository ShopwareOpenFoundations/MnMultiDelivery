# Security policy

## Reporting a vulnerability

Please report vulnerabilities **privately** through GitHub's private vulnerability reporting: open the repository's [Security tab](https://github.com/ShopwareCommunityProjects/MnMultiDelivery/security) and choose **Report a vulnerability** ([direct link](https://github.com/ShopwareCommunityProjects/MnMultiDelivery/security/advisories/new)). Only the maintainers see the report.

Please don't open a public issue, pull request or discussion for a vulnerability, and don't publish details before a fix is released.

A vulnerability in Shopware itself, not in this plugin, belongs to Shopware: see [Shopware's security policy](https://github.com/shopware/shopware/security/policy).

## What to include

- The affected version of the plugin and the Shopware and PHP versions.
- Where the problem is: Store API route, storefront page or planner action, administration (the order's *Deliveries* tab), order or mail, or file and line.
- Steps to reproduce, ideally the smallest request or setup that shows it, and what an attacker gains (for example reading or changing another customer's cart, addresses or orders, placing orders at a wrong price or tax, injecting script).
- Any conditions it needs: settings (for example separate orders or a splitting rule), payment method, guest or logged-in customer, SwagCommercial, a headless frontend.
- Whether and how you'd like to be credited.

Please test only against a shop you own or are allowed to test, and never access or change other people's data.

## What happens next

1. **Acknowledgement** of the report, on a best-effort basis: this is a project maintained in spare time, without a guaranteed response time.
2. **Assessment:** we confirm the problem (or explain why we don't consider it a vulnerability) and agree the details with you privately.
3. **Fix:** a patch release for every supported version line (see below). Until it is released, the details stay private.
4. **Disclosure:** a GitHub security advisory for the fixed versions (with a CVE where it applies) and a changelog entry. You are credited in both unless you prefer not to be.

## Supported versions

| Version | Security fixes |
|---|---|
| 2.x | Yes. After 3.0.0 is released, for 12 months more. |
| 1.x | No. Please update to 2.x. |

Fixes are released for the newest minor version of a supported line; update to it to receive them.
