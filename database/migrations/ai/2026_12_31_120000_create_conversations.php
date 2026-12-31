<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // The person is in another database file, so there is no foreign key.
            $table->unsignedBigInteger('user_id');
            // Encrypted, as is everything people and the assistant wrote.
            $table->text('title');
            $table->timestamps();
            $table->index(['user_id', 'updated_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->text('content');
            // What the assistant looked at for this answer.
            $table->text('looked_at')->nullable();
            $table->string('model', 160)->nullable();
            // The answer ended before it was finished.
            $table->boolean('cut_short')->default(false);
            $table->timestamps();
        });

        // Kept apart from the conversations, so deleting those does not reset the limits.
        Schema::create('token_usage', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7);
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('tokens')->default(0);
            $table->unique(['month', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('token_usage');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
