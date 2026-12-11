<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The garment types a service makes, picked by the shop: standard ones (top,
// bottom, full_set, outerwear, accessories) or the shop's own, like "Barong".
// A customer ordering the service picks only from this list, and the pick
// decides which body measurements are asked. Null or empty: each order picks
// from the usual list, for work like alterations and for older services.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->json('garment_categories')->nullable()->after('service_leaf_type');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('garment_categories');
        });
    }
};
