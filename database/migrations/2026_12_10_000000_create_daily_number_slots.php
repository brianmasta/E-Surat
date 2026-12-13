<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('decision_letter_numbers', function (Blueprint $table) {
            $table->unsignedTinyInteger('numbering_month')->default(0);
            $table->dropUnique(['unit_code', 'year', 'sequence']);
            $table->unique(['unit_code', 'year', 'numbering_month', 'sequence'], 'sk_monthly_sequence_unique');
        });

        Schema::create('daily_number_slots', function (Blueprint $table) {
            $table->id();
            $table->string('register', 12);
            $table->string('unit_code', 100);
            $table->date('document_date');
            $table->unsignedTinyInteger('sequence');
            $table->string('number', 100);
            $table->unique(['register', 'unit_code', 'document_date', 'sequence'], 'daily_register_slot_unique');
            $table->unique(['register', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('decision_letter_numbers', function (Blueprint $table) {
            $table->unique(['unit_code', 'year', 'sequence']);
            $table->dropUnique('sk_monthly_sequence_unique');
            $table->dropColumn('numbering_month');
        });
        Schema::dropIfExists('daily_number_slots');
    }
};
