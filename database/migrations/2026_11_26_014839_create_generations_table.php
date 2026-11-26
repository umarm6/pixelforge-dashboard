<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Our own id. Sent to Pixelforge as the Idempotency-Key and as metadata.generation_id,
            // so a webhook can be matched even before we know the Pixelforge id.
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('pixelforge_id')->nullable()->unique();

            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->jsonb('reference_images');

            $table->string('status')->default('queued');

            // Money is always integer nanodollars (1e-9 USD). Never floats.
            $table->bigInteger('estimated_charge_nano');
            $table->bigInteger('max_charge_nano');

            // Filled exactly once, when the generation reaches a final state.
            $table->integer('input_text_tokens')->nullable();
            $table->integer('input_image_tokens')->nullable();
            $table->integer('output_tokens')->nullable();
            $table->integer('reasoning_tokens')->nullable();
            $table->jsonb('rates')->nullable();
            $table->bigInteger('provider_cost_nano')->nullable();
            $table->bigInteger('charge_nano')->nullable();

            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('image_path')->nullable();

            $table->unsignedInteger('submit_attempts')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // Pixelforge's completed_at. /v1/usage buckets cost by this UTC day.
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'updated_at']);
            $table->index('completed_at');
        });

        // Money safety enforced by the database, not just the code.
        DB::statement(<<<'SQL'
            ALTER TABLE generations
              ADD CONSTRAINT generations_status_valid
                CHECK (status IN ('queued', 'processing', 'succeeded', 'failed')),
              ADD CONSTRAINT generations_estimates_non_negative
                CHECK (estimated_charge_nano >= 0 AND max_charge_nano >= estimated_charge_nano),
              ADD CONSTRAINT generations_costs_non_negative
                CHECK (provider_cost_nano >= 0 AND charge_nano >= provider_cost_nano),
              ADD CONSTRAINT generations_costs_only_when_final
                CHECK ((status IN ('succeeded', 'failed')) = (charge_nano IS NOT NULL AND provider_cost_nano IS NOT NULL)),
              ADD CONSTRAINT generations_failed_is_free
                CHECK (status <> 'failed' OR (charge_nano = 0 AND provider_cost_nano = 0)),
              ADD CONSTRAINT generations_succeeded_has_usage
                CHECK (status <> 'succeeded' OR (output_tokens IS NOT NULL AND rates IS NOT NULL AND completed_at IS NOT NULL))
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
