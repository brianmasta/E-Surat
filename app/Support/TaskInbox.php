<?php

namespace App\Support;

use App\Models\Disposition;
use App\Models\Letter;
use App\Models\LetterApproval;
use App\Models\User;
use Illuminate\Support\Collection;

class TaskInbox
{
    public static function countFor(?User $user): int
    {
        if (! $user) {
            return 0;
        }

        return collect(static::for($user))
            ->sum(fn (Collection $items) => $items->count());
    }

    public static function for(User $user): array
    {
        return [
            'incoming' => static::incomingForDisposition($user),
            'dispositions' => static::assignedDispositions($user),
            'approvals' => static::pendingApprovals($user),
            'deadlines' => static::deadlineAlerts($user),
        ];
    }

    public static function incomingForDisposition(User $user): Collection
    {
        if (! ($user->isAdmin() || $user->isLeader() || $user->isPersonalSecretary())) {
            return collect();
        }

        return Letter::query()
            ->visibleTo($user)
            ->with('classification')
            ->where('type', 'Masuk')
            ->where('status', 'Baru')
            ->latest('received_date')
            ->latest()
            ->limit(20)
            ->get();
    }

    public static function assignedDispositions(User $user): Collection
    {
        return Disposition::query()
            ->with('letter.classification')
            ->where('recipient_name', $user->name)
            ->whereIn('status', ['Belum Dibaca', 'Diproses'])
            ->latest()
            ->limit(20)
            ->get();
    }

    public static function pendingApprovals(User $user): Collection
    {
        return LetterApproval::query()
            ->with('letter.classification')
            ->when(! $user->isSuperadmin(), fn ($query) => $query->where('target_role', $user->role))
            ->where('status', 'Menunggu')
            ->whereHas('letter', function ($letters) use ($user) {
                $letters->where(function ($eligible) {
                    $eligible->whereNull('publication');
                    foreach (LetterPublication::REVIEW_STAGES as $step => $stage) {
                        $eligible->orWhere(fn ($current) => $current->where('letters.status', $stage)
                            ->where('letter_approvals.step', $step));
                    }
                });
                if (! $user->isSuperadmin()) {
                    $letters->where(fn ($eligible) => $eligible
                        ->where('letter_approvals.step', '<>', 'Paraf Konsep')
                        ->orWhereNull('publication')
                        ->orWhere('publication->reviewer_id', $user->id));
                    $letters->where(fn ($eligible) => $eligible
                        ->where('letter_approvals.step', '<>', LetterPublication::SIGNATURE_STEP)
                        ->orWhereNull('publication->register')
                        ->orWhere('publication->register', '<>', 'sk')
                        ->orWhere('publication->signer_id', $user->id));
                }
            })
            ->orderBy('sort_order')
            ->latest()
            ->limit(20)
            ->get();
    }

    public static function deadlineAlerts(User $user): Collection
    {
        if (! ($user->isAdmin() || $user->isStaff())) {
            return collect();
        }

        return Letter::query()
            ->visibleTo($user)
            ->with('classification')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', today()->addDays(3))
            ->where('status', '!=', 'Selesai')
            ->orderBy('due_date')
            ->limit(20)
            ->get();
    }
}
