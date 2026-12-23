<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('education_pin_purchases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('request_id', 80);
            $table->string('reference', 64)->unique();
            $table->string('service_id', 32);
            $table->string('variation_code', 100);
            $table->string('product_name');
            $table->string('phone', 20);
            $table->string('profile_code', 20)->nullable();
            $table->string('wallet', 8);
            $table->decimal('amount', 28, 8);
            $table->decimal('fee', 28, 8)->default(0);
            $table->decimal('total', 28, 8);
            $table->string('status', 20)->default('pending');
            $table->text('credentials')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('education_pin_purchases');
    }
};
