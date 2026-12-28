<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'condition')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->string('condition', 20)->default('new')->after('status')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'condition')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropIndex(['condition']);
                $table->dropColumn('condition');
            });
        }
    }
};
