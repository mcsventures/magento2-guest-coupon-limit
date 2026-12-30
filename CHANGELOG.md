# Changelog

## 1.0.1 - 2027-01-01
- Fixed: after a refused coupon, a guest who corrected the email or entered another valid coupon still got the "coupon code isn't valid" message on the first Place Order. The order now goes through. The limit is still checked at order placement.

## 1.0.0 - 2026-12-25
- First release.
- Applies the Uses per Customer field of cart price rules to guest checkout. Only rules that need a coupon and have Uses per Customer above 0 are checked.
- Counts earlier orders by email (letter case, `+tag` and Gmail dots ignored by default) and, as an option, by shipping address (street, postcode, country).
- Checks when the coupon is applied (cart, checkout, REST and GraphQL guest carts) and again when the order is placed.
- Canceled orders do not count.
- Records one row per order and coupon rule in `mconnect_guest_coupon_usage` with SHA-256 hashes of the email and address, never the plain values.
- `bin/magento mconnect:guest-coupon-limit:backfill` reads existing orders into that table. `bin/magento mconnect:guest-coupon-limit:check` shows the count for an email.
- Daily cron job deletes rows older than 730 days (configurable).
- Enforcement is off by default. Errors are written to `var/log/guest_coupon_limit.log` and let the coupon or the order through.
