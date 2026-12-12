<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;
use RoundlyConsulting\Shops\Actions\Orders\AddOrderItemAction;
use RoundlyConsulting\Shops\Actions\Orders\ReserveStockAction;
use RoundlyConsulting\Shops\Inventory\StockAdjustment;
use RoundlyConsulting\Shops\Orders\Order;
use RoundlyConsulting\Shops\Products\ProductVariant;
use RoundlyConsulting\Testing\Database\DriverMatrix;

/**
 * The `shops.key_type` seam. Three polymorphic columns point out at host models — an
 * order's `customer`, a cart's `owner`, and a stock adjustment's `reference` — and their id
 * columns must follow the host's key type or a uuid/ulid-keyed customer cannot place an
 * order on a strict engine. All three are nullable morphs; the shipped bigint schema stays
 * byte-identical.
 */
if (! function_exists('morphKtColumn')) {
    /**
     * @return array{type: string, type_name: string, nullable: bool|null}
     */
    function morphKtColumn(string $table, string $column): array
    {
        foreach (Schema::getColumns($table) as $c) {
            if ($c['name'] === $column) {
                return ['type' => $c['type'], 'type_name' => $c['type_name'], 'nullable' => $c['nullable']];
            }
        }

        return ['type' => 'MISSING', 'type_name' => 'MISSING', 'nullable' => null];
    }
}

$pgsqlOnly = fn (): bool => DriverMatrix::driver() !== 'pgsql';

/**
 * Rebuild the three morph tables under the current config. Child tables that FK into them
 * (order_items, cart_items) are dropped first so a strict engine allows the parent drop;
 * the assertions only need the morph parents back.
 */
function rebuildShopsMorphTables(): void
{
    foreach (['order_items', 'cart_items', 'orders', 'carts', 'stock_adjustments'] as $t) {
        Schema::dropIfExists($t);
    }

    (require __DIR__.'/../../database/migrations/0009_create_stock_adjustments_table.php')->up();
    (require __DIR__.'/../../database/migrations/0010_create_carts_table.php')->up();
    (require __DIR__.'/../../database/migrations/0012_create_orders_table.php')->up();
}

/** The full chain of the morph tables and their children, so an order can be placed. */
function rebuildShopsOrderTables(): void
{
    rebuildShopsMorphTables();
    foreach (['0011_create_cart_items_table', '0013_create_order_items_table', '0015_add_charge_to_orders_table'] as $migration) {
        (require __DIR__.'/../../database/migrations/'.$migration.'.php')->up();
    }
}

it('emits byte-identical morph columns on the bigint default', function (): void {
    // All three shop morphs are optional (nullable).
    Schema::dropIfExists('kt_ref');
    Schema::create('kt_ref', function (Blueprint $t): void {
        $t->id();
        $t->nullableMorphs('opt');
    });

    $opt = morphKtColumn('kt_ref', 'opt_id');
    $optType = morphKtColumn('kt_ref', 'opt_type');

    expect(morphKtColumn('orders', 'customer_id'))->toBe($opt)
        ->and(morphKtColumn('orders', 'customer_type'))->toBe($optType)
        ->and(morphKtColumn('carts', 'owner_id'))->toBe($opt)
        ->and(morphKtColumn('carts', 'owner_type'))->toBe($optType)
        ->and(morphKtColumn('stock_adjustments', 'reference_id'))->toBe($opt)
        ->and(morphKtColumn('stock_adjustments', 'reference_type'))->toBe($optType);

    Schema::dropIfExists('kt_ref');
});

it('renders each configured key type as a distinct real column type', function (string $keyType, string $expected, string $reference): void {
    config()->set('shops.key_type', $keyType);

    rebuildShopsMorphTables();

    expect(morphKtColumn('orders', 'customer_id')['type'])->toBe($expected)
        ->and(morphKtColumn('carts', 'owner_id')['type'])->toBe($expected)
        ->and(morphKtColumn('stock_adjustments', 'reference_id')['type'])->toBe($reference)
        ->and(morphKtColumn('orders', 'customer_type')['type'])->toBe('character varying(255)');
})->with([
    // A stock reference names a host model or the shop's own (integer-keyed) order, so on a
    // uuid/ulid host it is a string column that holds both.
    'bigint' => ['bigint', 'bigint', 'bigint'],
    'uuid' => ['uuid', 'uuid', 'character varying(255)'],
    'ulid' => ['ulid', 'character(26)', 'character varying(255)'],
])->skip($pgsqlOnly, 'needs the postgres catalog to tell the key types apart — sqlite affinity hides it');

it('refuses to migrate on an unrecognized key type instead of falling back to bigint', function (): void {
    config()->set('shops.key_type', 'nonsense');

    // A typo in a host's config must stop the migration, never silently build bigint
    // columns for a uuid/ulid-keyed host.
    expect(function (): void {
        rebuildShopsMorphTables();
    })->toThrow(InvalidConfigurationException::class, 'Configuration value [shops.key_type] must be one of [bigint, uuid, ulid] (case-insensitive), [nonsense] given.');
});

it('reserves an order\'s stock on a uuid or ulid host, the reference naming the shop\'s own order', function (string $keyType): void {
    config()->set('shops.key_type', $keyType);
    config()->set('shops.pricing.default_currency', 'EUR');
    rebuildShopsOrderTables();

    $variant = ProductVariant::factory()->withEurPrice('1000')->create(['stock' => 10, 'reserved' => 0]);
    $order = Order::factory()->create();
    app(AddOrderItemAction::class)->execute($order, $variant, 3);

    app(ReserveStockAction::class)->execute($order);

    expect($variant->refresh()->reserved)->toBe(3)
        ->and(StockAdjustment::query()->sole()->reference->is($order))->toBeTrue();
})->with(['uuid', 'ulid'])->skip($pgsqlOnly, 'sqlite affinity stores any key in any column');

/**
 * `stock_adjustments` as 2.0.0 created it: `reference_id` typed by `shops.key_type`, so a
 * uuid/ulid install cannot store a reference to the shop's own integer-keyed order.
 */
function createShopsStockAdjustmentsAsReleased(): void
{
    Schema::dropIfExists('stock_adjustments');
    Schema::create('stock_adjustments', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
        $table->integer('quantity');
        $table->string('reason');
        $table->morphKey('reference', KeyType::fromConfig('shops.key_type'), nullable: true);
        $table->string('note')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
}

function repairShopsStockReference(): void
{
    (require __DIR__.'/../../database/migrations/0016_change_stock_adjustments_reference_to_string.php')->up();
}

it('repairs an existing uuid or ulid install so its order stock references fit', function (string $keyType, string $released): void {
    config()->set('shops.key_type', $keyType);
    config()->set('shops.pricing.default_currency', 'EUR');
    rebuildShopsOrderTables();
    createShopsStockAdjustmentsAsReleased();
    expect(morphKtColumn('stock_adjustments', 'reference_id')['type'])->toBe($released);

    repairShopsStockReference();

    expect(morphKtColumn('stock_adjustments', 'reference_id'))
        ->toMatchArray(['type' => 'character varying(255)', 'nullable' => true])
        ->and(collect(Schema::getIndexes('stock_adjustments'))->pluck('columns')->all())
        ->toContain(['reference_type', 'reference_id']);

    $variant = ProductVariant::factory()->withEurPrice('1000')->create(['stock' => 10, 'reserved' => 0]);
    $order = Order::factory()->create();
    app(AddOrderItemAction::class)->execute($order, $variant, 3);
    app(ReserveStockAction::class)->execute($order);

    expect($variant->refresh()->reserved)->toBe(3)
        ->and(StockAdjustment::query()->sole()->reference->is($order))->toBeTrue();
})->with([
    'uuid' => ['uuid', 'uuid'],
    'ulid' => ['ulid', 'character(26)'],
])->skip($pgsqlOnly, 'needs the postgres catalog to see the released column type');

it('leaves bigint and already-string stock references alone', function (string $keyType, string $type): void {
    config()->set('shops.key_type', $keyType);
    rebuildShopsMorphTables();

    repairShopsStockReference();
    repairShopsStockReference();

    expect(morphKtColumn('stock_adjustments', 'reference_id'))
        ->toMatchArray(['type' => $type, 'nullable' => true]);
})->with([
    'bigint' => ['bigint', 'bigint'],
    'uuid' => ['uuid', 'character varying(255)'],
    'ulid' => ['ulid', 'character varying(255)'],
])->skip($pgsqlOnly, 'needs the postgres catalog to tell the column types apart');
