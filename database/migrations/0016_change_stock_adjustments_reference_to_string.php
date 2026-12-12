<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

return new class extends Migration
{
    /**
     * Repairs a uuid/ulid install made with 2.0.0 or earlier: its
     * `stock_adjustments.reference_id` was typed by `shops.key_type`, so a reference to the
     * shop's own integer-keyed order (reserve / release) could not be stored. A string column
     * holds both; bigint installs and installs that already have one are left alone.
     */
    public function up(): void
    {
        if (KeyType::fromConfig('shops.key_type') === KeyType::BigInt) {
            return;
        }

        $column = collect(Schema::getColumns('stock_adjustments'))->firstWhere('name', 'reference_id');

        if (! is_array($column) || in_array(strtolower((string) $column['type_name']), ['varchar', 'character varying', 'text'], true)) {
            return;
        }

        Schema::table('stock_adjustments', function (Blueprint $table): void {
            $table->string('reference_id')->nullable()->change();
        });
    }
};
