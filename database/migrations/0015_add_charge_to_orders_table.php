<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // The charge record: when the gateway took the money and its reference, written
            // before the order moves to Paid, so a retried charge never charges the card twice.
            $table->timestamp('charged_at')->nullable();
            $table->string('payment_reference')->nullable();
        });
    }
};
