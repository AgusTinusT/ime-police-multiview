<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timestamp_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('video_id', 16)->index();
            $table->string('video_title', 255)->nullable();
            $table->string('officer_name', 120)->nullable();
            $table->unsignedInteger('timestamp_seconds');
            $table->string('note', 255);
            $table->timestamps();

            $table->index(['user_id', 'video_id', 'timestamp_seconds'], 'ts_notes_user_video_sec_idx');
            $table->index(['user_id', 'created_at'], 'ts_notes_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timestamp_notes');
    }
};
