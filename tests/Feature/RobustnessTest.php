<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\Shops\Actions\Orders\ChargeOrderAction;
use RoundlyConsulting\Shops\Cart\Cart;
use RoundlyConsulting\Shops\Contracts\PaymentGateway;
use RoundlyConsulting\Shops\Exceptions\InvalidQuantityException;
use RoundlyConsulting\Shops\Facades\Shops;
use RoundlyConsulting\Shops\Inventory\Events\StockAdjusted;
use RoundlyConsulting\Shops\Inventory\StockAdjustment;
use RoundlyConsulting\Shops\Orders\Enums\Status;
use RoundlyConsulting\Shops\Orders\Events\OrderPlaced;
use RoundlyConsulting\Shops\Orders\Events\OrderRefunded;
use RoundlyConsulting\Shops\Orders\Events\OrderStatusChanged;
use RoundlyConsulting\Shops\Orders\Exceptions\IllegalStatusTransitionException;
use RoundlyConsulting\Shops\Orders\Item;
use RoundlyConsulting\Shops\Orders\NumberGenerators\DefaultNumberGenerator;
use RoundlyConsulting\Shops\Orders\Order;
use RoundlyConsulting\Shops\Payments\PaymentResult;
use RoundlyConsulting\Shops\Payments\StoreCreditTender;
use RoundlyConsulting\Shops\Products\ProductVariant;
use RoundlyConsulting\Shops\Tests\Fixtures\Customer;
use RoundlyConsulting\Testing\Database\DriverMatrix;

/**
 * Hardening from the Rust twin's wave-6a bug hunt: order numbers under MySQL's REPEATABLE READ,
 * lock order, stock bounds, host listeners that fail after the commit, a charge whose settlement
 * fails after the gateway took the money, and store credit for an order that can't be charged.
 */
function robustCart(ProductVariant ...$variants): Cart
{
    $cart = Cart::create(['currency' => 'EUR']);

    foreach ($variants as $variant) {
        Shops::cart($cart)->add($variant);
    }

    return $cart;
}

function robustVariant(int $stock = 10): ProductVariant
{
    return ProductVariant::factory()->withEurPrice('500')->create([
        'track_stock' => true,
        'stock' => $stock,
        'reserved' => 0,
        'tax_class' => 'zero',
    ]);
}

it('skips a number a checkout committed after this one took its snapshot', function (): void {
    $default = DB::getDefaultConnection();
    $outside = DB::connectUsing('robust-outside', config("database.connections.{$default}"), force: true);
    $cart = robustCart(robustVariant());
    $taken = null;

    try {
        $order = DB::transaction(function () use ($outside, $cart, &$taken): Order {
            // MySQL's REPEATABLE READ takes the snapshot at this read.
            Order::query()->count();

            // Another checkout takes the next number and commits.
            $taken = (new DefaultNumberGenerator)->generate(new Order);
            $outside->table('orders')->insert([
                'number' => $taken,
                'status' => 'New',
                'currency' => 'EUR',
                'price_type' => 'gross',
                'free_shipping' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $order = Shops::cart($cart)->checkout();

            expect($order->number)->not->toBe($taken);

            return $order;
        });

        expect(Order::query()->count())->toBe(2)
            ->and($order->exists)->toBeTrue();
    } finally {
        $outside->table('orders')->where('number', $taken)->delete();
        DB::purge('robust-outside');
    }
})->skip(fn (): bool => DriverMatrix::driver() === 'sqlite', 'SQLite allows one writer at a time');

it('locks the variants in key order, before any line references them', function (): void {
    $mug = robustVariant();
    $cup = robustVariant();
    expect($mug->id)->toBeLessThan($cup->id);

    // The cart holds the higher key first.
    $cart = robustCart($cup, $mug);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $order = Shops::cart($cart)->checkout();
    Shops::order($order)->cancel();

    $ledger = StockAdjustment::query()->orderBy('id')->pluck('product_variant_id')->all();

    // Reserve mug, cup; release mug, cup.
    expect($ledger)->toBe([$mug->id, $cup->id, $mug->id, $cup->id]);

    if (DriverMatrix::driver() !== 'sqlite') {
        $firstLock = array_key_first(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'product_variants') && str_contains($sql, 'for update'),
        ));
        $firstLine = array_key_first(array_filter(
            $queries,
            fn (string $sql): bool => str_starts_with($sql, 'insert into') && str_contains($sql, 'order_items'),
        ));

        expect($firstLock)->toBeLessThan($firstLine);
    }
});

it('keeps stock within the 32-bit stock columns', function (): void {
    $mug = robustVariant(2_000_000_000);

    foreach ([3_000_000_000, 200_000_000] as $quantity) {
        expect(fn () => Shops::inventory($mug)->receive($quantity))
            ->toThrow(InvalidQuantityException::class);
    }

    expect(fn () => Shops::inventory($mug)->adjust(-3_000_000_000))
        ->toThrow(InvalidQuantityException::class)
        ->and($mug->refresh()->stock)->toBe(2_000_000_000)
        ->and(StockAdjustment::query()->count())->toBe(0);
});

it('never turns a committed checkout into an error when a host listener fails', function (): void {
    Event::listen(OrderPlaced::class, fn () => throw new RuntimeException('placed listener failed'));
    Event::listen(StockAdjusted::class, fn () => throw new RuntimeException('stock listener failed'));

    $mug = robustVariant(5);
    $cart = robustCart($mug);

    $order = Shops::cart($cart)->checkout();

    expect($order->exists)->toBeTrue()
        ->and($mug->refresh()->reserved)->toBe(1)
        ->and($cart->items()->count())->toBe(0);

    $row = Shops::inventory($mug)->receive(10);

    expect($row->quantity)->toBe(10)
        ->and($mug->refresh()->stock)->toBe(15);
});

it('still refunds, fires the refund event and grants the credit when a status listener fails', function (): void {
    config()->set('shops.payment.refund_to_store_credit', true);
    Event::listen(OrderStatusChanged::class, fn () => throw new RuntimeException('status listener failed'));
    $refunded = [];
    Event::listen(OrderRefunded::class, function (OrderRefunded $event) use (&$refunded): void {
        $refunded[] = $event->order->number;
    });

    $customer = Customer::create(['name' => 'Ada']);
    $order = Order::factory()->paid()->create();
    $order->customer()->associate($customer)->save();
    Item::factory()->for($order)->withEurPrice('700')->state(['quantity' => 1, 'tax_class' => 'zero'])->create();

    Shops::order($order->refresh())->refund();

    expect($order->refresh()->status)->toBe(Status::Refunded)
        ->and($refunded)->toBe([$order->number])
        ->and($customer->creditsBalance(bucket: 'store_credit'))->toBe(700);
});

it('never charges twice when the move to paid fails after the gateway took the money', function (): void {
    $gateway = new class implements PaymentGateway
    {
        public int $charges = 0;

        public function charge(Order $order): PaymentResult
        {
            $this->charges++;

            return PaymentResult::success($order->gatewayAmount(), 'ch_1');
        }

        public function refund(Order $order, Money $amount): PaymentResult
        {
            return PaymentResult::success($amount);
        }
    };
    app()->instance(PaymentGateway::class, $gateway);

    $fail = true;
    Order::updating(function (Order $order) use (&$fail): void {
        if ($order->status === Status::Paid && $fail) {
            $fail = false;

            throw new RuntimeException('the database went away');
        }
    });

    $order = Shops::cart(robustCart(robustVariant()))->checkout();

    expect(fn () => app(ChargeOrderAction::class)->execute(Order::query()->findOrFail($order->id)))
        ->toThrow(RuntimeException::class, 'the database went away')
        ->and($gateway->charges)->toBe(1)
        ->and($order->refresh()->status)->not->toBe(Status::Paid);

    $result = app(ChargeOrderAction::class)->execute(Order::query()->findOrFail($order->id));

    expect($result->successful)->toBeTrue()
        ->and($result->reference)->toBe('ch_1')
        ->and((string) $result->amount)->toBe('5.00 EUR')
        ->and($gateway->charges)->toBe(1)
        ->and($order->refresh()->status)->toBe(Status::Paid)
        ->and($order->payment_reference)->toBe('ch_1')
        ->and($order->charged_at)->not->toBeNull();
});

it('applies store credit only to an order that can still be charged', function (string $state): void {
    $customer = Customer::create(['name' => 'Ada']);
    $customer->modifyCredits(1000, bucket: 'store_credit');
    $order = Order::factory()->{$state}()->create();
    $order->customer()->associate($customer)->save();
    Item::factory()->for($order)->withEurPrice('700')->state(['quantity' => 1, 'tax_class' => 'zero'])->create();

    expect(fn () => app(StoreCreditTender::class)->apply($order->refresh(), $customer))
        ->toThrow(IllegalStatusTransitionException::class)
        ->and($customer->creditsBalance(bucket: 'store_credit'))->toBe(1000);
})->with(['canceled', 'paid', 'fulfilled']);
