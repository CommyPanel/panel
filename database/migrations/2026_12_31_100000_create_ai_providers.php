<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('kind', 16);
            // Only for an address of the person's own; the others are fixed in the code.
            $table->string('url', 300)->nullable();
            // Encrypted.
            $table->text('key')->nullable();
            // What the provider said it has, and which of those people may choose.
            $table->json('models');
            $table->json('offered');
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_providers');
    }
};
