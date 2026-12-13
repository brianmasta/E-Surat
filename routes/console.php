<?php

use App\Models\ActivityLog;
use App\Models\Disposition;
use App\Models\Letter;
use App\Models\LetterAttachment;
use App\Models\User;
use App\Support\DocumentAccess;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('users:promote-superadmin {email}', function (string $email) {
    return DB::transaction(function () use ($email) {
        $user = User::query()->where('email', trim($email))->where('is_active', true)->lockForUpdate()->first();

        if (! $user) {
            $this->error('Akun aktif dengan email tersebut tidak ditemukan.');

            return 1;
        }

        if (! $user->isSuperadmin()) {
            $previousRole = $user->role;
            $user->update(['role' => User::SUPERADMIN_ROLE]);
            ActivityLog::record('user.promoted_superadmin', 'Peran Superadmin diberikan melalui konsol.', $user, [
                'previous_role' => $previousRole,
            ]);
        }

        $this->info('Hak Superadmin aktif pada akun tersebut.');

        return 0;
    });
})->purpose('Memberikan peran Superadmin kepada akun E-Surat yang aktif');

Artisan::command('documents:protect-restricted', function () {
    $restricted = fn ($query) => $query->whereIn('nature', Letter::RESTRICTED_NATURES);
    $sources = [
        [Letter::whereIn('nature', Letter::RESTRICTED_NATURES), 'file_path'],
        [LetterAttachment::whereHas('letter', $restricted), 'file_path'],
        [Disposition::whereHas('letter', $restricted), 'scan_path'],
    ];

    $failed = 0;
    $moved = 0;
    foreach ($sources as [$query, $column]) {
        foreach ($query->whereNotNull($column)->where($column, 'not like', DocumentAccess::PRIVATE_PREFIX.'%')->lazyById() as $record) {
            $record->refresh();
            if (DocumentAccess::diskForPath($record->{$column}) === 'local') {
                continue;
            }
            if (DocumentAccess::protectExistingFile($record, $column)) {
                $moved++;
            } else {
                $failed++;
                $this->warn(class_basename($record).' #'.$record->id.' perlu diperiksa.');
            }
        }
    }

    $this->info("Berkas dipindahkan: $moved. Perlu diperiksa: $failed.");

    return $failed ? 1 : 0;
})->purpose('Memindahkan berkas surat terbatas dari penyimpanan publik ke privat');
