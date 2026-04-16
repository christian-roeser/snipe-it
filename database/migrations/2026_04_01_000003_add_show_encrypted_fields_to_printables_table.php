<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('printables', function (Blueprint $table) {
            $table->boolean('show_encrypted_fields')->default(false)->after('content');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('printables', function (Blueprint $table) {
            $table->dropColumn('show_encrypted_fields');
        });
    }
};
