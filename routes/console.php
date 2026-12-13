<?php

use App\Models\ActivityLog;
use App\Models\User;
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
