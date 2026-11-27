<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('seafood_lists', function (Blueprint $table) {
            $table->longText('cara_memasak')->nullable()->after('bahan_utama');
        });
    }

    public function down(): void
    {
        Schema::table('seafood_lists', function (Blueprint $table) {
            $table->dropColumn('cara_memasak');
        });
    }
};