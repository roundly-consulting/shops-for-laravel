<?php

declare(strict_types=1);

namespace RoundlyConsulting\Shops\Payments\Listeners;

use Illuminate\Support\Facades\Log;
use RoundlyConsulting\Credits\Interfaces\Creditable;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Support\Config;
use RoundlyConsulting\Shops\Orders\Events\OrderRefunded;
use RoundlyConsulting\Shops\Orders\Order;
use RoundlyConsulting\Shops\Support\ShopsConfig;

/**
 * When store-credit refunds are enabled (`shops.payment.refund_to_store_credit`),
 * grants the refunded order's total back to the buyer's store-credit bucket
 * instead of (or in addition to) a gateway refund. The refund transition has already returned
 * the store credit applied to the order (on every refund, the setting on or off) and passes
 * that amount as `$returned`: only the rest of the total is granted, so the buyer gets the
 * total back once, never the credit share twice. No-op when the order has no
 * creditable customer. A bucket that is not denominated in the order's currency is
 * skipped with a warning rather than thrown: the refund goes through without it.
 *
 * The refund transition runs {@see self::grant()} inside its own transaction, so the credit
 * commits with the refund or not at all and a failure leaves the order refundable again. It is
 * no longer registered as an `OrderRefunded` listener: a failing host listener ahead of it would
 * have skipped the grant for good. `handle()` stays for a host that wires it itself.
 */
final class GrantStoreCreditOnRefund
{
    public function handle(OrderRefunded $event): void
    {
        $this->grant($event->order);
    }

    /**
     * @param  Money|null  $returned  store credit already returned from the order; granted less.
     */
    public function grant(Order $order, ?Money $returned = null): void
    {
        if (! Config::boolean('shops.payment.refund_to_store_credit')) {
            return;
        }

        $customer = $order->customer;

        if (! $customer instanceof Creditable) {
            return;
        }

        $final = $order->price->getFinalPrice();

        if ($returned instanceof Money && $returned->currency()->equals($final->currency())) {
            $final = $final->subtract($returned);
        }

        if (! $final->isPositive()) {
            return;
        }

        $bucket = ShopsConfig::storeCreditBucket();
        $currency = $customer->creditsCurrency($bucket);

        if ($currency === null || ! $currency->equals($final->currency())) {
            Log::warning('Store-credit refund skipped: the bucket is not denominated in the order currency.', [
                'order' => $order->number,
                'bucket' => $bucket,
                'bucket_currency' => $currency?->code,
                'order_currency' => $final->currency()->code,
            ]);

            return;
        }

        $customer->modifyCreditsMoney(
            $final,
            description: "Store credit refund for order {$order->number}",
            bucket: $bucket,
        );
    }
}
