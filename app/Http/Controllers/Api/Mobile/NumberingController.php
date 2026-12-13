<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Support\LetterNumbering;
use App\Support\DailyNumbering;
use Illuminate\Http\Request;

class NumberingController extends Controller
{
    public function show(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $unit = $request->query('unit_code');
        $unit = LetterNumbering::normalizeUnitCode(is_string($unit) ? $unit : null);
        $date = $request->query('letter_date', DailyNumbering::today());
        $monitor = LetterNumbering::monitor($unit, $request->integer('year') ?: null, $request->integer('check_sequence') ?: null);

        if (DailyNumbering::applies($date)) {
            $slots = DailyNumbering::slots('letter', $date, $unit);
            $next = collect($slots)->firstWhere('status', 'Tersedia');
            $monitor['slots'] = $slots;
            $monitor['next_sequence'] = $next['sequence'] ?? null;
            $monitor['next_outgoing_number'] = $next['number'] ?? null;
        }

        return response()->json([
            'numbering' => $monitor,
        ]);
    }
}
