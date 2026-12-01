<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('author_id');
            $table->string('title')->comment('Shown in lists');
            $table->morphs('subject');
            $table->timestamps();

            $table->foreign('author_id', 'posts_author_fk')->references('id')->on('users')->onDelete('CASCADE');
            $table->index(['title', 'created_at']);
        });

        Schema::create('post_tag', fn (Blueprint $table) => $table->foreignId('post_id')->constrained()->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('post_tag');
        Schema::dropIfExists('posts');
    }
};
