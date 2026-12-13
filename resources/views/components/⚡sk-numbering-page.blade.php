<?php

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\DecisionLetterNumber;
use App\Models\Letter;
use App\Support\DailyNumbering;
use App\Support\TaskInbox;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Livewire\Concerns\WorkspacePanel;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component
{
    use WorkspacePanel;

    protected function workspacePage(): string
    {
        return 'sk';
    }

    use WithFileUploads;
    use WithPagination;

    #[\Livewire\Attributes\Locked]
    public string $initialAction = '';

    public string $unitCode = 'SET-MRP';

    public string $classificationCode = 'SK';

    public int $year;

    public bool $includeYear = true;

    public string $title = '';

    public string $decisionDate = '';

    public string $sequenceOverride = '';

    public string $status = 'Dipesan';

    public string $notes = '';

    public $decisionFile = null;

    public string $search = '';

    public string $statusFilter = 'Semua';

    public int $perPage = 10;

    public bool $showNumberModal = false;

    public bool $showDetailModal = false;

    public ?int $selectedRecordId = null;

    public ?int $editingRecordId = null;

    public function mount(): void
    {
        $settings = AppSetting::getValue('sk_numbering', ['include_year' => true, 'classification_code' => 'SK']);

        $this->unitCode = AppSetting::defaultLetterUnitCode();
        $this->classificationCode = (string) ($settings['classification_code'] ?? 'SK');
        $this->year = (int) now()->format('Y');
        $this->includeYear = (bool) ($settings['include_year'] ?? true);
        $this->decisionDate = DailyNumbering::applies(DailyNumbering::today()) ? DailyNumbering::today() : now()->toDateString();
        if (in_array(request('unit'), AppSetting::letterUnitCodes(), true)) {
            $this->unitCode = request('unit');
        }
        if (request('status') === 'Siap Dicatat') {
            $this->statusFilter = 'Siap Dicatat';
        }
        if ($this->initialAction === 'sk' || (request()->integer('slot') && DailyNumbering::applies(request('decision_date')))) {
            $this->openNumberModal(request()->integer('slot') ?: null);
            if (DailyNumbering::applies(request('decision_date'))) {
                $this->decisionDate = request('decision_date');
                $this->year = (int) substr($this->decisionDate, 0, 4);
                if (in_array(request('unit'), AppSetting::letterUnitCodes(), true)) {
                    $this->unitCode = request('unit');
                }
            }
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['unitCode', 'year', 'search', 'statusFilter'], true)) {
            $this->resetPage();
            $this->resetPage('skConceptPage');
        }

        if (! $this->editingRecordId && DailyNumbering::settings()['starts_on'] && in_array($property, ['decisionDate', 'unitCode'], true)) {
            $this->sequenceOverride = '';
        }

    }

    public function units(): array
    {
        return AppSetting::letterUnits();
    }

    public function statuses(): array
    {
        return ['Dipesan', 'Dipakai', 'Batal'];
    }

    public bool $showArchiveImport = false;

    public string $originalNumber = '';

    public string $originalDate = '';

    public string $originalTitle = '';

    public string $originalClassification = '';

    public $originalFile;

    public string $cancelReason = '';

    public function cancelRecordedDecision(int $id): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $data = $this->validate(['cancelReason' => ['required', 'string', 'max:500']]);
        \Illuminate\Support\Facades\DB::transaction(function () use ($id, $data) {
            $record = DecisionLetterNumber::lockForUpdate()->findOrFail($id);
            abort_if($record->letter_id || $record->status === 'Batal', 422);
            $record->update(['status' => 'Batal']);
            ActivityLog::record('sk_number.cancelled', 'SK dibatalkan: '.$record->number, $record, ['reason' => $data['cancelReason']]);
        });
        $this->reset('cancelReason');
    }

    public function pendingDecisions()
    {
        return Letter::query()->visibleTo(auth()->user())->where('publication->register', 'sk')
            ->whereNull('publication->issued_at')->where('unit_code', $this->unitCode)->whereYear('letter_date', $this->year)
            ->when($this->search !== '', fn ($query) => $query->where(fn ($text) => $text
                ->where('subject', 'like', '%'.$this->search.'%')->orWhere('number', 'like', '%'.$this->search.'%')))
            ->when($this->statusFilter !== 'Semua', fn ($query) => $query->where('status', $this->statusFilter))
            ->latest('letter_date')->latest('id')->paginate(10, pageName: 'skConceptPage');
    }

    public function importIssuedDecision(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $data = $this->validate([
            'unitCode' => ['required', Rule::in(AppSetting::letterUnitCodes())],
            'originalNumber' => ['required', 'string', 'max:100', 'unique:decision_letter_numbers,number'],
            'originalDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.DailyNumbering::today()],
            'originalTitle' => ['required', 'string', 'max:255'],
            'originalClassification' => ['required', 'exists:archive_classifications,code'],
            'originalFile' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $file = null;
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($data, &$file) {
                $year = (int) substr($data['originalDate'], 0, 4);
                $sequence = (int) DecisionLetterNumber::where('unit_code', $data['unitCode'])->where('year', $year)
                    ->where('numbering_month', 0)->max('sequence') + 1;
                $file = $data['originalFile']->store('file-sk-arsip', 'local');
                if (! $file) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['originalFile' => 'Berkas gagal disimpan.']);
                }
                $record = DecisionLetterNumber::create([
                    'unit_code' => $data['unitCode'], 'number' => trim($data['originalNumber']), 'sequence' => $sequence,
                    'year' => $year, 'classification_code' => $data['originalClassification'], 'title' => $data['originalTitle'],
                    'decision_date' => $data['originalDate'], 'status' => 'Dipakai', 'file_path' => $file,
                    'file_original_name' => $data['originalFile']->getClientOriginalName(), 'file_mime_type' => $data['originalFile']->getMimeType(),
                    'file_size' => $data['originalFile']->getSize(), 'created_by' => auth()->id(),
                ]);
                ActivityLog::record('sk_number.imported', 'SK terbit dicatat: '.$record->number, $record);
            });
        } catch (\Throwable $exception) {
            if ($file) {
                Storage::disk('local')->delete($file);
            }
            if ($exception instanceof \Illuminate\Database\UniqueConstraintViolationException) {
                $this->addError('originalNumber', 'Nomor sudah dicatat atau register berubah. Muat ulang dan coba lagi.');

                return;
            }
            throw $exception;
        }
        $this->year = (int) substr($data['originalDate'], 0, 4);
        $this->resetPage();
        $this->reset('showArchiveImport', 'originalNumber', 'originalDate', 'originalTitle', 'originalClassification', 'originalFile');
        $this->dispatch('notify', message: 'SK terbit dicatat dengan nomor aslinya.');
    }

    public function records()
    {
        return DecisionLetterNumber::query()
            ->with('creator', 'publicationLetter')
            ->where('unit_code', $this->unitCode)
            ->where('year', $this->year)
            ->when($this->statusFilter !== 'Semua', fn ($query) => $query->where(fn ($status) => $status
                ->where(fn ($legacy) => $legacy->whereNull('letter_id')->where('status', $this->statusFilter))
                ->orWhereHas('publicationLetter', fn ($letter) => $letter->where('status', $this->statusFilter))))
            ->when($this->search !== '', function ($query) {
                $search = '%'.$this->search.'%';

                $query->where(function ($query) use ($search) {
                    $query
                        ->where('number', 'like', $search)
                        ->orWhere('classification_code', 'like', $search)
                        ->orWhere('title', 'like', $search)
                        ->orWhere('notes', 'like', $search);
                });
            })
            ->latest('decision_date')->orderByDesc('number')
            ->paginate($this->perPage);
    }

    public function selectedRecord(): ?DecisionLetterNumber
    {
        return $this->selectedRecordId
            ? DecisionLetterNumber::with('creator')->find($this->selectedRecordId)
            : null;
    }

    public function nextSequence(): int
    {
        return ((int) DecisionLetterNumber::query()
            ->where('unit_code', $this->unitCode)
            ->where('year', $this->year)
            ->where('numbering_month', 0)
            ->max('sequence')) + 1;
    }

    public function nextNumber(): string
    {
        if ($slots = $this->dailySkSlots()) {
            return collect($slots)->first(fn ($slot) => $slot['status'] === 'Tersedia'
                && ($this->sequenceOverride === '' || $slot['sequence'] === (int) $this->sequenceOverride))['number'] ?? 'Jatah tidak tersedia';
        }

        return $this->formatNumber($this->sequenceOverride !== '' ? (int) $this->sequenceOverride : $this->nextSequence());
    }

    public function formatNumber(int $sequence): string
    {
        $parts = [$this->normalizedClassificationCode(), str_pad((string) $sequence, 3, '0', STR_PAD_LEFT), $this->unitCode];

        if ($this->includeYear) {
            $parts[] = (string) $this->year;
        }

        return implode('/', $parts);
    }

    public function normalizedClassificationCode(): string
    {
        $code = strtoupper(trim($this->classificationCode));

        return $code !== '' ? $code : 'SK';
    }

    public function missingItems(): array
    {
        $used = DecisionLetterNumber::query()
            ->where('unit_code', $this->unitCode)
            ->where('year', $this->year)
            ->where('numbering_month', 0)
            ->pluck('sequence')
            ->map(fn ($sequence) => (int) $sequence)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $max = max($this->nextSequence() - 1, $used ? max($used) : 0);

        return collect(range(1, max(1, $max)))
            ->reject(fn (int $sequence) => in_array($sequence, $used, true))
            ->take(30)
            ->map(fn (int $sequence) => [
                'sequence' => $sequence,
                'number' => $this->formatNumber($sequence),
            ])
            ->values()
            ->all();
    }

    public function useSequence(int $sequence): void
    {
        $this->openNumberModal($sequence);
    }

    #[\Livewire\Attributes\On('workspace-create-sk')]
    public function openNumberModal(?int $sequence = null): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $this->resetValidation();
        $this->editingRecordId = null;
        $this->resetForm();

        if ($sequence) {
            $this->sequenceOverride = (string) $sequence;
        }

        $this->showNumberModal = true;
    }

    public function openDetailModal(int $recordId): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $this->selectedRecordId = $recordId;
        $this->showDetailModal = true;
    }

    public function openEditModal(int $recordId): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $record = DecisionLetterNumber::findOrFail($recordId);
        abort_if($record->letter_id || $record->documentDisk() === 'local', 422);

        $this->resetValidation();
        $this->editingRecordId = $record->id;
        $this->unitCode = $record->unit_code;
        $this->classificationCode = $record->classification_code ?: 'SK';
        $this->year = (int) $record->year;
        $this->title = $record->title;
        $this->decisionDate = $record->decision_date?->toDateString() ?: now()->toDateString();
        $this->sequenceOverride = (string) $record->sequence;
        $this->status = $record->status;
        $this->notes = $record->notes ?: '';
        $this->decisionFile = null;
        $this->showDetailModal = false;
        $this->showNumberModal = true;
    }

    public function dailySkSlots(): array
    {
        return ! $this->editingRecordId && DailyNumbering::applies($this->decisionDate)
            ? DailyNumbering::slots('sk', $this->decisionDate, $this->unitCode, $this->normalizedClassificationCode())
            : [];
    }

    public function saveNumber(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);

        $validated = $this->validate([
            'unitCode' => ['required', Rule::in(AppSetting::letterUnitCodes())],
            'classificationCode' => ['required', 'string', 'max:40', 'not_regex:/[\/\\\\]/'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'includeYear' => ['boolean'],
            'title' => ['required', 'string', 'max:255'],
            'decisionDate' => [Rule::requiredIf(! $this->editingRecordId && DailyNumbering::applies(DailyNumbering::today())), 'nullable', 'date_format:Y-m-d'],
            'sequenceOverride' => ['nullable', 'integer', 'min:1'],
            'status' => ['required', Rule::in($this->statuses())],
            'notes' => ['nullable', 'string', 'max:1000'],
            'decisionFile' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $sequence = $validated['sequenceOverride'] !== '' && $validated['sequenceOverride'] !== null
            ? (int) $validated['sequenceOverride']
            : $this->nextSequence();

        $editingRecord = $this->editingRecordId
            ? DecisionLetterNumber::findOrFail($this->editingRecordId)
            : null;
        abort_if($editingRecord && ($editingRecord->letter_id || $editingRecord->documentDisk() === 'local'), 422);
        $duplicateQuery = DecisionLetterNumber::query()
            ->where('unit_code', $validated['unitCode'])
            ->where('year', $validated['year'])
            ->where('sequence', $sequence);

        $daily = DailyNumbering::applies($validated['decisionDate']);
        $issued = $editingRecord && $editingRecord->numbering_month;
        $duplicateQuery->where('numbering_month', 0);

        if ($issued && ($editingRecord->unit_code !== $validated['unitCode'] || $editingRecord->decision_date->toDateString() !== $validated['decisionDate'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['decisionDate' => 'Tanggal dan unit nomor yang sudah dicatat tidak dapat diubah.']);
        }

        if ($editingRecord) {
            $duplicateQuery->whereKeyNot($editingRecord->id);
        }

        if (! $daily && ! $issued && $duplicateQuery->exists()) {
            $this->addError('sequenceOverride', 'Nomor urut SK ini sudah dipakai.');

            return;
        }

        $fileData = [];

        if ($this->decisionFile) {
            if ($editingRecord?->file_path && Storage::disk('public')->exists($editingRecord->file_path)) {
                Storage::disk('public')->delete($editingRecord->file_path);
            }

            $path = $this->decisionFile->store('file-sk', 'public');
            $fileData = [
                'file_path' => $path,
                'file_original_name' => $this->decisionFile->getClientOriginalName(),
                'file_mime_type' => $this->decisionFile->getMimeType(),
                'file_size' => $this->decisionFile->getSize(),
            ];
        }

        $data = [
            'unit_code' => $validated['unitCode'],
            'classification_code' => $this->normalizedClassificationCode(),
            'sequence' => $sequence,
            'year' => (int) $validated['year'],
            'number' => $this->formatNumber($sequence),
            'title' => $validated['title'],
            'decision_date' => $validated['decisionDate'] ?: null,
            'status' => $validated['status'],
            'notes' => $validated['notes'] ?: null,
            'created_by' => auth()->id(),
        ] + $fileData;

        if ($editingRecord) {
            unset($data['created_by']);
            if ($daily || $issued) {
                unset($data['sequence'], $data['year'], $data['number']);
            }
            $editingRecord->update($data);
            $record = $editingRecord->fresh();
            ActivityLog::record('sk_number.updated', 'Nomor SK diperbarui: '.$record->number, $record);
            $message = 'Nomor SK berhasil diperbarui.';
        } else {
            $record = $daily
                ? DailyNumbering::allocate('sk', $data['decision_date'], $data['unit_code'], $data['classification_code'],
                    $validated['sequenceOverride'] ? (int) $validated['sequenceOverride'] : null, 'sequenceOverride',
                    fn ($slot) => DecisionLetterNumber::create(array_replace($data, [
                        'sequence' => $slot['sequence'], 'number' => $slot['number'],
                        'year' => (int) substr($data['decision_date'], 0, 4),
                        'numbering_month' => (int) substr($data['decision_date'], 5, 2),
                    ])))
                : DecisionLetterNumber::create($data);
            ActivityLog::record('sk_number.created', 'Nomor SK dicatat: '.$record->number, $record);
            $message = 'Nomor SK berhasil dicatat.';
        }

        $this->resetForm();
        $this->editingRecordId = null;
        $this->showNumberModal = false;
        $this->dispatch('notify', message: $message);
    }

    public function updateStatus(int $recordId, string $status): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        abort_unless(in_array($status, $this->statuses(), true), 422);

        $record = DecisionLetterNumber::findOrFail($recordId);
        abort_if($record->letter_id || $record->documentDisk() === 'local', 422);
        $record->update(['status' => $status]);

        ActivityLog::record('sk_number.status_updated', 'Status nomor SK '.$record->number.' menjadi '.$status.'.', $record);
        $this->dispatch('notify', message: 'Status nomor SK diperbarui.');
    }

    public function deleteNumber(int $recordId): void
    {
        $this->cancelRecordedDecision($recordId);
    }

    public function resetForm(): void
    {
        $this->title = '';
        $this->decisionDate = DailyNumbering::applies(DailyNumbering::today()) ? DailyNumbering::today() : now()->toDateString();
        $this->sequenceOverride = '';
        $this->status = 'Dipesan';
        $this->notes = '';
        $this->decisionFile = null;
    }

    public function saveSkNumberingSettings(): void
    {
        AppSetting::putValue('sk_numbering', [
            'include_year' => $this->includeYear,
            'classification_code' => $this->normalizedClassificationCode(),
        ]);
    }

    public function statusClass(string $status): string
    {
        return match ($status) {
            'Dipesan' => 'bg-amber-100 text-amber-700 ring-amber-200',
            'Dipakai' => 'bg-emerald-100 text-emerald-700 ring-emerald-200',
            'Batal' => 'bg-rose-100 text-rose-700 ring-rose-200',
            default => 'bg-slate-100 text-slate-700 ring-slate-200',
        };
    }
};
?>

<div class="{{ $embedded ? 'workspace-panel' : 'app-shell min-h-screen lg:grid lg:grid-cols-[280px_minmax(0,1fr)]' }}">
    @php
        $currentUser = auth()->user();
        $agencyProfile = AppSetting::agency();
        $taskCount = TaskInbox::countFor($currentUser);
        $units = $this->units();
        $records = $this->records();
        $selectedRecord = $this->selectedRecord();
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
            <a data-page-link href="{{ route('dashboard', ['view' => 'monitoring']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="list-numbered" class="h-4 w-4" />Monitoring Nomor</a>
            <a data-page-link href="{{ route('dashboard', ['view' => 'sk']) }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-3 py-2 text-sm font-semibold text-white"><x-icon name="gavel" class="h-4 w-4" />Penomoran SK</a>
            @if ($currentUser?->isAdmin() || $currentUser?->isLeader() || $currentUser?->isPersonalSecretary())
                <a data-page-link href="{{ route('dashboard', ['view' => 'disposisi']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="send" class="h-4 w-4" />Halaman Pimpinan</a>
            @endif
            @if ($currentUser?->isAdmin() || $currentUser?->isDepartmentHead())
                <a data-page-link href="{{ route('dashboard', ['view' => 'tindak-lanjut']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="users" class="h-4 w-4" />Halaman Kepala Bagian</a>
            @endif
            <a data-page-link href="{{ route('dashboard', ['view' => 'pengaturan']) }}" class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold text-slate-300 transition hover:bg-white/5"><x-icon name="settings" class="h-4 w-4" />Setting</a>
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
                <p class="text-xs font-bold uppercase text-teal-700">Penomoran</p>
                <h1 class="mt-1 text-3xl font-bold tracking-normal text-slate-950">Penomoran Surat Keputusan</h1>
                <p class="mt-2 max-w-2xl text-sm text-slate-600">Catat nomor SK, lihat nomor berikutnya, dan pantau nomor urut yang kosong pada unit dan tahun terpilih.</p>
            </div>
            <div class="flex flex-col gap-2 sm:flex-row">
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-200 bg-white px-4 text-sm font-bold text-slate-800 shadow-sm hover:border-rose-500"><span class="button-label"><x-icon name="logout" class="mr-2 h-4 w-4" />
                        Logout</span><span class="button-progress" style="display: none;"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                </form>
            </div>
        </header>
        @endunless

        <section class="mt-5 space-y-4 rounded-lg border border-slate-200 bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl font-bold">Register SK</h2>
                <div class="flex flex-wrap gap-2">
                    <a data-page-link href="{{ route('dashboard', ['create' => 'SK', 'unit' => $unitCode]) }}" class="btn btn-primary">Input SK</a>
                    <button type="button" wire:click="$set('showArchiveImport', true)" class="btn btn-outline-secondary">Catat SK Terbit</button>
                    <a data-page-link href="{{ route('dashboard', ['view' => 'monitoring', 'register' => 'sk']) }}" class="btn btn-outline-secondary">Monitoring Nomor</a>
                </div>
            </div>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <label class="grid gap-1 text-sm font-semibold">Cari SK
                    <input type="search" wire:model.live.debounce.300ms="search" class="form-control" placeholder="Nomor atau tentang SK">
                </label>
                <label class="grid gap-1 text-sm font-semibold">Unit
                    <select wire:model.live="unitCode" class="form-select">
                        @foreach ($units as $unit)
                            <option value="{{ $unit['code'] }}">{{ $unit['name'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1 text-sm font-semibold">Tahun
                    <input type="number" min="2000" max="2100" wire:model.change="year" class="form-control">
                </label>
                <label class="grid gap-1 text-sm font-semibold">Status
                    <select wire:model.live="statusFilter" class="form-select">
                        @foreach (['Semua', 'Konsep', 'Menunggu Paraf', 'Menunggu Persetujuan', 'Menunggu Tanda Tangan', 'Revisi Konsep', 'Siap Dicatat', 'Terbit', 'Terkirim', 'Diarsipkan', 'Dipesan', 'Dipakai', 'Batal'] as $option)
                            <option>{{ $option }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            @php($concepts = $this->pendingDecisions())
            @if ($concepts->total())
                <h3 class="font-bold">SK dalam Proses</h3>
                <div class="grid gap-2">
                    @foreach ($concepts as $letter)
                        <article wire:key="sk-concept-{{ $letter->id }}" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 p-3">
                            <div>
                                <p class="font-semibold">{{ $letter->subject }}</p>
                                <p class="text-sm text-slate-600">{{ $letter->status }} · {{ $letter->number }}</p>
                            </div>
                            <a data-page-link href="{{ route('dashboard', ['detail' => $letter->id]) }}" class="btn btn-outline-secondary">Detail</a>
                        </article>
                    @endforeach
                </div>
                {{ $concepts->links() }}
            @endif

            <h3 class="font-bold">SK Bernomor</h3>
            <div class="grid gap-2 md:hidden">
                @forelse ($records as $record)
                    <article wire:key="mobile-sk-{{ $record->id }}" class="rounded-lg border border-slate-200 p-3 text-sm">
                        <p class="break-all font-bold">{{ $record->number }}</p>
                        <p>{{ $record->title }}</p>
                        <p class="text-slate-600">{{ $record->decision_date?->translatedFormat('d M Y') ?? '—' }} · {{ $record->publicationLetter?->status ?? $record->status }}</p>
                        @if ($record->letter_id)
                            <a data-page-link href="{{ route('dashboard', ['detail' => $record->letter_id]) }}" class="btn btn-outline-secondary mt-2">Detail</a>
                        @else
                            <button type="button" wire:click="openDetailModal({{ $record->id }})" class="btn btn-outline-secondary mt-2">Detail</button>
                        @endif
                    </article>
                @empty
                    <p class="text-sm text-slate-600">Belum ada SK pada filter ini.</p>
                @endforelse
            </div>
            <div class="hidden overflow-x-auto md:block">
                <table class="table table-hover text-sm">
                    <thead><tr><th>Tanggal</th><th>Nomor SK</th><th>Tentang</th><th>Status</th><th>Detail</th></tr></thead>
                    <tbody>
                        @forelse ($records as $record)
                            <tr wire:key="sk-register-{{ $record->id }}">
                                <td>{{ $record->decision_date?->translatedFormat('d M Y') ?? '—' }}</td>
                                <th scope="row" class="break-all">{{ $record->number }}</th>
                                <td>{{ $record->title }}</td>
                                <td>{{ $record->publicationLetter?->status ?? $record->status }}</td>
                                <td>
                                    @if ($record->letter_id)
                                        <a data-page-link href="{{ route('dashboard', ['detail' => $record->letter_id]) }}" class="btn btn-outline-secondary">Detail</a>
                                    @else
                                        <button type="button" wire:click="openDetailModal({{ $record->id }})" class="btn btn-outline-secondary">Detail</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5">Belum ada SK pada filter ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $records->links() }}
        </section>

        @if ($showArchiveImport)
            <div class="fixed inset-0 z-50 grid place-items-center bg-slate-950/50 p-4">
                <form wire:submit="importIssuedDecision" class="grid max-h-[90vh] w-full max-w-xl gap-3 overflow-y-auto rounded-lg bg-white p-5">
                    <h2 class="text-xl font-bold">Catat SK Terbit</h2>
                    <label>Unit penerbit
                        <select wire:model="unitCode" class="form-select">
                            @foreach ($units as $unit)<option value="{{ $unit['code'] }}">{{ $unit['name'] }}</option>@endforeach
                        </select>
                    </label>
                    <label>Tanggal SK <input type="date" wire:model="originalDate" class="form-control" required></label>
                    <label>Nomor asli <input wire:model="originalNumber" maxlength="100" class="form-control" required></label>
                    <label>Tentang SK <input wire:model="originalTitle" maxlength="255" class="form-control" required></label>
                    <label>Kode klasifikasi
                        <select wire:model="originalClassification" class="form-select" required>
                            <option value="">Pilih kode</option>
                            @foreach (\App\Models\ArchiveClassification::orderBy('code')->get(['code', 'name']) as $classification)
                                <option value="{{ $classification->code }}">{{ $classification->code }} · {{ $classification->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Naskah final <input type="file" accept=".pdf,.jpg,.jpeg,.png" wire:model="originalFile" class="form-control" required></label>
                    @foreach ($errors->all() as $error)<p class="text-sm text-rose-700">{{ $error }}</p>@endforeach
                    <div class="flex gap-2">
                        <button type="button" wire:click="$set('showArchiveImport', false)" class="btn btn-outline-secondary">Tutup</button>
                        <button type="submit" wire:loading.attr="disabled" class="btn btn-primary">Simpan SK Terbit</button>
                    </div>
                </form>
            </div>
        @endif
        @if ($showNumberModal)
            <div wire:click.self="$set('showNumberModal', false)" class="fixed inset-0 z-20 grid place-items-center bg-slate-950/50 p-4">
                <form wire:submit="saveNumber" class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-lg bg-white p-6 shadow-xl">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-xs font-bold uppercase text-teal-700">Penomoran SK</p>
                            <h2 class="mt-1 inline-flex items-center gap-2 text-xl font-bold"><x-icon :name="$editingRecordId ? 'edit' : 'plus'" class="h-5 w-5 text-teal-700" />{{ $editingRecordId ? 'Edit Nomor SK' : 'Tambah Nomor SK' }}</h2>
                        </div>
                        <button type="button" wire:click="$set('showNumberModal', false)" class="btn grid h-10 w-10 place-items-center rounded-lg bg-slate-100 text-xl font-bold" wire:loading.attr="disabled" wire:target="$set('showNumberModal', false)"><span class="button-label" wire:loading.remove wire:target="$set('showNumberModal', false)">&times;</span><span class="button-progress" wire:loading.inline-flex wire:target="$set('showNumberModal', false)"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                    </div>

                    <div class="mt-5 grid gap-4 md:grid-cols-[180px_minmax(0,1fr)_150px]">
                        <label class="grid gap-1 text-sm font-bold text-slate-600">
                            Kode Klasifikasi
                            <div class="flex min-h-11 items-center gap-2 rounded-lg border border-slate-200 px-3">
                                <x-icon name="tag" class="h-4 w-4 text-slate-400" />
                                <input wire:model.live="classificationCode" type="text" class="min-w-0 flex-1 border-0 p-0 text-slate-950 outline-none focus:ring-0" placeholder="SK">
                            </div>
                            @error('classificationCode') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                        </label>
                        <label class="grid min-w-0 gap-1 text-sm font-bold text-slate-600">
                            Unit SK
                            <select wire:model.live="unitCode" class="form-select min-h-11 w-full rounded-lg border border-slate-200 px-3 text-slate-950">
                                @foreach ($units as $unit)
                                    <option value="{{ $unit['code'] }}">{{ $unit['code'] }} - {{ $unit['name'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm font-bold text-slate-600">
                            Tahun Pencatatan
                            <input wire:model.live="year" type="number" min="2000" max="2100" disabled class="form-control min-h-11 rounded-lg border border-slate-200 bg-slate-100 px-3 text-slate-500">
                        </label>
                    </div>

                    <div class="mt-4 grid gap-4 md:grid-cols-[220px_minmax(0,1fr)]">
                        <div class="grid gap-1 text-sm font-bold text-slate-600">
                            Format Nomor
                            <label class="flex min-h-11 items-center gap-3 rounded-lg border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700">
                                <input wire:model.live="includeYear" type="checkbox" class="form-check-input h-4 w-4 rounded border-slate-300 text-teal-700">
                                Tampilkan Tahun
                            </label>
                        </div>
                        <div class="rounded-lg border border-teal-200 bg-teal-50 px-4 py-3">
                            <div class="text-sm font-bold text-teal-700">Nomor yang akan dicatat</div>
                            <div class="mt-1 flex items-start gap-2 break-all text-2xl font-bold leading-tight"><x-icon name="pin" class="mt-1 h-5 w-5 shrink-0" />{{ $this->nextNumber() }}</div>
                        </div>
                    </div>

                    <div class="mt-5 grid gap-4">
                        <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_200px]">
                            <label class="grid min-w-0 gap-1 text-sm font-bold text-slate-600">
                                Judul / Tentang SK
                                <input wire:model="title" type="text" class="form-control min-h-11 rounded-lg border border-slate-200 px-3 text-slate-950" placeholder="Contoh: Penetapan panitia kegiatan">
                                @error('title') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                            </label>
                            <label class="grid gap-1 text-sm font-bold text-slate-600">
                                Tanggal SK
                                <input wire:model.live="decisionDate" type="date" class="form-control min-h-11 rounded-lg border border-slate-200 px-3 text-slate-950">
                                @error('decisionDate') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                            </label>
                        </div>

                        <div class="grid gap-4 md:grid-cols-[200px_minmax(0,1fr)]">
                            <label class="grid gap-1 text-sm font-bold text-slate-600">
                                Nomor Urut Khusus
                                @if ($slots = $this->dailySkSlots())
                                    <x-daily-number-slots :slots="$slots" />
                                    <select wire:model.live="sequenceOverride" class="form-select">
                                        <option value="">Pilih slot pertama yang tersedia</option>
                                        @foreach ($slots as $slot)
                                            @if ($slot['status'] === 'Tersedia')
                                                <option value="{{ $slot['sequence'] }}">{{ $slot['number'] }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                @else
                                <input wire:model.live="sequenceOverride" type="number" min="1" class="form-control min-h-11 rounded-lg border border-slate-200 px-3 text-slate-950" placeholder="{{ $this->nextSequence() }}">
                                @endif
                                <span class="text-xs font-normal text-slate-500">Kosongkan untuk memakai nomor berikutnya.</span>
                                @error('sequenceOverride') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                            </label>
                            <label class="grid gap-1 text-sm font-bold text-slate-600">
                                Status
                                <select wire:model="status" class="form-select min-h-11 rounded-lg border border-slate-200 px-3 text-slate-950">
                                    @foreach ($this->statuses() as $statusOption)
                                        <option value="{{ $statusOption }}">{{ $statusOption }}</option>
                                    @endforeach
                                </select>
                                @error('status') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                            </label>
                        </div>

                        <label class="grid gap-1 text-sm font-bold text-slate-600">
                            Catatan
                            <textarea wire:model="notes" rows="2" class="form-control rounded-lg border border-slate-200 px-3 py-2 text-slate-950" placeholder="Catatan internal jika diperlukan..."></textarea>
                            @error('notes') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                        </label>
                        <label class="grid gap-1 text-sm font-bold text-slate-600">
                            File SK
                            <input wire:model="decisionFile" type="file" accept=".pdf,.jpg,.jpeg,.png" class="form-control rounded-lg border border-slate-200 bg-white p-2 text-slate-950">
                            <span class="text-xs font-normal text-slate-500">Opsional. Unggah file SK dalam format PDF/JPG/PNG. Saat edit, kosongkan jika file lama tetap dipakai.</span>
                            @error('decisionFile') <span class="text-xs text-rose-600">{{ $message }}</span> @enderror
                        </label>
                    </div>

                    <div class="mt-6 flex justify-end gap-2 border-t border-slate-100 pt-4">
                        <button type="button" wire:click="resetForm" class="btn btn-outline-secondary min-h-11 rounded-lg border border-slate-200 px-4 text-sm font-bold" wire:loading.attr="disabled" wire:target="resetForm"><span class="button-label" wire:loading.remove wire:target="resetForm">Reset</span><span class="button-progress" wire:loading.inline-flex wire:target="resetForm"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                        <button type="button" wire:click="$set('showNumberModal', false)" class="btn btn-outline-secondary min-h-11 rounded-lg border border-slate-200 px-4 text-sm font-bold" wire:loading.attr="disabled" wire:target="$set('showNumberModal', false)"><span class="button-label" wire:loading.remove wire:target="$set('showNumberModal', false)">Batal</span><span class="button-progress" wire:loading.inline-flex wire:target="$set('showNumberModal', false)"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                        <button type="submit" class="btn btn-primary min-h-11 rounded-lg bg-teal-700 px-4 text-sm font-bold text-white hover:bg-teal-800" wire:loading.attr="disabled" wire:target="saveNumber"><span class="button-label" wire:loading.remove wire:target="saveNumber">{{ $editingRecordId ? 'Simpan Perubahan' : 'Simpan Nomor SK' }}</span><span class="button-progress" wire:loading.inline-flex wire:target="saveNumber"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Menyimpan…</span></span></button>
                    </div>
                </form>
            </div>
        @endif

        @if ($showDetailModal)
            <div wire:click.self="$set('showDetailModal', false)" class="fixed inset-0 z-20 grid place-items-center bg-slate-950/50 p-4">
                @if ($selectedRecord)
                    <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-lg bg-white shadow-xl">
                        <div class="flex items-start justify-between gap-4 border-b border-slate-200 p-6">
                            <div>
                                <p class="text-xs font-bold uppercase text-teal-700">Detail SK</p>
                                <h2 class="mt-1 text-xl font-bold">{{ $selectedRecord->number }}</h2>
                                <p class="mt-1 text-sm text-slate-500">Urut {{ str_pad((string) $selectedRecord->sequence, 3, '0', STR_PAD_LEFT) }}</p>
                            </div>
                            <button type="button" wire:click="$set('showDetailModal', false)" class="btn grid h-10 w-10 place-items-center rounded-lg bg-slate-100 text-xl font-bold" wire:loading.attr="disabled" wire:target="$set('showDetailModal', false)"><span class="button-label" wire:loading.remove wire:target="$set('showDetailModal', false)">&times;</span><span class="button-progress" wire:loading.inline-flex wire:target="$set('showDetailModal', false)"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                        </div>

                        <div class="space-y-5 p-6">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Kode Klasifikasi</div>
                                    <div class="font-semibold">{{ $selectedRecord->classification_code ?: 'SK' }}</div>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Unit</div>
                                    <div class="font-semibold">{{ $selectedRecord->unit_code }}</div>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Tahun</div>
                                    <div class="font-semibold">{{ $selectedRecord->year }}</div>
                                </div>
                                <div class="sm:col-span-2">
                                    <div class="text-xs font-bold uppercase text-slate-500">Judul / Tentang SK</div>
                                    <div class="font-semibold">{{ $selectedRecord->title }}</div>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Tanggal SK</div>
                                    <div class="font-semibold">{{ $selectedRecord->decision_date?->translatedFormat('d M Y') ?: '-' }}</div>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Pencatat</div>
                                    <div class="font-semibold">{{ $selectedRecord->creator?->name ?: 'Sistem' }}</div>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Status</div>
                                    <span class="mt-1 inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-bold ring-1 {{ $this->statusClass($selectedRecord->status) }}">
                                        <x-icon :name="$selectedRecord->status === 'Dipesan' ? 'bookmark' : ($selectedRecord->status === 'Dipakai' ? 'check' : 'cancel')" class="h-3.5 w-3.5" />
                                        {{ $selectedRecord->status }}
                                    </span>
                                </div>
                                <div>
                                    <div class="text-xs font-bold uppercase text-slate-500">Dicatat</div>
                                    <div class="font-semibold">{{ $selectedRecord->created_at?->translatedFormat('d M Y H:i') }}</div>
                                </div>
                            </div>

                            <div class="space-y-2 rounded-lg border border-slate-200 p-4">
                                <h3 class="font-bold">Riwayat SK</h3>
                                @forelse (ActivityLog::with('user')->where('subject_type', $selectedRecord->getMorphClass())->where('subject_id', $selectedRecord->id)->latest()->limit(20)->get() as $event)
                                    <p class="text-sm">{{ $event->created_at->translatedFormat('d M Y H:i') }} · {{ $event->user?->name ?? 'Sistem' }} · {{ $event->description }} {{ $event->properties['reason'] ?? '' }}</p>
                                @empty
                                    <p class="text-sm text-slate-600">Belum ada aktivitas yang tercatat.</p>
                                @endforelse
                            </div>
                            @if (! $selectedRecord->letter_id && $selectedRecord->status !== 'Batal')
                                <form wire:submit="cancelRecordedDecision({{ $selectedRecord->id }})" class="grid gap-2">
                                    <label>Alasan pembatalan <input wire:model="cancelReason" maxlength="500" class="form-control" required></label>
                                    @error('cancelReason') <p class="text-sm text-rose-700">{{ $message }}</p> @enderror
                                    <button type="submit" class="btn btn-outline-danger" wire:loading.attr="disabled">Batalkan SK</button>
                                </form>
                            @endif
                            @if ($selectedRecord->notes)
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4">
                                    <div class="text-xs font-bold uppercase text-slate-500">Catatan</div>
                                    <p class="mt-2 text-sm text-slate-700">{{ $selectedRecord->notes }}</p>
                                </div>
                            @endif

                            <div class="rounded-lg border border-slate-200 p-4">
                                <h3 class="font-bold">File SK</h3>
                                @if ($selectedRecord->file_path)
                                    <div class="mt-2 text-sm font-semibold text-slate-600">{{ $selectedRecord->file_original_name ?: basename($selectedRecord->file_path) }}</div>
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        <a href="{{ route('sk-numbering.file.review', $selectedRecord) }}" target="_blank" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-bold hover:border-teal-600"><x-icon name="eye" class="h-4 w-4" />Buka File SK</a>
                                        <a href="{{ route('sk-numbering.file.download', $selectedRecord) }}" class="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-3 py-1.5 text-sm font-bold text-white hover:bg-teal-800"><x-icon name="download" class="h-4 w-4" />Download</a>
                                    </div>
                                @else
                                    <p class="mt-2 text-sm text-slate-500">Belum ada file SK.</p>
                                @endif
                            </div>

                            <div class="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                                <button type="button" wire:click="$set('showDetailModal', false)" class="btn btn-primary min-h-11 rounded-lg bg-teal-700 px-4 text-sm font-bold text-white" wire:loading.attr="disabled" wire:target="$set('showDetailModal', false)"><span class="button-label" wire:loading.remove wire:target="$set('showDetailModal', false)">Tutup</span><span class="button-progress" wire:loading.inline-flex wire:target="$set('showDetailModal', false)"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                            </div>
                        </div>
                    </div>
                @else
                    <div class="w-full max-w-lg rounded-lg bg-white p-6 text-center shadow-xl">
                        <p class="text-sm text-slate-500">Data SK tidak ditemukan.</p>
                        <button type="button" wire:click="$set('showDetailModal', false)" class="btn btn-outline-secondary mt-4 min-h-11 rounded-lg border border-slate-200 px-4 text-sm font-bold" wire:loading.attr="disabled" wire:target="$set('showDetailModal', false)"><span class="button-label" wire:loading.remove wire:target="$set('showDetailModal', false)">Tutup</span><span class="button-progress" wire:loading.inline-flex wire:target="$set('showDetailModal', false)"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><span>Memproses…</span></span></button>
                    </div>
                @endif
            </div>
        @endif
    </section>

</div>
