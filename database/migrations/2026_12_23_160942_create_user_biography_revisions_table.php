<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_biography_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_biography_id')->constrained()->cascadeOnDelete();
            $table->longText('content');
            $table->string('authorship_type', 20);
            $table->string('ai_model')->nullable();
            $table->timestamp('ai_generated_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_biography_revisions');
    }
};
