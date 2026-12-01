<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            // $table->string('commented_out');
            /* $table->string('also_commented_out'); */
            $table->enum('role', ['admin', 'member'])->default('member');
            $table->decimal('balance', 10, 2)->default(0);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('legacy_logs', function (Blueprint $table): void {
            $table->id();
            $table->text('message');
        });

        Schema::create('temporary_imports', function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temporary_imports');
        Schema::dropIfExists('legacy_logs');
        Schema::dropIfExists('users');
    }
};
