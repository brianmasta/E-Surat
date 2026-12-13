<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\DecisionLetterNumber;
use App\Models\Letter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyNumbering
{
    public const DEFAULT_FORMAT = '{urut}/{kode_klasifikasi}/{kode_unit}/{bulan_romawi}/{tahun}';

    public const MAX_SEQUENCE = 732;

    private static function firstSequence(string $date, array $settings): int
    {
        $day = Carbon::parse($date);
        $sequenceDay = $day->year >= ($settings['annual_from_year'] ?? 0) ? $day->dayOfYear : $day->day;

        return $sequenceDay * 2 - 1;
    }

    public static function settings(): array
    {
        return AppSetting::getValue('daily_numbering', [
            'starts_on' => null,
            'letter' => self::DEFAULT_FORMAT,
            'sk' => self::DEFAULT_FORMAT,
        ]);
    }

    public static function today(): string
    {
        return now(config('app.numbering_timezone'))->toDateString();
    }

    public static function applies(mixed $date): bool
    {
        $start = self::settings()['starts_on'];

        if (! $start || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return false;
        }

        return checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            && $date >= $start;
    }

    public static function validateFormat(string $format, string $field): void
    {
        $tokens = ['urut', 'kode_klasifikasi', 'kode_unit', 'bulan', 'bulan_romawi', 'tahun'];
        preg_match_all('/\{([^{}]+)\}/', $format, $matches);
        $literal = preg_replace('/\{[^{}]+\}/', '', $format);

        if (array_diff($matches[1], $tokens) || array_diff(['urut', 'kode_unit', 'tahun'], $matches[1])
            || ! array_intersect(['bulan', 'bulan_romawi'], $matches[1])
            || preg_match('/[{}\x00-\x1f]/', $literal)) {
            throw ValidationException::withMessages([
                $field => 'Gunakan komponen urut, kode_unit, tahun, dan bulan atau bulan_romawi.',
            ]);
        }
    }

    public static function format(string $format, string $date, string $unit, string $classification, int $sequence): string
    {
        $day = Carbon::parse($date);
        $roman = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        return strtr($format, [
            '{urut}' => sprintf('%03d', $sequence),
            '{kode_klasifikasi}' => $classification,
            '{kode_unit}' => $unit,
            '{bulan}' => $day->format('m'),
            '{bulan_romawi}' => $roman[$day->month],
            '{tahun}' => $day->format('Y'),
        ]);
    }

    public static function slots(string $register, string $date, string $unit, ?string $classification = null): array
    {
        $settings = self::settings();
        $first = self::firstSequence($date, $settings);
        $classification = $classification ?: ($register === 'sk' ? 'SK' : LetterNumbering::settings($unit)['prefix']);
        $used = DB::table('daily_number_slots')->where([
            'register' => $register, 'unit_code' => $unit, 'document_date' => $date,
        ])->pluck('number', 'sequence');
        $model = $register === 'sk' ? DecisionLetterNumber::class : Letter::class;

        return array_map(function (int $sequence) use ($used, $model, $settings, $register, $date, $unit, $classification) {
            $number = $used[$sequence] ?? self::format($settings[$register], $date, $unit, $classification, $sequence);
            $occupied = isset($used[$sequence]) || $model::where('number', $number)->exists()
                || DB::table('daily_number_slots')->where(['register' => $register, 'number' => $number])->exists();

            return [
                'sequence' => $sequence,
                'number' => $number,
                'status' => $occupied ? 'Terpakai' : ($date < self::today() ? 'Terlewati' : 'Tersedia'),
            ];
        }, [$first, $first + 1]);
    }

    public static function allocate(string $register, string $date, string $unit, ?string $classification, ?int $sequence, string $field, callable $save, ?string $customNumber = null): mixed
    {
        // The unique slot index is the final arbiter when two requests race.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return DB::transaction(function () use ($register, $date, $unit, $classification, $sequence, $field, $save, $customNumber) {
                    $slot = collect(self::slots($register, $date, $unit, $classification))
                        ->first(fn ($slot) => $slot['status'] === 'Tersedia' && ($sequence === null || $slot['sequence'] === $sequence));

                    if (! $slot) {
                        throw ValidationException::withMessages([
                            $field => $date < self::today()
                                ? 'Tanggal ini sudah lewat dan slotnya telah dilewati.'
                                : ($sequence ? 'Pilih slot yang masih tersedia pada tanggal ini.' : 'Jatah nomor pada tanggal ini sudah habis.'),
                        ]);
                    }

                    $slot['number'] = $customNumber ?? $slot['number'];
                    if (mb_strlen($slot['number']) > 100) {
                        throw ValidationException::withMessages([$field => 'Nomor yang dihasilkan melebihi 100 karakter.']);
                    }

                    DB::table('daily_number_slots')->insert([
                        'register' => $register, 'unit_code' => $unit, 'document_date' => $date,
                        'sequence' => $slot['sequence'], 'number' => $slot['number'],
                    ]);

                    return $save($slot);
                }, 3);
            } catch (UniqueConstraintViolationException) {
                // Reload availability after the competing transaction commits.
            }
        }

        throw ValidationException::withMessages([$field => 'Nomor bentrok dengan arsip atau baru dipakai. Muat ulang dan coba lagi.']);
    }

    public static function calendarSlots(string $register, array $dates, array $units): array
    {
        if (! $dates || ! $units) {
            return [];
        }

        $settings = self::settings();
        $format = $settings[$register];
        $today = self::today();
        $model = $register === 'sk' ? DecisionLetterNumber::class : Letter::class;
        $issued = DB::table('daily_number_slots')->where('register', $register)
            ->whereBetween('document_date', [min($dates), max($dates)])
            ->whereIn('unit_code', $units)
            ->get(['document_date', 'unit_code', 'sequence', 'number'])
            ->keyBy(fn ($slot) => $slot->document_date.'|'.$slot->unit_code.'|'.$slot->sequence);
        $prefixes = array_map(fn ($unit) => $register === 'sk' ? 'SK' : LetterNumbering::settings($unit)['prefix'], $units);
        $calendar = [];
        $candidates = [];

        foreach ($dates as $date) {
            $first = self::firstSequence($date, $settings);
            foreach ($units as $index => $unit) {
                foreach ([$first, $first + 1] as $sequence) {
                    $slot = $issued->get($date.'|'.$unit.'|'.$sequence);
                    $number = $slot->number ?? self::format($format, $date, $unit, $prefixes[$index], $sequence);
                    $status = $slot ? 'Terpakai' : ($date < $today ? 'Terlewati' : 'Tersedia');
                    $calendar[$date][] = compact('number', 'sequence', 'unit', 'status');
                    if (! $slot) {
                        $candidates[] = $number;
                    }
                }
            }
        }

        $taken = [];
        foreach (array_chunk(array_unique($candidates), 500) as $numbers) {
            $stored = $model::whereIn('number', $numbers)->pluck('number')
                ->concat(DB::table('daily_number_slots')->where('register', $register)->whereIn('number', $numbers)->pluck('number'));
            foreach ($stored as $number) {
                $taken[mb_strtolower($number)] = true;
            }
        }

        foreach ($calendar as $date => $slots) {
            $calendar[$date] = collect($slots)->map(function (array $slot) use ($taken) {
                if (isset($taken[mb_strtolower($slot['number'])])) {
                    $slot['status'] = 'Terpakai';
                }

                return $slot;
            })->sortBy('number', SORT_NATURAL)->values();
        }

        return $calendar;
    }

    public static function issued(string $register, string $number): bool
    {
        return DB::table('daily_number_slots')->where(['register' => $register, 'number' => $number])->exists();
    }
}
