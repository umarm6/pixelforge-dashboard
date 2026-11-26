<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only. A user's balance is SUM(amount_nano). Rows are never updated or deleted.
        Schema::create('credit_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->bigInteger('amount_nano');
            $table->timestamp('created_at');

            $table->index('user_id');
            // At most one hold, one release and one settle per generation: a cost can never be recorded twice.
            $table->unique(['generation_id', 'type']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE credit_ledger_entries
              ADD CONSTRAINT ledger_type_valid
                CHECK (type IN ('purchase', 'hold', 'release', 'settle')),
              ADD CONSTRAINT ledger_sign_matches_type
                CHECK (
                  (type = 'purchase' AND amount_nano > 0) OR
                  (type = 'release' AND amount_nano >= 0) OR
                  (type IN ('hold', 'settle') AND amount_nano <= 0)
                ),
              ADD CONSTRAINT ledger_generation_required
                CHECK ((type = 'purchase') = (generation_id IS NULL))
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_ledger_entries');
    }
};
