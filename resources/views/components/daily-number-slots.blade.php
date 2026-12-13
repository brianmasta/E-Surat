@props(['slots'])

<div class="grid gap-2 sm:grid-cols-2" aria-live="polite">
    @foreach ($slots as $slot)
        <div class="min-w-0 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
            <div class="break-all font-semibold text-slate-950">{{ $slot['number'] }}</div>
            <div class="text-slate-600">{{ $slot['status'] }}</div>
        </div>
    @endforeach
</div>
@if (! collect($slots)->contains('status', 'Tersedia'))
    <p class="mt-2 text-sm font-semibold text-slate-700">
        {{ collect($slots)->every(fn ($slot) => $slot['status'] === 'Terpakai') ? 'Jatah nomor pada tanggal ini sudah habis.' : 'Tidak ada slot tersedia pada tanggal ini.' }}
    </p>
@endif
