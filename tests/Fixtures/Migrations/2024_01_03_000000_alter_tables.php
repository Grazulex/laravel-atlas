<?php

declare(strict_types=1);

use App\Models\Invoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Frontend\Models\Customer;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->renameColumn('name', 'full_name');
            $table->dropColumn(['balance']);
            $table->string('locale', 5)->default('en')->after('email');
        });

        Schema::table('posts', function (Blueprint $table): void {
            $table->dropIndex(['title', 'created_at']);
            $table->boolean('published')->default(false)->index();
        });

        Schema::rename('legacy_logs', 'activity_logs');
        Schema::drop('temporary_imports');

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignIdFor(Invoice::class)->constrained();
            $table->foreignIdFor(Customer::class, 'buyer_id')->constrained();
        });

        Schema::create($this->tableName(), function (Blueprint $table): void {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::rename('activity_logs', 'legacy_logs');
    }

    protected function tableName(): string
    {
        return 'dynamic_table';
    }
};
