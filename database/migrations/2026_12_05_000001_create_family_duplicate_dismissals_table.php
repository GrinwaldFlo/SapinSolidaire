<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Pairs of families marked as "not a duplicate": left out of every later duplicate scan.
        // family_a_id is always the smaller id of the pair (see FamilyDuplicateDismissal::orderedIds).
        Schema::create('family_duplicate_dismissals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('family_a_id')->constrained('families')->cascadeOnDelete();
            $table->foreignUuid('family_b_id')->constrained('families')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['family_a_id', 'family_b_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('family_duplicate_dismissals');
    }
};
