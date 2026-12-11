<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relief_stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('relief_item_id')->constrained()->cascadeOnDelete();
            $table->date('expires_on');
            $table->unsignedInteger('quantity_remaining');
            $table->timestamps();
            $table->index(['relief_item_id', 'expires_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relief_stock_batches');
    }
};
