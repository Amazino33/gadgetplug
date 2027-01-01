<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Categories belong to a shop.
//
//  - categories.vendor_id: the shop that owns it. NULL = a market category, the
//    shared list the website, affiliate rates and reseller discounts work from.
//  - categories.market_category_id: on a shop's copy, the market category it was
//    copied from, so new products in it land in the right website category.
//  - products.market_category_id: the product's website category, kept apart from
//    its shop category so browsing the website never depends on how a shop names things.
//
// This only adds columns and fills products.market_category_id from today's
// category_id. Moving products onto their shop's own copies is the
// categories:split-per-shop command, run (and checked) separately.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->foreignId('market_category_id')->nullable()->after('parent_id')->constrained('categories')->nullOnDelete();
            $table->index(['vendor_id', 'parent_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('market_category_id')->nullable()->after('category_id')->constrained('categories')->nullOnDelete();
        });

        DB::table('products')->whereNull('market_category_id')->update(['market_category_id' => DB::raw('category_id')]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('market_category_id');
        });

        Schema::table('categories', function (Blueprint $table) {
            // The foreign key first: MySQL keeps an index it still needs.
            $table->dropForeign(['vendor_id']);
            $table->dropIndex(['vendor_id', 'parent_id']);
            $table->dropConstrainedForeignId('market_category_id');
            $table->dropColumn('vendor_id');
        });
    }
};
