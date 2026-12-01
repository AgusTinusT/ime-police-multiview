<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_donations', function (Blueprint $table) {
            $table->id();
            $table->string('goal_key', 64)->default('event-top-patrol');
            $table->string('period', 7); // YYYY-MM (BagiBagi leaderboard reset period)
            $table->string('donor_key', 120);
            $table->string('name', 120);
            $table->unsignedBigInteger('amount');
            $table->boolean('is_verified')->default(false);
            $table->boolean('is_anonymous')->default(false);
            $table->string('source', 32)->default('bagibagi');
            $table->timestamp('donated_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['goal_key', 'archived_at'], 'support_donations_goal_archived_idx');
            $table->index(['goal_key', 'period', 'donor_key', 'source'], 'support_donations_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_donations');
    }
};
