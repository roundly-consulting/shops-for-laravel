<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

return new class extends Migration
{
    public function up(): void
    {
        $keyType = KeyType::fromConfig('shops.key_type');

        Schema::create('stock_adjustments', function (Blueprint $table) use ($keyType): void {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('quantity');
            $table->string('reason');
            // A reference names a host model (`shops.key_type`) or the shop's own integer-keyed
            // order (reserve / release). On a uuid/ulid host only a string column holds both.
            if ($keyType === KeyType::BigInt) {
                $table->morphKey('reference', $keyType, nullable: true);
            } else {
                $table->string('reference_type')->nullable();
                $table->string('reference_id')->nullable();
                $table->index(['reference_type', 'reference_id']);
            }
            $table->string('note')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
};
