<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI pipeline (4-01, docs/design/ai-pipeline.md): the budget counters and the
 * usage ledger. Money is in integer micro-units: 1 000 000 = 1 US dollar.
 * Neither table holds chat text, prompts or model output.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per budget and period. Spending is one conditional UPDATE
        // (spent + cost <= limit), so parallel workers cannot pass a limit.
        Schema::create('ai_budget_counters', function (Blueprint $table) {
            $table->id();
            // 'global', 'feature:<name>' or 'user:<id>'.
            $table->string('scope', 80);
            // UTC day '2026-12-12' or month '2026-12'.
            $table->string('period', 10);
            $table->unsignedBigInteger('spent_micros')->default(0);
            $table->unsignedInteger('calls')->default(0);
            // Requests this budget refused in the period.
            $table->unsignedInteger('refusals')->default(0);
            $table->timestamps();

            $table->unique(['scope', 'period']);
            $table->index('period');
        });

        // One row per paid call: who it was for, which feature and model, what it cost.
        Schema::create('ai_usage_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 40);
            // The user the work is for (their daily budget pays). Kept when the user is deleted.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('tier', 20);
            $table->string('model', 80);
            // reserved -> settled | failed | released
            $table->string('status', 12);
            // Taken from the budgets before the call.
            $table->unsignedBigInteger('estimate_micros');
            // What the budgets hold for this call now (the estimate until it is settled).
            $table->unsignedBigInteger('cost_micros');
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('latency_ms')->nullable();
            // The UTC day and month whose counters were charged.
            $table->string('day', 10);
            $table->string('month', 7);
            $table->string('correlation_id', 80)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['day', 'feature']);
            $table->index(['user_id', 'day']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_ledger');
        Schema::dropIfExists('ai_budget_counters');
    }
};
