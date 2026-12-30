# Magento 2 Guest Coupon Limit

Free Magento 2 module from M-Connect Media. It makes the **Uses per Customer** limit of your cart price rules work for guest checkout too, so a one-time coupon cannot be used again and again with the same email address.

- Product page: [mconnectmedia.com/magento-2-guest-coupon-limit.html](https://www.mconnectmedia.com/magento-2-guest-coupon-limit.html)
- Background and manual checks: [Limit a Magento coupon to once per customer, guests included](https://www.mconnectmedia.com/blog/magento-coupon-once-per-customer-guest/)

## The problem

In Marketing > Cart Price Rules you can set **Uses per Customer** to 1 for a welcome coupon. Magento keeps that count per customer account only. In `Magento\SalesRule\Model\Utility::canProcessRule()` the limit is looked up by customer ID, and a guest has no customer ID, so the check never fires. The per-coupon limit in `ValidateCoupon` skips guests the same way.

The result: anyone who checks out as a guest can use WELCOME10 on every order, with the same email address each time, and Magento gives the discount every time.

## What this module does

- When a guest cart has a coupon, and the coupon's rule has Uses per Customer above 0, it counts earlier orders that used the same rule with the same email address. If the count has reached Uses per Customer, the rule does not apply. Magento then removes the coupon and shows its own message, "The coupon code isn't valid. Verify the code and try again."
- The check runs inside the core rule validation, so it covers the cart page, checkout, the REST guest cart API (`PUT /V1/guest-carts/:cartId/coupons/:couponCode`) and the GraphQL `applyCouponToCart` mutation.
- Guests often type the email after the coupon, and Luma checkout sends it to the server only when the payment method is chosen. The discount then drops out of the order summary without any message, sometimes after the shopper has already clicked Place Order. The module therefore checks again when the order is placed (a plugin on `QuoteManagement::submit()` and the `sales_model_service_quote_submit_before` event). If the coupon was refused for that cart, the first Place Order is stopped with the same message or the text you set, and the checkout totals reload at the full price. No order is created and the payment method is not called. The coupon is already gone from the cart, so placing the order again goes through at the full price.
- **Email aliases** count as one address by default: letter case is ignored, `name+anything@example.com` counts as `name@example.com`, and dots in Gmail addresses are ignored (`j.doe@gmail.com` and `jdoe@googlemail.com` are the same person).
- **Shipping address** matching is optional (off by default). With it on, earlier orders to the same street, postcode and country also count.
- Earlier orders placed with a customer account count as well, when the email matches. Orders placed through multi-address checkout are not recorded when they are placed, because Magento doesn't run the event this module listens to there.
- Canceled orders do not count, the same way Magento gives a use back to a customer when an order is canceled.
- After every order that used a coupon rule, it writes one row per rule to `mconnect_guest_coupon_usage`: rule ID, order ID, coupon code, SHA-256 hashes of the email (plain and normalised) and of the shipping address. The plain email and address are never stored.
- A daily cron job deletes rows older than 730 days.
- Every error is caught and written to `var/log/guest_coupon_limit.log`. If the check itself fails, the coupon is allowed. Only a reached limit stops anything.

<!-- mcm-screenshots:start -->
## Video guide

[![Guest Coupon Limit for Magento 2 video guide](docs/guide-poster.jpg)](docs/guide.mp4)

Click the image to watch the video guide (MP4).

## Screenshots

![Guest Coupon Limit for Magento 2: Guest limit settings](docs/guest-coupon-limit-settings.png)
*Guest limit settings* Turn on the guest limit, choose how a returning guest is matched (email, email aliases, shipping address) and whether the limit is checked again when the order is placed.

![Guest Coupon Limit for Magento 2: Uses per Customer on a cart price rule](docs/cart-price-rule-uses-per-customer.png)
*Uses per Customer on a cart price rule* Core Magento applies Uses per Customer to logged-in customers only, as the note under the field says. With the module on, the same number also limits guests.

![Guest Coupon Limit for Magento 2, step by step](docs/flow.gif)

<!-- mcm-screenshots:end -->

## What it does not do

- It changes nothing for logged-in customers. Magento already counts their uses.
- It reads the rule's **Uses per Customer** field only. The per-coupon "Uses per Customer" of generated coupon codes and "Uses per Coupon" keep working as Magento does them.
- Rules without a coupon (applied automatically) are not checked.
- A guest who uses a new email address and a new shipping address is a new guest to the module. Nothing can tell those apart from a real new customer.
- Orders placed before install do not count until you run the backfill command below.
- Orders created in the admin are recorded but not checked, so staff can still give a discount by hand.
- It has no admin grid. The table holds only hashes, so a grid would show nothing you could read. Use the check command instead.
- Nothing is sent to any outside server.

## Settings

Stores > Configuration > M-Connect Media > Guest Coupon Limit. The Guest Limit group can be set per website and store view.

| Setting | Config path | Default |
|---|---|---|
| Enabled | `mconnect_guest_coupon_limit/general/enabled` | `0` |
| Match by Email | `mconnect_guest_coupon_limit/general/match_email` | `1` |
| Treat Email Aliases as One Address | `mconnect_guest_coupon_limit/general/normalize_email` | `1` |
| Match by Shipping Address | `mconnect_guest_coupon_limit/general/match_address` | `0` |
| Check Again at Order Placement | `mconnect_guest_coupon_limit/general/check_at_order` | `1` |
| Message at Order Placement | `mconnect_guest_coupon_limit/general/message` | empty, uses the Magento text |
| Log Refused Coupons | `mconnect_guest_coupon_limit/general/log_blocked` | `1` |
| Record Coupon Use (global) | `mconnect_guest_coupon_limit/recording/enabled` | `1` |
| Keep History For (Days) (global) | `mconnect_guest_coupon_limit/recording/retention_days` | `730` |

With Enabled set to No, guests can use coupons exactly as they can today. Recording stays on by default and writes only to the module's own table, so the history is there on the day you switch the limit on.

## Requirements

| | |
|---|---|
| Magento | Open Source or Adobe Commerce 2.4.4 or later |
| Tested on | 2.4.8 and 2.4.9. The changes in 1.0.1: 2.4.8 only |
| PHP | 7.4 or later (any version your Magento release supports) |
| Modules | `Magento_SalesRule`, `Magento_Quote`, `Magento_Sales`, `Magento_Config`, `Magento_Store`, `Magento_Backend` |

Magento cron must run for the history cleanup.

## Install with Composer

```bash
composer config repositories.magento2-guest-coupon-limit vcs https://github.com/mcsventures/magento2-guest-coupon-limit
composer require mconnect/module-guest-coupon-limit:^1.0
bin/magento module:enable Mconnect_GuestCouponLimit
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

## Install manually

Copy the repository contents to `app/code/Mconnect/GuestCouponLimit`, then run the same `bin/magento` commands as above.

## Check that it works

1. Load your existing orders into the history, then turn the limit on:

```bash
bin/magento mconnect:guest-coupon-limit:backfill --days=365
bin/magento config:set mconnect_guest_coupon_limit/general/enabled 1
bin/magento cache:flush config
```

2. In Marketing > Cart Price Rules, open a rule with Coupon "Specific Coupon" and set **Uses per Customer** to 1.

3. As a guest, place an order with that coupon and the email `test+1@example.com`. Then start a new guest cart, enter the coupon and the email `Test@example.com` at checkout. The coupon is refused, either when the totals refresh at the shipping step or when you press Place Order.

4. Ask the module what it sees for an email:

```bash
bin/magento mconnect:guest-coupon-limit:check test@example.com --coupon=WELCOME10
```

5. Look at the raw rows:

```bash
mysql -e "SELECT usage_id, rule_id, order_id, coupon_code, is_guest, created_at FROM mconnect_guest_coupon_usage ORDER BY usage_id DESC LIMIT 10" your_database
```

Refused coupons are logged in `var/log/guest_coupon_limit.log` with the rule ID, coupon code, the number of orders found and the limit. No email address is written to the log.

## Uninstall

```bash
bin/magento module:disable Mconnect_GuestCouponLimit
composer remove mconnect/module-guest-coupon-limit
bin/magento setup:upgrade
bin/magento cache:flush
```

If the `mconnect_guest_coupon_usage` table is still there afterwards, drop it with `DROP TABLE mconnect_guest_coupon_usage;`.

## Need help with your store?

This module is free under the MIT license and comes without warranty. Report problems in [GitHub issues](https://github.com/mcsventures/magento2-guest-coupon-limit/issues).

M-Connect Media builds and maintains Magento 2 stores and extensions. If your promotions leak money in other ways, or you want someone to review your checkout code, see our [Magento code audit](https://www.mconnectmedia.com/magento-code-audit), our [Magento support services](https://www.mconnectmedia.com/magento-support-services) or [contact us](https://www.mconnectmedia.com/contact).

Need a different rule, such as one coupon per phone number or per household? Our [Magento module development](https://www.mconnectmedia.com/magento-module-development) team can build it.

## More free extensions from M-Connect Media

- Payflow Guard: [GitHub](https://github.com/mcsventures/magento2-payflow-guard), [product page](https://www.mconnectmedia.com/magento-2-payflow-guard.html)
- Spam Registration Blocker: [GitHub](https://github.com/mcsventures/magento2-spam-registration-blocker), [product page](https://www.mconnectmedia.com/magento-2-spam-registration-blocker.html)
- Failed Payment Log: [GitHub](https://github.com/mcsventures/magento2-failed-payment-log), [product page](https://www.mconnectmedia.com/magento-2-failed-payment-log.html)
- Pending Order Cancel: [GitHub](https://github.com/mcsventures/magento2-pending-order-cancel), [product page](https://www.mconnectmedia.com/magento-2-pending-order-cancel.html)
- Guest Cart Guard: [GitHub](https://github.com/mcsventures/magento2-guest-cart-guard), [product page](https://www.mconnectmedia.com/magento-2-guest-cart-guard.html)
- Order Fraud Hold: [GitHub](https://github.com/mcsventures/magento2-order-fraud-hold), [product page](https://www.mconnectmedia.com/magento-2-order-fraud-hold.html)

- Order Comment Author: [GitHub](https://github.com/mcsventures/magento2-order-comment-author) | [Product page](https://www.mconnectmedia.com/magento-2-order-comment-author.html)

- Group Minimum Order: [GitHub](https://github.com/mcsventures/magento2-group-minimum-order) | [Product page](https://www.mconnectmedia.com/magento-2-group-minimum-order.html)

- Salable Qty Fixer: [GitHub](https://github.com/mcsventures/magento2-salable-qty-fixer) | [Product page](https://www.mconnectmedia.com/magento-2-salable-qty-fixer.html)

- Promo Mass Actions: [GitHub](https://github.com/mcsventures/magento2-promo-mass-actions) | [Product page](https://www.mconnectmedia.com/magento-2-promo-mass-actions.html)

All our Magento 2 extensions: [https://www.mconnectmedia.com/magento-2-extensions.html](https://www.mconnectmedia.com/magento-2-extensions.html)

## License

MIT. See [LICENSE](LICENSE).
