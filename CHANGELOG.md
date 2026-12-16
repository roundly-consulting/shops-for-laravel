# Changelog

All notable changes to `shops-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.1.0 - 2026-12-16

### Fixed

- PostgreSQL with `shops.key_type` `uuid`: reserving or releasing an order's stock no longer fails. `stock_adjustments.reference` names a host model or the shop's own integer-keyed order, so on a uuid/ulid host it is a string morph that holds both (new installs). An existing uuid/ulid install publishes the new `0016_change_stock_adjustments_reference_to_string` migration and migrates: it changes `reference_id` to a string column, keeping its rows.
- MySQL: concurrent checkouts no longer fail with a duplicate order number. The number generator also reads the committed orders beside the checkout's transaction, whose REPEATABLE READ snapshot hid them from the retry.
- Checkout, cancel and fulfilment lock their variants in key order before any line references them, so two orders with the same variants in opposite order no longer deadlock.
- A charge is recorded on the order (`charged_at`, `payment_reference`, new migration) before it moves to Paid. When that move fails, the record commits and a retried charge settles the order without charging the gateway again.
- A failing host listener no longer turns a committed checkout, stock move or status change into an error, and no longer stops the events after it. The failure is reported.
- The refund's store credit is granted in the refund's own transaction, so a failing `OrderStatusChanged` listener can no longer skip it.
- `StoreCreditTender::apply()` refuses an order that is not New or InProgress.
- Stock adjustments must fit the 32-bit stock columns, and so must the stock they leave.
- A refund returns the store credit applied to the order to the buyer, also when `shops.payment.refund_to_store_credit` is off. With it on, the refund grants only the rest of the total (the gateway's share) on top, so the buyer gets the total back once. Refunded is terminal and read under the order's row lock, so a retried refund returns nothing twice.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.1.0 - 2026-10-17

### Added

- `ShopModel::shop()` returns the configured tenant class when it extends `Shop`, else `Shop`
  itself (the class the packaged `ShopFactory` builds).

### Fixed

- Factories build the configured model when a host swaps it.

## 1.0.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — addresses `^1.0.1`, attributes `^1.1.0`,
  coupons `^1.1.0`, credits `^1.1.1`, enums `^1.1.0`, media-library `^1.1.2`, money `^1.0.1`,
  package-toolkit `^1.3.0`, reviews `^1.1.0`, sluggable `^1.1.1`; dev: testing `^1.2.1`.
- Maintenance: `composer.json` `homepage` and `support.docs` now point to the documentation site.
- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- An e-commerce foundation for one shop or many: a `Shop` tenant with `CurrentShop` context
  and per-shop tax rates.
- A `Shops` facade (alias `Shops`) over an injectable `ShopsManager`, with scoped handles:
  `Shops::cart($cart)->add/update/remove/clear/price/subtotal/checkout`,
  `Shops::order($order)->transition/cancel/refund/fulfil/charge/quoteShipping`,
  `Shops::inventory($variant)->receive/returned/adjust/available/inStock`,
  `Shops::coupons()->preview`, `Shops::current()` (set/get/id/forget/run) and
  `Shops::addresses()->defaults`. Every host-facing action is public under
  `RoundlyConsulting\Shops\Actions\{Cart,Inventory,Orders}`.
- Receiving stock, customer returns and manual corrections (`Shops::inventory()`), emptying a
  cart (`clear()`) and shipping quotes (`quoteShipping()`) — the actions existed, but nothing
  could reach them.
- `Shops::fake()` returns a `ShopsFake`, a recording `ShopsManager` subtype (so injected managers
  get it too) that still runs every operation. It records calls made through the facade, the
  manager and the model methods (`$cart->add()`, `$order->markPaid()`, `$order->cancel()` …) and
  asserts `assertOrderPlaced()` / `assertNothingPlaced()`, `assertCharged()` /
  `assertNothingCharged()`, `assertTransitioned()` / `assertNothingTransitioned()`,
  `assertStockAdjusted()` / `assertNothingStockAdjusted()` and `assertCartChanged()` (with a
  `CartChange`) / `assertNothingCartChanged()`.
- `ForeignItemException`: a cart handle refuses a line of another cart, and a return is refused
  against an order the variant was never on.
- Products and categories with native per-locale translations and per-shop unique slugs with
  locale-aware route binding (via `sluggable-for-laravel`).
- Product variants with their own SKU, price, tax class and stock, composed from options such
  as size and colour.
- A race-safe inventory ledger (`AdjustStockAction`) with stock reservations for pending
  orders — sales and reservations are decided under the variant's row lock — plus
  `StockAdjusted` and `StockRanLow` (fired once, on crossing the threshold) events.
- A persistent cart for users or guests, and `checkout()` (`PlaceOrderAction`) to turn it into
  an order in one transaction under the cart's row lock, at the prices the cart snapshotted and
  with the shipping quoted for the shipping address (`orders.shipping_cost`). A double-submitted
  checkout, an empty cart or a line whose variant was removed is refused with
  `CheckoutRefusedException`.
- Exact net or gross tax pricing on arbitrary-precision money (`money-for-laravel`); orders keep
  their own currency and snapshot their tax rates and discounts.
- A guarded order state machine (`New`, `InProgress`, `Paid`, `Fulfilled`, `Canceled`,
  `Refunded`) with status events (dispatched after commit) and pluggable order numbers
  (`NumberGenerator`). `charge()` only charges a `New` or `InProgress` order, decided under the
  order's row lock before any store credit or gateway call; a declined charge keeps no store
  credit, and canceling an order returns the credit applied to it.
- Coupons via `coupons-for-laravel` and paying with store credit via `credits-for-laravel`.
- Product and category images via `media-library-for-laravel`, product reviews with
  verified-purchase flags via `reviews-for-laravel`, and filterable spec-sheet attributes via
  `attributes-for-laravel`.
- Order billing and shipping snapshots from a customer's address book (`addresses-for-laravel`).
- `PaymentGateway` and `ShippingMethod` driver contracts for your own payment and shipping
  integrations.

### Changed

- The facade is `Shops` (was `Shop`, which clashed with the `Shop` model) and its root
  `ShopsManager` (was `ShopManager`). The flat `placeOrder()`, `transition()`, `charge()` and
  `discountFor()` are replaced by `cart()->checkout()`, `order()->transition()`,
  `order()->charge()` and `coupons()->preview()`.
- The actions moved to `RoundlyConsulting\Shops\Actions\{Cart,Inventory,Orders}`, and the cart
  actions gained the `Action` suffix (`AddToCartAction`, `UpdateCartItemAction`,
  `RemoveFromCartAction`, `ClearCartAction`). `UpdateCartItemAction` and `RemoveFromCartAction`
  take the cart first. `AddOrderItemAction`, `ReserveStockAction` and `ReleaseStockAction` are
  `@internal`.
- The add-to-cart logic lives in `AddToCartAction`; `Cart::add()` and the `Order` status methods
  (`transitionTo()`, `mark*()`, `cancel()`, `refund()`) go through `ShopsManager`.
- `AddressBook::defaults()` returns an `OrderAddresses` DTO instead of a
  `['shipping' => …, 'billing' => …]` array.
- Adding to a cart locks the cart row, so two concurrent adds of the same variant land on one
  line. Adding, updating or removing a line drops a loaded `items` relation, so the next
  `price()` / `subtotal()` sees the change.

### Fixed

- The manager was a singleton that received its actions (and through them the coupon manager,
  the discount resolver and the payment gateway) at first resolution. A binding or a provider
  fake installed later, such as `Coupons::fake()`, was never seen by checkout. Each call now
  resolves its action from the container.
