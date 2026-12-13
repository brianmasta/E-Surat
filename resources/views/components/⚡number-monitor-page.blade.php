<?php

use App\Models\AppSetting;
use App\Models\DecisionLetterNumber;
use App\Models\Letter;
use App\Support\LetterNumbering;
use App\Support\DailyNumbering;
use App\Support\TaskInbox;
use Illuminate\Support\Carbon;
use App\Livewire\Concerns\WorkspacePanel;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WorkspacePanel;
    use WithPagination;

    protected function workspacePage(): string
    {
        return 'monitoring';
    }

    public string $unitCode = 'Semua';

    public int $year;

    public string $register = 'letter';

    public string $checkSequence = '';

    public function mount(): void
    {
        if (request('register') === 'sk' && auth()->user()?->isAdmin()) {
            $this->register = 'sk';
        }
        $this->year = (int) substr(DailyNumbering::today(), 0, 4);
    }

    public function units(): array
    {
        return AppSetting::letterUnits();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['unitCode', 'year', 'register'], true)) {
            $this->resetPage('monitorCalendarPage');
            $this->resetPage('monitorHistoryPage');
        }
    }

    public function letterHistory()
    {
        return Letter::query()
            ->visibleTo(auth()->user())
            ->where('type', 'Keluar')->officialNumbers()
            ->whereYear('letter_date', $this->year)
            ->when($this->unitCode !== 'Semua', fn ($query) => $query->where('unit_code', $this->unitCode))
            ->orderBy('letter_date')
            ->orderBy('number')
            ->paginate(25, ['id', 'letter_date', 'number'], 'monitorHistoryPage');
    }

    public function calendarDays(array $units, bool $isSk, Carbon $start): array
    {
        if ($this->year < 1900 || $this->year > 2100) {
            return [];
        }

        $end = $start->copy()->endOfMonth();
        $rollout = DailyNumbering::settings()['starts_on'];
        $unitCodes = array_column($units, 'code');
        if ($this->unitCode !== 'Semua') {
            $unitCodes = array_values(array_intersect($unitCodes, [$this->unitCode]));
        }

        $dateColumn = $isSk ? 'decision_date' : 'letter_date';
        $query = $isSk ? DecisionLetterNumber::query() : Letter::query()->visibleTo(auth()->user())->where('type', 'Keluar')->officialNumbers();
        $recorded = $query
            ->whereBetween($dateColumn, [$start->toDateString(), $end->toDateString()])
            ->when($this->unitCode !== 'Semua', fn ($query) => $query->where('unit_code', $this->unitCode))
            ->orderBy('number')
            ->get([$dateColumn, 'number'])
            ->groupBy(fn ($record) => $record->{$dateColumn}->toDateString());
        $dates = iterator_to_array($start->daysUntil($end)->map(fn ($day) => $day->toDateString()), false);
        $slotDates = $rollout ? array_values(array_filter($dates, fn ($date) => $date >= $rollout)) : [];
        $calendar = DailyNumbering::calendarSlots($isSk ? 'sk' : 'letter', $slotDates, $unitCodes);

        $days = [];
        foreach ($dates as $date) {
            $slots = $calendar[$date] ?? collect();
            $days[$date] = $slots->concat($recorded->get($date, collect())
                ->reject(fn ($record) => $slots->contains('number', $record->number))
                ->map(fn ($record) => ['number' => $record->number, 'status' => 'Terpakai']))
                ->sortBy('number', SORT_NATURAL)->values();
        }

        return $days;
    }

    public function monitor(): array
    {
        return LetterNumbering::monitor(
            $this->unitCode,
            $this->year,
            $this->checkSequence !== '' ? (int) $this->checkSequence : null,
        );
    }

    public function monitorRows(): array
    {
        return collect($this->units())
            ->filter(fn (array $unit) => $this->unitCode === 'Semua' || $unit['code'] === $this->unitCode)
            ->map(fn (array $unit) => [
                'unit_name' => $unit['name'],
                ...LetterNumbering::monitor($unit['code'], $this->year, $this->checkSequence !== '' ? (int) $this->checkSequence : null),
            ])->values()->all();
    }

    public function formatDate(?string $date): string
    {
        return $date ? Carbon::parse($date)->translatedFormat('j-M-y') : '-';
    }

    public function formatSequence(int|string|null $sequence): string
    {
        return str_pad((string) ($sequence ?: 0), 3, '0', STR_PAD_LEFT);
    }
};
?>

<div class="{{ $embedded ? 'workspace-panel' : 'app-shell min-h-screen lg:grid lg:grid-cols-[280px_minmax(0,1fr)]' }}">
    @php
        $currentUser = auth()->user();
        $agencyProfile = AppSetting::agency();
        $taskCount = TaskInbox::countFor($currentUser);
        $units = $this->units();
        $dailyView = DailyNumbering::applies(sprintf('%04d-12-31', $year));
        $isSk = $register === 'sk' && $currentUser?->isAdmin();
        $monitorRows = $dailyView ? [] : $this->monitorRows();
        $createUnit = $unitCode === 'Semua' ? AppSetting::defaultLetterUnitCode() : $unitCode;
    @endphp

    @unless ($embedded)
    <aside class="bg-slate-900 px-5 py-5 text-slate-100 lg:sticky lg:top-0 lg:z-10 lg:h-screen lg:overflow-y-auto">
        <div class="flex items-center gap-3">
            <x-app-logo class="h-11 w-11" />
            <div>
                <div class="font-semibold">{{ $agencyProfile['app_name'] }}</div>
                <div class="text-sm text-slate-400">{{ $agencyProfile['name'] }}</div>
            </div>
        </div>

        <nav class="mt-8 grid gap-2">
            <a data-page-link href="{{ route('dashboard') }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="dashboard" class="h-4 w-4" />Dasbor</a>
            <a data-page-link href="{{ route('dashboard', ['view' => 'tugas']) }}" class="flex items-center justify-between rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5">
                <span class="inline-flex items-center gap-2"><x-icon name="task" class="h-4 w-4" />Tugas Saya</span>
                @if ($taskCount > 0)
                    <span class="rounded-full bg-rose-500 px-2 py-0.5 text-xs font-bold text-white">{{ $taskCount }}</span>
                @endif
            </a>
            <a data-page-link href="{{ route('dashboard', ['view' => 'monitoring']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-3 py-2 text-sm font-semibold text-white"><x-icon name="list-numbered" class="h-4 w-4" />Monitoring Nomor</a>
            @if ($currentUser?->isAdmin() || $currentUser?->isLeader() || $currentUser?->isPersonalSecretary())
                <a data-page-link href="{{ route('dashboard', ['view' => 'disposisi']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="send" class="h-4 w-4" />Halaman Pimpinan</a>
            @endif
            @if ($currentUser?->isAdmin() || $currentUser?->isDepartmentHead())
                <a data-page-link href="{{ route('dashboard', ['view' => 'tindak-lanjut']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="users" class="h-4 w-4" />Halaman Kepala Bagian</a>
            @endif
            @if ($currentUser?->isAdmin())
                <a data-page-link href="{{ route('dashboard', ['view' => 'sk']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="gavel" class="h-4 w-4" />Penomoran SK</a>
                <a data-page-link href="{{ route('dashboard', ['view' => 'pengaturan']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="settings" class="h-4 w-4" />Setting</a>
            @endif
        </nav>

        <div class="mt-10 hidden border-t border-white/10 pt-5 lg:block">
            <div class="text-sm font-semibold">{{ $currentUser->name }}</div>
            <div class="text-xs text-slate-400">{{ $currentUser->role }}</div>
        </div>
    </aside>
    @endunless

    <section class="panel-main {{ $embedded ? 'workspace-panel-main' : 'min-w-0 px-4 py-6 sm:px-6 lg:px-8' }}">
        @unless ($embedded)
        <header class="sticky top-0 z-10 -mx-4 flex flex-col gap-4 border-b border-slate-200 bg-slate-100/95 px-4 py-4 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8 xl:flex-row xl:items-start xl:justify-between">
            <div>
                <p class="text-xs font-bold uppercase text-teal-700">Monitoring</p>
                <h1 class="mt-1 text-3xl font-bold tracking-normal text-slate-950">Monitoring Nomor Surat</h1>
                <p class="mt-2 max-w-2xl text-sm text-slate-600">Pantau nomor surat keluar yang sudah terpakai, nomor kosong, dan rekomendasi nomor yang bisa dipakai.</p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row">
                <a data-page-link href="{{ route('dashboard', ['create' => 'Keluar', 'unit' => $createUnit]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-teal-700 px-4 text-sm font-bold text-white shadow-sm hover:bg-teal-800">
                    <x-icon name="outbox" class="mr-2 h-4 w-4" />
                    Buat Surat Keluar
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-200 bg-white px-4 text-sm font-bold text-slate-800 shadow-sm hover:border-rose-500"><span class="button-label"><x-icon name="logout" class="mr-2 h-4 w-4" />
                        Logout</span><span class="button-progress" style="display: none;"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                </form>
            </div>
        </header>
        @endunless

            <section id="monitor-calendar" class="mt-6 space-y-4 rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="text-lg font-bold">Kalender Nomor Surat</h2>
                @php
                    $month = min(max(1, $this->getPage('monitorCalendarPage')), 12);
                    $start = Carbon::create(max(1900, min(2100, $year)), $month, 1);
                    $days = $this->calendarDays($units, $isSk, $start);
                @endphp
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label class="grid gap-1 text-sm font-semibold">Register
                        <select wire:model.live="register" class="form-select">
                            <option value="letter">Surat Keluar</option>
                            @if ($currentUser?->isAdmin()) <option value="sk">SK</option> @endif
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Unit
                        <select wire:model.live="unitCode" class="form-select">
                            <option value="Semua">Semua unit</option>
                            @foreach ($units as $unit)
                                <option value="{{ $unit['code'] }}">{{ $unit['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Tahun
                        <input type="number" min="1900" max="2100" wire:model.change="year" class="form-control">
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Bulan
                        <select wire:change="setPage($event.target.value, 'monitorCalendarPage')" class="form-select">
                            @foreach (range(1, 12) as $optionMonth)
                                <option value="{{ $optionMonth }}" @selected($optionMonth === $month)>{{ $start->copy()->month($optionMonth)->translatedFormat('F') }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                    <div class="overflow-x-auto rounded-lg border border-slate-200">
                        <table class="table table-hover w-full text-left text-sm">
                            <caption class="sr-only">Jatah nomor {{ $start->translatedFormat('F Y') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col" class="px-3 py-3">No</th>
                                    <th scope="col" class="px-3 py-3">Tanggal</th>
                                    <th scope="col" class="px-3 py-3">Nomor</th>
                                    <th scope="col" class="px-3 py-3">Status</th>
                                </tr>
                            </thead>
                            @forelse ($days as $date => $daySlots)
                                @php($dayNumber = $start->dayOfYear + $loop->index)
                                <tbody wire:key="monitor-slots-{{ $register }}-{{ $date }}">
                                @forelse ($daySlots as $slot)
                                    <tr wire:key="monitor-slot-{{ $register }}-{{ $date }}-{{ $slot['number'] }}">
                                        @if ($loop->first)
                                            <td rowspan="{{ $daySlots->count() }}" class="px-3 py-3 align-middle">{{ $dayNumber }}</td>
                                            <th scope="rowgroup" rowspan="{{ $daySlots->count() }}" class="px-3 py-3 align-middle">{{ $this->formatDate($date) }}</th>
                                        @endif
                                        <th scope="row" class="px-3 py-3">
                                            <div class="break-all font-semibold">{{ $slot['number'] }}</div>
                                        </th>
                                        <td class="px-3 py-3">
                                            <div>{{ $slot['status'] === 'Terpakai' ? 'Terpakai' : 'Belum' }}</div>
                                            @if ($slot['status'] === 'Terlewati')
                                                <div class="text-xs text-slate-600">Terlewati</div>
                                            @endif
                                            @if ($currentUser?->isAdmin() && $slot['status'] === 'Tersedia')
                                                <a class="btn btn-outline-secondary mt-2" href="{{ route('dashboard', $isSk
                                                    ? ['view' => 'sk', 'unit' => $slot['unit'], 'status' => 'Siap Dicatat']
                                                    : ['publication' => 'ready', 'unit' => $slot['unit']]) }}">
                                                    {{ $isSk ? 'SK Siap Dicatat' : 'Surat Siap Dicatat' }}
                                                </a>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td class="px-3 py-3">{{ $dayNumber }}</td>
                                        <th scope="row" class="px-3 py-3">{{ $this->formatDate($date) }}</th>
                                        <td class="px-3 py-3">—</td>
                                        <td class="px-3 py-3">Belum</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            @empty
                                <tbody>
                                    <tr><td colspan="4" class="px-3 py-4 text-slate-600">Pilih tahun untuk menampilkan kalender.</td></tr>
                                </tbody>
                            @endforelse
                        </table>
                    </div>
                    <nav class="flex flex-wrap items-center justify-between gap-2" aria-label="Navigasi bulan">
                        <button type="button" class="btn btn-outline-secondary" wire:click="setPage({{ $month - 1 }}, 'monitorCalendarPage')" @disabled($month === 1)>Bulan sebelumnya</button>
                        <span class="text-sm font-semibold" aria-live="polite">{{ $start->translatedFormat('F Y') }}</span>
                        <button type="button" class="btn btn-outline-secondary" wire:click="setPage({{ $month + 1 }}, 'monitorCalendarPage')" @disabled($month === 12)>Bulan berikutnya</button>
                    </nav>
            </section>

        @unless ($dailyView && $isSk)
        @unless ($dailyView)
            <label class="mt-6 grid gap-1 rounded-lg border border-slate-200 bg-white p-5 text-sm font-bold">
                Cek Nomor Urut
                <input wire:model.live.debounce.300ms="checkSequence" type="number" min="1" class="form-control">
            </label>
        @endunless

        @php($history = $this->letterHistory())
        <section class="mt-5" aria-labelledby="monitor-history-heading">
            <h2 id="monitor-history-heading" class="mb-3 text-base font-bold">Daftar Nomor Surat Keluar</h2>
            <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                <table class="table table-hover w-full text-left text-sm">
                    <caption class="sr-only">Nomor surat keluar diurutkan dari tanggal terlama, lalu berdasarkan nomor surat</caption>
                    <thead>
                        <tr>
                            <th scope="col" aria-sort="ascending" class="px-3 py-3">Tanggal</th>
                            <th scope="col" class="px-3 py-3">Nomor</th>
                            <th scope="col" class="px-3 py-3">Status</th>
                        </tr>
                    </thead>
                    @forelse ($history->getCollection()->groupBy(fn ($letter) => $letter->letter_date->toDateString()) as $date => $letters)
                        <tbody wire:key="monitor-date-{{ $date }}">
                            @foreach ($letters as $letter)
                                <tr wire:key="monitor-letter-{{ $letter->id }}">
                                    @if ($loop->first)
                                        <th scope="rowgroup" rowspan="{{ $letters->count() }}" class="px-3 py-3 align-middle">{{ $this->formatDate($date) }}</th>
                                    @endif
                                    <th scope="row" class="break-all px-3 py-3 font-semibold">{{ $letter->number }}</th>
                                    <td class="px-3 py-3">Terpakai</td>
                                </tr>
                            @endforeach
                        </tbody>
                    @empty
                        <tbody>
                            <tr><td colspan="3" class="px-3 py-4 text-slate-600">Belum ada surat keluar pada filter ini.</td></tr>
                        </tbody>
                    @endforelse
                </table>
            </div>
            @if ($history->hasPages())
                <div class="mt-3">{{ $history->links() }}</div>
            @endif
        </section>
        @endunless

        @unless ($dailyView)
        <details class="mt-5">
            <summary class="cursor-pointer text-base font-bold">Ringkasan per Unit Surat dan Cek Nomor Kosong</summary>
            <div class="mt-3"><x-number-monitor-table :rows="$monitorRows" /></div>
        </details>
        @endunless
    </section>
</div>
