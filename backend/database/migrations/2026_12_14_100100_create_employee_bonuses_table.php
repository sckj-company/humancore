<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_bonuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('bonus_type', 50)->index(); // performance, caminha_juntos, other
            $table->string('name', 255);
            $table->decimal('amount', 14, 2);
            $table->string('reference_month', 7)->nullable(); // YYYY-MM
            $table->date('effective_date')->nullable();
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_taxable')->default(true);
            $table->string('status', 30)->default('active'); // active, paid, cancelled
            $table->text('notes')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'bonus_type', 'status']);
            $table->index(['employee_id', 'reference_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_bonuses');
    }
};
