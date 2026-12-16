<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Addresses\DataTransferObjects\AddressData;
use RoundlyConsulting\Addresses\Enums\AddressType;
use RoundlyConsulting\Coupons\Models\Coupon;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\Money\Tax\TaxBreakdown;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Shops\Cart\Cart;
use RoundlyConsulting\Shops\Cart\CartItem;
use RoundlyConsulting\Shops\Contracts\ShippingMethod;
use RoundlyConsulting\Shops\Facades\Shops;
use RoundlyConsulting\Shops\Inventory\Enums\StockReason;
use RoundlyConsulting\Shops\Inventory\Events\StockAdjusted;
use RoundlyConsulting\Shops\Inventory\Events\StockRanLow;
use RoundlyConsulting\Shops\Inventory\StockAdjustment;
use RoundlyConsulting\Shops\Orders\DataTransferObjects\Address;
use RoundlyConsulting\Shops\Orders\DataTransferObjects\PlaceOrderData;
use RoundlyConsulting\Shops\Orders\DataTransferObjects\Price;
use RoundlyConsulting\Shops\Orders\DataTransferObjects\PriceLine;
use RoundlyConsulting\Shops\Orders\Enums\PriceType;
use RoundlyConsulting\Shops\Orders\Enums\Status;
use RoundlyConsulting\Shops\Orders\Events\OrderCanceled;
use RoundlyConsulting\Shops\Orders\Events\OrderFulfilled;
use RoundlyConsulting\Shops\Orders\Events\OrderPaid;
use RoundlyConsulting\Shops\Orders\Events\OrderPlaced;
use RoundlyConsulting\Shops\Orders\Events\OrderRefunded;
use RoundlyConsulting\Shops\Orders\Events\OrderStatusChanged;
use RoundlyConsulting\Shops\Orders\Item;
use RoundlyConsulting\Shops\Orders\Order;
use RoundlyConsulting\Shops\Payments\StoreCreditTender;
use RoundlyConsulting\Shops\Products\Category;
use RoundlyConsulting\Shops\Products\Product;
use RoundlyConsulting\Shops\Products\ProductOption;
use RoundlyConsulting\Shops\Products\ProductVariant;
use RoundlyConsulting\Shops\Reviews\DatabaseVerifiedPurchaseResolver;
use RoundlyConsulting\Shops\Shops\Shop;
use RoundlyConsulting\Shops\Shops\TaxRate;
use RoundlyConsulting\Shops\Support\Tax\ConfigTaxResolver;
use RoundlyConsulting\Shops\Support\Tax\DatabaseTaxResolver;
use RoundlyConsulting\Shops\Support\Tax\TaxRateValue;
use RoundlyConsulting\Shops\Tests\Fixtures\Customer;

/*
 * The contract fixtures the Rust twin (shops-for-rust-laravel) copies byte-identical: the tables'
 * SQLite schema, the exact pricing engine (gross/net, discounts spread over the lines, per-line
 * rounding, tax summaries, every currency exponent), and the rows, stock ledger, events, prices,
 * tax resolutions, store credit and error messages of a fixed shop scenario. Rows are named by
 * SKU, order number or slug, never by id (ids differ per engine and per run). Money is pinned as
 * money's `toArray()`. Run with SHOPS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite
 * produce them.
 */

function shopsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('SHOPS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function shopsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function shopsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

/** @return array{minor: string, decimal: string, currency: string}|null */
function shopsContractMoney(?Money $money): ?array
{
    return $money?->toArray();
}

/** @return array<string, mixed> */
function shopsContractPrice(Price $price): array
{
    return [
        'subtotal' => shopsContractMoney($price->getSubtotal()),
        'discount' => shopsContractMoney($price->getDiscountValue()),
        'after_discount' => shopsContractMoney($price->getPriceAfterDiscount()),
        'net' => shopsContractMoney($price->getNetPrice()),
        'tax' => shopsContractMoney($price->getTaxPrice()),
        'shipping' => shopsContractMoney($price->shippingCost()),
        'final' => shopsContractMoney($price->getFinalPrice()),
        'tax_summary' => array_map(static fn (TaxBreakdown $line): array => [
            'rate' => $line->rate->percentage()->basisPoints(),
            'net' => shopsContractMoney($line->net),
            'tax' => shopsContractMoney($line->tax),
            'gross' => shopsContractMoney($line->gross),
        ], $price->taxSummary()->perRate()),
    ];
}

function shopsContractTime(?DateTimeInterface $at): ?string
{
    return $at?->format('Y-m-d H:i:s');
}

/** @return array<string, mixed> */
function shopsContractOrder(Order $order): array
{
    $order = $order->fresh() ?? $order;

    return [
        'number' => $order->number,
        'status' => $order->status->value,
        'currency' => $order->currency->code,
        'price_type' => $order->price_type->value,
        'customer_type' => $order->customer_type,
        'coupon_code' => $order->coupon_code,
        'discount' => shopsContractMoney($order->discount),
        'free_shipping' => $order->free_shipping,
        'shipping_cost' => shopsContractMoney($order->shipping_cost),
        'store_credit_applied' => shopsContractMoney($order->store_credit_applied),
        // The stored JSON, decoded: its keys in stored order (engines differ in escaping).
        'billing_address' => json_decode((string) DB::table('orders')->where('id', $order->id)->value('billing_address'), true),
        'shipping_address' => json_decode((string) DB::table('orders')->where('id', $order->id)->value('shipping_address'), true),
        'note' => $order->note,
        'in_progress_at' => shopsContractTime($order->in_progress_at),
        'paid_at' => shopsContractTime($order->paid_at),
        'fulfilled_at' => shopsContractTime($order->fulfilled_at),
        'canceled_at' => shopsContractTime($order->canceled_at),
        'refunded_at' => shopsContractTime($order->refunded_at),
        'items' => $order->items()->orderBy('id')->get()->map(static fn (Item $item): array => [
            'name' => $item->name,
            'sku' => $item->sku,
            'quantity' => $item->quantity,
            'price' => shopsContractMoney($item->price),
            'tax_class' => $item->tax_class,
            'tax_rate' => $item->tax_rate,
            'tax_label' => $item->tax_label,
            'in_order_shop' => $item->shop_id === $order->shop_id,
        ])->all(),
        'price' => shopsContractPrice($order->price),
        'gateway_amount' => shopsContractMoney($order->gatewayAmount()),
    ];
}

/** @return array<string, array{stock: int, reserved: int, available: int}> */
function shopsContractStock(): array
{
    $stock = [];

    foreach (ProductVariant::query()->orderBy('sku')->get() as $variant) {
        $stock[$variant->sku] = [
            'stock' => $variant->stock,
            'reserved' => $variant->reserved,
            'available' => $variant->availableStock(),
        ];
    }

    return $stock;
}

/** @return list<array<string, mixed>> */
function shopsContractLedger(): array
{
    return StockAdjustment::query()->with('variant')->orderBy('id')->get()->map(static fn (StockAdjustment $row): array => [
        'sku' => $row->variant->sku,
        'quantity' => $row->quantity,
        'reason' => $row->reason->value,
        'reference_type' => $row->reference_type,
        'note' => $row->note,
    ])->all();
}

/** @return array<string, mixed> */
function shopsContractTax(TaxRateValue $value): array
{
    return [
        'basis_points' => $value->basisPoints,
        'tax_class' => $value->taxClass,
        'country' => $value->country,
        'label' => $value->label,
    ];
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('shops.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

afterEach(function (): void {
    Relation::morphMap([], false);
    App::setLocale('en');
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach ([
        'shops', 'products', 'product_categories', 'category_product', 'product_options',
        'product_option_values', 'product_variants', 'product_variant_option_value', 'stock_adjustments',
        'carts', 'cart_items', 'orders', 'order_items', 'tax_rates',
    ] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    shopsContract('schema.sqlite.json', shopsContractJson($tables));
});

it('matches the pricing contract fixture', function (): void {
    $rate = static fn (int $basisPoints, ?string $label = null): TaxRateValue => new TaxRateValue($basisPoints, label: $label);

    // [name, lines (minor, currency, quantity, basis points), price type, discount minor, shipping minor, free shipping]
    $cases = [
        'gross_single_20' => [[[120, 'EUR', 1, 2000]], PriceType::Gross, null, 0, false],
        'net_single_20_shipping' => [[[1000, 'EUR', 1, 2000]], PriceType::Net, null, 500, false],
        'quantity' => [[[199, 'EUR', 2, 2000]], PriceType::Net, null, 0, false],
        'mixed_classes_net' => [[[1000, 'EUR', 1, 2000], [1000, 'EUR', 1, 1000], [1000, 'EUR', 1, 0]], PriceType::Net, null, 0, false],
        'mixed_classes_gross' => [[[1999, 'EUR', 3, 2000], [2499, 'EUR', 1, 1000], [550, 'EUR', 2, 0]], PriceType::Gross, null, 490, false],
        'odd_rate_gross' => [[[999, 'EUR', 1, 850]], PriceType::Gross, null, 0, false],
        'odd_rate_net' => [[[999, 'EUR', 1, 850]], PriceType::Net, null, 0, false],
        'fractional_rates' => [[[1001, 'EUR', 1, 1925], [333, 'EUR', 3, 550], [7, 'EUR', 1, 2100]], PriceType::Gross, null, 0, false],
        'discount_spread_gross' => [[[1000, 'EUR', 1, 2000], [500, 'EUR', 1, 1000], [333, 'EUR', 1, 0]], PriceType::Gross, 250, 0, false],
        'discount_spread_net' => [[[1000, 'EUR', 1, 2000], [500, 'EUR', 1, 1000], [333, 'EUR', 1, 0]], PriceType::Net, 250, 300, false],
        'discount_capped' => [[[300, 'EUR', 1, 2000]], PriceType::Gross, 1000, 0, false],
        'discount_zero' => [[[300, 'EUR', 1, 2000]], PriceType::Gross, 0, 0, false],
        'free_shipping' => [[[1000, 'EUR', 1, 2000]], PriceType::Net, null, 450, true],
        'yen' => [[[1234, 'JPY', 2, 1000], [99, 'JPY', 1, 800]], PriceType::Gross, 111, 0, false],
        'dinar' => [[[12345, 'KWD', 1, 500], [1001, 'KWD', 4, 1500]], PriceType::Net, 2001, 0, false],
        'empty' => [[], PriceType::Gross, null, 0, false],
        'big' => [[['92233720368547758070', 'EUR', 3, 2000]], PriceType::Gross, null, 0, false],
        'rounding_halves' => [[[5, 'EUR', 1, 2500], [15, 'EUR', 1, 2500], [25, 'EUR', 1, 2500]], PriceType::Gross, 3, 0, false],
    ];

    $out = [];

    foreach ($cases as $name => [$lines, $type, $discount, $shipping, $free]) {
        $currency = $lines === [] ? 'USD' : $lines[0][1];
        $price = new Price(
            lines: array_map(static fn (array $line): PriceLine => new PriceLine(
                Money::ofMinor($line[0], $line[1]),
                quantity: $line[2],
                taxRate: $rate($line[3]),
            ), $lines),
            shipping: Money::ofMinor($shipping, $currency),
            priceType: $type,
            taxResolver: new ConfigTaxResolver,
            discount: $discount === null ? null : Money::ofMinor($discount, $currency),
            freeShipping: $free,
            currency: $currency,
        );

        $out[$name] = shopsContractPrice($price);
    }

    // Lines without a snapshotted rate resolve through the config map (standard 20, reduced 10,
    // zero 0, an unknown class at the standard rate).
    $resolved = new Price(
        lines: [
            new PriceLine(Money::ofMinor(1200, 'EUR'), taxClass: 'standard'),
            new PriceLine(Money::ofMinor(1100, 'EUR'), taxClass: 'reduced'),
            new PriceLine(Money::ofMinor(1000, 'EUR'), taxClass: 'zero'),
            new PriceLine(Money::ofMinor(600, 'EUR'), taxClass: 'luxury'),
        ],
        shipping: Money::zero('EUR'),
        priceType: PriceType::Gross,
        taxResolver: new ConfigTaxResolver,
        currency: 'EUR',
    );
    $out['config_classes'] = shopsContractPrice($resolved);

    $out['errors'] = [
        'line_zero_quantity' => shopsContractError(static fn () => new PriceLine(Money::ofMinor(100, 'EUR'), quantity: 0)),
        'line_negative_quantity' => shopsContractError(static fn () => new PriceLine(Money::ofMinor(100, 'EUR'), quantity: -3)),
    ];

    shopsContract('pricing.json', shopsContractJson($out));
});

it('matches the scenario contract fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-15 10:00:00'));

    Relation::morphMap([
        'customer' => Customer::class,
        'order' => Order::class,
        'product' => Product::class,
        'product_variant' => ProductVariant::class,
        'shop' => Shop::class,
    ]);

    config()->set('shops.payment.allow_store_credit', true);
    config()->set('shops.payment.refund_to_store_credit', true);
    config()->set('shops.inventory.low_stock_threshold', 2);

    app()->bind(ShippingMethod::class, static fn (): ShippingMethod => new class implements ShippingMethod
    {
        public function quote(Order $order, Address $destination): Money
        {
            return Money::ofMinor($destination->countryIso === 'DE' ? 490 : 990, $order->currency);
        }

        public function label(): string
        {
            return 'Flat rate';
        }
    });

    $events = [];
    Event::listen(StockAdjusted::class, static function (StockAdjusted $e) use (&$events): void {
        $events[] = ['event' => 'StockAdjusted', 'sku' => $e->variant->sku, 'quantity' => $e->adjustment->quantity, 'reason' => $e->adjustment->reason->value];
    });
    Event::listen(StockRanLow::class, static function (StockRanLow $e) use (&$events): void {
        $events[] = ['event' => 'StockRanLow', 'sku' => $e->variant->sku, 'threshold' => $e->threshold];
    });
    Event::listen(OrderPlaced::class, static function (OrderPlaced $e) use (&$events): void {
        $events[] = ['event' => 'OrderPlaced', 'number' => $e->order->number, 'final' => shopsContractMoney($e->order->price->getFinalPrice())];
    });
    Event::listen(OrderStatusChanged::class, static function (OrderStatusChanged $e) use (&$events): void {
        $events[] = ['event' => 'OrderStatusChanged', 'number' => $e->order->number, 'from' => $e->from->value, 'to' => $e->to->value];
    });
    foreach ([OrderPaid::class, OrderFulfilled::class, OrderCanceled::class, OrderRefunded::class] as $class) {
        Event::listen($class, static function (object $e) use (&$events, $class): void {
            $events[] = ['event' => class_basename($class), 'number' => $e->order->number];
        });
    }

    $out = [];

    // Catalog: translatable names, per-locale slugs (unique per shop), default variants.
    $main = Shop::create(['name' => ['en' => 'Main Store', 'sk' => 'Hlavný obchod']]);
    $outlet = Shop::create(['name' => ['en' => 'Main Store', 'sk' => 'Výpredaj'], 'currency' => 'EUR']);

    $chair = Product::create(['shop_id' => $main->id, 'name' => ['en' => 'Oak Chair', 'sk' => 'Dubová stolička'], 'description' => ['en' => 'Solid oak.']]);
    $chairAgain = Product::create(['shop_id' => $main->id, 'name' => ['en' => 'Oak Chair', 'sk' => 'Dubová stolička']]);
    $outletChair = Product::create(['shop_id' => $outlet->id, 'name' => ['en' => 'Oak Chair']]);
    $shirt = Product::create(['shop_id' => $main->id, 'name' => ['en' => 'T-Shirt', 'sk' => 'Tričko']]);
    $category = Category::create(['shop_id' => $main->id, 'name' => ['en' => 'Chairs', 'sk' => 'Stoličky']]);
    $chair->categories()->attach($category->id);
    $chairAgain->categories()->attach($category->id);

    $small = ProductVariant::create(['product_id' => $shirt->id, 'sku' => 'TS-S', 'name' => 'Small', 'price' => Money::ofMinor(1999, 'EUR'), 'stock' => 10, 'position' => 1]);
    $medium = ProductVariant::create(['product_id' => $shirt->id, 'sku' => 'TS-M', 'price' => Money::ofMinor(2499, 'EUR'), 'tax_class' => 'reduced', 'stock' => 3, 'position' => 2]);
    $sticker = ProductVariant::create(['product_id' => $chair->id, 'sku' => 'STICKER', 'name' => 'Sticker', 'price' => Money::ofMinor(150, 'EUR'), 'track_stock' => false, 'position' => 3]);

    $size = ProductOption::create(['product_id' => $shirt->id, 'name' => 'Size']);
    $s = $size->values()->create(['value' => 'S', 'position' => 1]);
    $m = $size->values()->create(['value' => 'M', 'position' => 2]);
    $small->optionValues()->attach($s->id);
    $medium->optionValues()->attach($m->id);

    $out['catalog'] = [
        'shops' => Shop::query()->orderBy('id')->get()->map(static fn (Shop $shop): array => [
            'name' => $shop->getTranslations('name'),
            'slug' => $shop->getTranslations('slug'),
            'currency' => $shop->currency()->code,
        ])->all(),
        'products' => Product::query()->orderBy('id')->get()->map(static fn (Product $product): array => [
            'shop' => $product->shop?->getTranslation('slug', 'en'),
            'name' => $product->getTranslations('name'),
            'slug' => $product->getTranslations('slug'),
            'description' => $product->getTranslations('description'),
            'name_sk' => $product->getTranslation('name', 'sk'),
            'name_de' => $product->getTranslation('name', 'de'),
            'price' => shopsContractMoney($product->price),
            'default_variant' => $product->defaultVariant?->sku,
            'variants' => $product->variants()->orderBy('id')->pluck('sku')->all(),
            'categories' => $product->categories()->orderBy('product_categories.id')->get()->map(static fn (Category $c): ?string => $c->getTranslation('slug', 'en'))->all(),
        ])->all(),
        'category' => ['name' => $category->getTranslations('name'), 'slug' => $category->getTranslations('slug')],
        'variant_for_s' => $shirt->variantFor([$s->id])?->sku,
        'variant_for_m' => $shirt->variantFor([$m->id, $m->id])?->sku,
        'variant_for_both' => $shirt->variantFor([$s->id, $m->id])?->sku,
        'options' => $shirt->options()->with('values')->get()->map(static fn (ProductOption $o): array => [
            'name' => $o->name,
            'values' => $o->values->pluck('value')->all(),
        ])->all(),
        'in_stock' => ProductVariant::query()->inStock(4)->orderBy('sku')->pluck('sku')->all(),
        'outlet_chair_slug' => $outletChair->getTranslations('slug'),
    ];

    // Tax: per-shop database rates with the config floor behind them.
    TaxRate::create(['shop_id' => $main->id, 'name' => 'Standard VAT', 'tax_class' => 'standard', 'rate' => 2000, 'is_default' => true]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'DE VAT', 'tax_class' => 'standard', 'country' => 'de', 'rate' => 1900]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'DE VAT high', 'tax_class' => 'standard', 'country' => 'DE', 'rate' => 2100, 'priority' => 5]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'AT VAT', 'tax_class' => 'standard', 'country' => 'AT', 'rate' => 2000]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'Reduced', 'tax_class' => 'reduced', 'rate' => 700, 'priority' => 1]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'Reduced low', 'tax_class' => 'reduced', 'rate' => 500]);
    TaxRate::create(['shop_id' => $main->id, 'name' => 'Books FR', 'tax_class' => 'books', 'country' => 'FR', 'rate' => 550, 'is_default' => true]);

    $resolver = app(DatabaseTaxResolver::class);
    $out['tax'] = [
        'standard_de' => shopsContractTax($resolver->rateFor($main, 'standard', 'DE')),
        'standard_de_lower' => shopsContractTax($resolver->rateFor($main, 'standard', ' de ')),
        'standard_fr' => shopsContractTax($resolver->rateFor($main, 'standard', 'FR')),
        'standard_none' => shopsContractTax($resolver->rateFor($main, 'standard')),
        'reduced_de' => shopsContractTax($resolver->rateFor($main, 'reduced', 'DE')),
        'books_de' => shopsContractTax($resolver->rateFor($main, 'books', 'DE')),
        'zero' => shopsContractTax($resolver->rateFor($main, 'zero', 'DE')),
        'unknown_class' => shopsContractTax($resolver->rateFor($main, 'luxury', 'DE')),
        'no_shop' => shopsContractTax($resolver->rateFor(null, 'reduced', 'DE')),
        'outlet' => shopsContractTax($resolver->rateFor($outlet, 'standard', 'DE')),
        'config_reduced' => shopsContractTax((new ConfigTaxResolver)->rateFor($main, 'reduced', 'SK')),
        'stored_countries' => TaxRate::query()->orderBy('id')->pluck('country')->all(),
    ];

    // Buyer: saved addresses, store credit, coupons.
    $ada = Customer::create(['name' => 'Ada']);
    $ada->addAddress(AddressData::make(
        city: 'Berlin', street: '1 Hauptstraße', postalCode: '10115', countryIso: 'DE',
        name: 'Ada Lovelace', type: AddressType::Shipping, isPrimary: true,
        meta: collect(['company' => 'Analytical Engines', 'phone' => '+49 30 1234', 'email' => '']),
    ));
    $ada->modifyCredits(1000, bucket: 'store_credit');
    Coupon::factory()->percentage(1000)->active()->create(['code' => 'SAVE10']);
    Coupon::factory()->freeShipping()->active()->create(['code' => 'SHIPFREE']);

    $book = Shops::addresses()->defaults($ada);
    $out['address_book'] = [
        'billing' => $book->billing?->toArray(),
        'shipping' => $book->shipping?->toArray(),
        'without_copy' => Shops::addresses()->defaults($ada, billingSameAsShipping: false)->billing?->toArray(),
    ];

    // Cart: snapshots, merged lines, prices with and without a coupon.
    $cart = Cart::create(['shop_id' => $main->id, 'currency' => 'EUR', 'token' => 'cart-ada']);
    $cart->owner()->associate($ada)->save();
    Shops::cart($cart)->add($small, 2);
    Shops::cart($cart)->add($medium);
    $merged = Shops::cart($cart)->add($small);
    $line = Shops::cart($cart)->add($sticker, 4);
    Shops::cart($cart)->update($line, 2);

    // A later catalog price never reaches the cart line.
    $small->update(['price' => Money::ofMinor(2999, 'EUR')]);

    $out['cart'] = [
        'guest' => $cart->isGuest(),
        'merged_quantity' => $merged->quantity,
        'lines' => $cart->items()->orderBy('id')->get()->map(static fn (CartItem $item): array => [
            'name' => $item->name,
            'sku' => $item->sku,
            'quantity' => $item->quantity,
            'price' => shopsContractMoney($item->price),
            'tax_class' => $item->tax_class,
        ])->all(),
        'price' => shopsContractPrice($cart->fresh()->price()),
        'price_save10' => shopsContractPrice($cart->fresh()->price('SAVE10')),
        'price_unknown' => shopsContractPrice($cart->fresh()->price('NOPE')),
        'preview_save10' => [
            'discount' => shopsContractMoney(Shops::coupons()->preview('SAVE10', Money::ofMinor(8996, 'EUR'))->discount),
            'free_shipping' => Shops::coupons()->preview('SHIPFREE', Money::ofMinor(8996, 'EUR'))->freeShipping,
            'found' => Shops::coupons()->preview('NOPE', Money::ofMinor(100, 'EUR'))->found,
        ],
    ];

    // Checkout: order snapshot, stock reservation, coupon redemption, shipping quote.
    $data = PlaceOrderData::fromAddressBook($ada, couponCode: 'SAVE10', note: 'Leave at the door');
    $first = Shops::cart($cart)->checkout($data);

    $out['checkout'] = [
        'order' => shopsContractOrder($first),
        'cart_lines_left' => $cart->items()->count(),
        'coupon_usage' => Coupon::query()->where('code', 'SAVE10')->value('usage'),
        'stock' => shopsContractStock(),
        'double_submit' => str_replace((string) $cart->id, '{cart}', shopsContractError(static fn () => Shops::cart($cart)->checkout($data))),
    ];

    // Payment: store credit first, the rest through the gateway; then fulfil and refund.
    $result = Shops::order($first)->charge();
    $out['charge'] = [
        'result' => ['successful' => $result->successful, 'amount' => shopsContractMoney($result->amount), 'reference' => $result->reference, 'message' => $result->message],
        'order' => shopsContractOrder($first),
        'credit_balance' => $ada->creditsBalance(bucket: 'store_credit'),
        'second_charge' => shopsContractError(static fn () => Shops::order($first)->charge()),
        'apply_twice' => shopsContractError(static fn () => app(StoreCreditTender::class)->apply($first->fresh(), $ada)),
    ];

    $this->travel(1)->hours();
    Shops::order($first)->fulfil();
    $out['fulfil'] = ['order' => shopsContractOrder($first), 'stock' => shopsContractStock()];

    $this->travel(1)->hours();
    $first->refund();
    $out['refund'] = [
        'order' => shopsContractOrder($first),
        'stock' => shopsContractStock(),
        'credit_balance' => $ada->creditsBalance(bucket: 'store_credit'),
        'illegal' => shopsContractError(static fn () => Shops::order($first)->transition(Status::Paid)),
    ];

    // A guest order with a free-shipping coupon, canceled: its reservation comes back.
    $guest = Cart::create(['shop_id' => $main->id, 'currency' => 'EUR', 'token' => 'cart-guest', 'coupon_code' => 'SHIPFREE']);
    Shops::cart($guest)->add($medium, 2);
    $address = new Address(name: 'Grace Hopper', street: '7 Rue de la Paix', city: 'Paris', postalCode: '75002', countryIso: 'FR', email: 'grace@example.test');
    $second = Shops::cart($guest)->checkout(new PlaceOrderData(shipping: $address, billing: $address));
    $out['guest'] = ['order' => shopsContractOrder($second), 'stock' => shopsContractStock()];
    $second->markInProgress();
    $second->cancel();
    $out['canceled'] = ['order' => shopsContractOrder($second), 'stock' => shopsContractStock()];

    // A chosen shipping cost and partial store credit, returned when the order is canceled.
    $ada->modifyCredits(500, bucket: 'store_credit');
    $third = Cart::create(['shop_id' => $main->id, 'currency' => 'EUR']);
    $third->owner()->associate($ada)->save();
    Shops::cart($third)->add($sticker, 3);
    $placed = Shops::cart($third)->checkout(new PlaceOrderData(shipping: $address, shippingCost: Money::ofMinor(250, 'EUR')));
    $remaining = app(StoreCreditTender::class)->apply($placed->fresh(), $ada, Money::ofMinor(300, 'EUR'));
    $out['credit_order'] = [
        'order' => shopsContractOrder($placed),
        'remaining' => shopsContractMoney($remaining),
        'credit_balance' => $ada->creditsBalance(bucket: 'store_credit'),
    ];
    $placed->fresh()->cancel();
    $out['credit_order_canceled'] = [
        'order' => shopsContractOrder($placed),
        'credit_balance' => $ada->creditsBalance(bucket: 'store_credit'),
    ];

    // Store credit applied to an order goes back on every refund, store-credit refunds off too.
    config()->set('shops.payment.refund_to_store_credit', false);
    $ada->modifyCredits(400, bucket: 'store_credit');
    $fourth = Cart::create(['shop_id' => $main->id, 'currency' => 'EUR']);
    $fourth->owner()->associate($ada)->save();
    Shops::cart($fourth)->add($sticker, 2);
    $refundable = Shops::cart($fourth)->checkout(new PlaceOrderData(shipping: $address, shippingCost: Money::ofMinor(250, 'EUR')));
    app(StoreCreditTender::class)->apply($refundable->fresh(), $ada, Money::ofMinor(300, 'EUR'));
    $charged = Shops::order($refundable->fresh())->charge();
    $out['credit_order_refunded'] = [
        'charged' => shopsContractMoney($charged->amount),
        'paid_balance' => $ada->creditsBalance(bucket: 'store_credit'),
    ];
    $refundable->fresh()->refund();
    $out['credit_order_refunded'] += [
        'order' => shopsContractOrder($refundable),
        'credit_balance' => $ada->creditsBalance(bucket: 'store_credit'),
        'retry' => shopsContractError(static fn () => $refundable->fresh()->refund()),
        'retried_balance' => $ada->creditsBalance(bucket: 'store_credit'),
    ];
    config()->set('shops.payment.refund_to_store_credit', true);

    // Inventory: deliveries, returns, corrections and the ledger.
    Shops::inventory($small->fresh())->receive(5, note: 'PO-1');
    Shops::inventory($medium->fresh())->returned(1, $first, 'RMA-1');
    Shops::inventory($medium->fresh())->adjust(-2, note: 'Shrinkage');
    $out['inventory'] = [
        'stock' => shopsContractStock(),
        'ledger' => shopsContractLedger(),
        'available' => Shops::inventory($small->fresh())->available(),
        'in_stock_99' => Shops::inventory($small->fresh())->inStock(99),
        'untracked_in_stock' => Shops::inventory($sticker->fresh())->inStock(1000),
    ];

    // Verified purchases: a paid and fulfilled order containing the product.
    $verifier = new DatabaseVerifiedPurchaseResolver;
    $out['verified'] = [
        'shirt' => $verifier->verified($ada, $shirt),
        'outlet_chair' => $verifier->verified($ada, $outletChair),
    ];

    // Error messages.
    $other = Cart::create(['currency' => 'EUR']);
    $otherLine = Shops::cart($other)->add($sticker);
    $usd = ProductVariant::create(['product_id' => $chairAgain->id, 'sku' => 'USD-1', 'price' => Money::ofMinor(100, 'USD')]);
    $out['errors'] = [
        'foreign_line' => str_replace((string) $otherLine->id, '{line}', str_replace((string) $cart->id, '{cart}', shopsContractError(static fn () => Shops::cart($cart)->update($otherLine, 2)))),
        'empty_cart' => str_replace((string) $cart->id, '{cart}', shopsContractError(static fn () => Shops::cart($cart)->checkout())),
        'currency_mismatch' => shopsContractError(static fn () => Shops::cart($cart)->add($usd)),
        'quantity_zero' => shopsContractError(static fn () => Shops::cart($cart)->add($small, 0)),
        'quantity_too_large' => shopsContractError(static fn () => Shops::cart($cart)->add($small, 40000)),
        'quantity_negative_update' => shopsContractError(static fn () => Shops::cart($other)->update($otherLine, -1)),
        'oversell' => shopsContractError(static fn () => Shops::inventory($medium->fresh())->adjust(-50)),
        'zero_delta' => shopsContractError(static fn () => Shops::inventory($medium->fresh())->adjust(0)),
        'wrong_sign' => shopsContractError(static fn () => Shops::inventory($medium->fresh())->receive(-1)),
        'wrong_sign_sold' => shopsContractError(static fn () => Shops::inventory($medium->fresh())->adjust(3, StockReason::Sold)),
        'not_on_order' => shopsContractError(static fn () => Shops::inventory($sticker->fresh())->returned(1, $second)),
        'negative_shipping' => shopsContractError(function () use ($sticker): void {
            $cart = Cart::create(['currency' => 'EUR']);
            Shops::cart($cart)->add($sticker);
            Shops::cart($cart)->checkout(new PlaceOrderData(shippingCost: Money::ofMinor(-50, 'EUR')));
        }),
        'oversell_checkout' => shopsContractError(function () use ($medium): void {
            $cart = Cart::create(['currency' => 'EUR']);
            Shops::cart($cart)->add($medium->fresh(), 30);
            Shops::cart($cart)->checkout();
        }),
    ];

    $out['events'] = $events;
    $out['numbers'] = Order::query()->orderBy('id')->pluck('number')->all();

    shopsContract('scenario.json', shopsContractJson($out));
});
