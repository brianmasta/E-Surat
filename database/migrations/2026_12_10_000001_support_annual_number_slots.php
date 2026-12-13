<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_number_slots', function (Blueprint $table) {
            $table->unsignedSmallInteger('sequence')->change();
        });

        $latestDate = DB::table('daily_number_slots')->max('document_date');
        $setting = DB::table('app_settings')->where('key', 'daily_numbering')->first();

        if ($latestDate && $setting) {
            $value = json_decode($setting->value, true, flags: JSON_THROW_ON_ERROR);
            $value['annual_from_year'] ??= (int) substr($latestDate, 0, 4) + 1;
            DB::table('app_settings')->where('id', $setting->id)
                ->update(['value' => json_encode($value, JSON_THROW_ON_ERROR)]);
        }
    }

    public function down(): void
    {
        if (DB::table('daily_number_slots')->where('sequence', '>', 255)->exists()) {
            throw new \RuntimeException('Nomor urut tahunan yang sudah tercatat melebihi kapasitas kolom lama.');
        }

        Schema::table('daily_number_slots', function (Blueprint $table) {
            $table->unsignedTinyInteger('sequence')->change();
        });
    }
};
