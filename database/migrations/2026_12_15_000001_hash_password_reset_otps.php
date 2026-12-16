<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        DB::table('otps')->delete();
        Schema::table('otps', function (Blueprint $table) {
            $table->string('code', 255)->change();
        });
    }

    public function down(): void
    {
        DB::table('otps')->delete();
        Schema::table('otps', function (Blueprint $table) {
            $table->string('code', 6)->change();
        });
    }
};
