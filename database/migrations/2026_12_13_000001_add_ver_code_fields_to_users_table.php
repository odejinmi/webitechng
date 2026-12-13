<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'ver_code')) {
                $table->string('ver_code', 40)->nullable();
            }
            if (!Schema::hasColumn('users', 'ver_code_send_at')) {
                $table->timestamp('ver_code_send_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'ev')) {
                $table->tinyInteger('ev')->default(1);
            }
            if (!Schema::hasColumn('users', 'sv')) {
                $table->tinyInteger('sv')->default(1);
            }
            if (!Schema::hasColumn('users', 'tv')) {
                $table->tinyInteger('tv')->default(1);
            }
            if (!Schema::hasColumn('users', 'ts')) {
                $table->tinyInteger('ts')->default(0);
            }
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'ver_code_send_at')) {
                $table->dropColumn('ver_code_send_at');
            }
            if (Schema::hasColumn('users', 'ver_code')) {
                $table->dropColumn('ver_code');
            }
            if (Schema::hasColumn('users', 'ev')) {
                $table->dropColumn('ev');
            }
            if (Schema::hasColumn('users', 'sv')) {
                $table->dropColumn('sv');
            }
            if (Schema::hasColumn('users', 'tv')) {
                $table->dropColumn('tv');
            }
            if (Schema::hasColumn('users', 'ts')) {
                $table->dropColumn('ts');
            }
        });
    }
};
