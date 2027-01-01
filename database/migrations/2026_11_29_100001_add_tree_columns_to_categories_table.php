<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Two levels: every existing category becomes a top-level one (parent_id null),
// so the flat list everything reads today means exactly what it did. A
// sub-category points at its parent; a parent is never itself a child (enforced
// in Category::saving).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('icon', 40)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('show_on_home')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['icon', 'sort', 'show_on_home']);
        });
    }
};
