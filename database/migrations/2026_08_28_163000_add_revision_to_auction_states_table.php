<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auction_states', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0)->after('payload');
        });
    }

    public function down(): void
    {
        Schema::table('auction_states', function (Blueprint $table) {
            $table->dropColumn('revision');
        });
    }
};
