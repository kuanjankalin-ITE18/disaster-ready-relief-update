<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relief_distributions', function (Blueprint $table) {
            $table->unsignedTinyInteger('purok')->nullable();
            $table->index('distributed_at');
        });
    }

    public function down(): void
    {
        Schema::table('relief_distributions', function (Blueprint $table) {
            $table->dropIndex(['distributed_at']);
            $table->dropColumn('purok');
        });
    }
};
