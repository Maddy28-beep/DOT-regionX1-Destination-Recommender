<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Temporary links a DOT administrator hands out so a panel can try the food-restrictions demonstration from any device without an
     * account. Only a hash of the secret is used to look a link up; the secret itself is kept encrypted so the administrator can copy the
     * link again. A link grants nothing but the demonstration dietary dataset, and only until it expires or is revoked. Additive.
     */
    public function up(): void
    {
        Schema::create('food_demo_links', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->string('label', 80)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('food_demo_links');
    }
};
