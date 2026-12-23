<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('subtitle')->nullable();
            $table->text('lineup')->nullable();
        });
        Schema::create('event_bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('event_id')->index();
            $table->string('request_id', 80);
            $table->string('reference', 64)->unique();
            $table->text('items');
            $table->unsignedInteger('quantity');
            $table->decimal('total', 28, 8);
            $table->string('currency', 12);
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
        });
        Schema::create('event_saves', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('event_id');
            $table->timestamps();
            $table->unique(['user_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_saves');
        Schema::dropIfExists('event_bookings');
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn(['subtitle', 'lineup']));
    }
};
