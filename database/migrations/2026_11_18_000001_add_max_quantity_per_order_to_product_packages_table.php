<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_packages', function (Blueprint $table) {
            $table->unsignedInteger('max_quantity_per_order')
                ->after('quantity_available')
                ->default(999);
        });
    }

    public function down(): void
    {
        Schema::table('product_packages', function (Blueprint $table) {
            $table->dropColumn('max_quantity_per_order');
        });
    }
};