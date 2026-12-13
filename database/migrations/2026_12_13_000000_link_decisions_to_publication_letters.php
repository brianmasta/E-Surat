<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decision_letter_numbers', function (Blueprint $table) {
            $table->foreignId('letter_id')->nullable()->unique()->constrained('letters')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('decision_letter_numbers', function (Blueprint $table) {
            $table->dropForeign(['letter_id']);
            $table->dropUnique(['letter_id']);
            $table->dropColumn('letter_id');
        });
    }
};
