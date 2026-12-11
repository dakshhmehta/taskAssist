<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The remark given when a domain or hosting is archived, so the reason
     * survives with the record instead of only in the activity log.
     */
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->string('ignored_remark', 500)->nullable();
        });

        Schema::table('hostings', function (Blueprint $table) {
            $table->string('ignored_remark', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('ignored_remark');
        });

        Schema::table('hostings', function (Blueprint $table) {
            $table->dropColumn('ignored_remark');
        });
    }
};
