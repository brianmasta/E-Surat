<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Letter extends Model
{
    public const RESTRICTED_NATURES = ['Terbatas', 'Rahasia', 'Sangat Rahasia'];

    protected $fillable = [
        'type',
        'outgoing_input_mode',
        'unit_code',
        'classification_code',
        'agenda_number',
        'number',
        'publication',
        'subject',
        'outgoing_body',
        'signer_name',
        'signer_title',
        'external_party',
        'letter_date',
        'received_date',
        'nature',
        'urgency',
        'due_date',
        'archive_location',
        'archive_box',
        'retention_category',
        'retention_until',
        'archive_notes',
        'file_path',
        'status',
    ];

    protected $casts = [
        'letter_date' => 'date',
        'received_date' => 'date',
        'due_date' => 'date',
        'retention_until' => 'date',
        'publication' => 'array',
    ];

    public function usesPublicationWorkflow(): bool
    {
        return $this->publication !== null;
    }

    public function isDecision(): bool
    {
        return ($this->publication['register'] ?? null) === 'sk';
    }

    public function canEditContent(): bool
    {
        return ! $this->usesPublicationWorkflow() || in_array($this->status, ['Konsep', 'Revisi Konsep'], true);
    }

    public function scopeOfficialNumbers(Builder $query): Builder
    {
        return $query->where(fn (Builder $letters) => $letters
            ->whereNull('publication')->orWhereNotNull('publication->issued_at'));
    }

    public function dispositions(): HasMany
    {
        return $this->hasMany(Disposition::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(LetterAttachment::class);
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(LetterApproval::class)->orderBy('sort_order');
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(ArchiveClassification::class, 'classification_code', 'code');
    }

    public function canReceiveDisposition(): bool
    {
        return $this->type === 'Masuk';
    }

    public function syncDispositionStatus(): void
    {
        if (! $this->canReceiveDisposition()) {
            return;
        }

        $statuses = $this->dispositions()
            ->pluck('status')
            ->filter()
            ->values();

        if ($statuses->isEmpty()) {
            return;
        }

        $status = match (true) {
            $statuses->every(fn (string $status) => $status === 'Selesai') => 'Selesai',
            $statuses->contains(fn (string $status) => in_array($status, ['Diproses', 'Selesai'], true)) => 'Diproses',
            default => 'Disposisi Pimpinan',
        };

        if ($this->status !== $status) {
            $this->forceFill(['status' => $status])->save();
        }
    }

    public function scopeApplyDashboardFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when(($filters['type'] ?? 'Semua') !== 'Semua', fn (Builder $query) => $query->where('type', $filters['type']))
            ->when(($filters['unit'] ?? 'Semua') !== 'Semua', fn (Builder $query) => $query->where('unit_code', $filters['unit']))
            ->when(($filters['status'] ?? 'Semua') !== 'Semua', function (Builder $query) use ($filters) {
                $filters['status'] === 'Disposisi Pimpinan'
                    ? $query->whereIn('status', ['Disposisi Pimpinan', 'Disposisi'])
                    : $query->where('status', $filters['status']);
            })
            ->when(($filters['urgency'] ?? 'Semua') !== 'Semua', fn (Builder $query) => $query->where('urgency', $filters['urgency']))
            ->when(($filters['date_from'] ?? '') !== '', fn (Builder $query) => $query->whereDate('letter_date', '>=', $filters['date_from']))
            ->when(($filters['date_to'] ?? '') !== '', fn (Builder $query) => $query->whereDate('letter_date', '<=', $filters['date_to']))
            ->when(($filters['due'] ?? 'Semua') === 'Lewat Batas', function (Builder $query) {
                $query
                    ->whereNotNull('due_date')
                    ->whereDate('due_date', '<', today())
                    ->where('status', '!=', 'Selesai');
            })
            ->when(($filters['due'] ?? 'Semua') === 'Dekat Tenggat', function (Builder $query) {
                $query
                    ->whereNotNull('due_date')
                    ->whereBetween('due_date', [today(), today()->addDays(3)])
                    ->where('status', '!=', 'Selesai');
            })
            ->when(($filters['due'] ?? 'Semua') === 'Tanpa Batas', fn (Builder $query) => $query->whereNull('due_date'))
            ->when(($filters['search'] ?? '') !== '', function (Builder $query) use ($filters) {
                $search = '%'.$filters['search'].'%';

                $query->where(function (Builder $query) use ($search) {
                    $query
                        ->where('number', 'like', $search)
                        ->orWhere('agenda_number', 'like', $search)
                        ->orWhere('unit_code', 'like', $search)
                        ->orWhere('classification_code', 'like', $search)
                        ->orWhere('subject', 'like', $search)
                        ->orWhere('external_party', 'like', $search)
                        ->orWhere('nature', 'like', $search)
                        ->orWhere('urgency', 'like', $search)
                        ->orWhere('status', 'like', $search)
                        ->orWhereHas('classification', function (Builder $query) use ($search) {
                            $query->where('name', 'like', $search);
                        });
                });
            });
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user?->is_active) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isAdmin() || $user->isLeader()) {
            return $query;
        }

        $assignedTo = fn (Builder $dispositions) => $dispositions
            ->where(fn (Builder $assigned) => $assigned->where('recipient_name', $user->name)->orWhere('sender_name', $user->name));

        if ($user->isPersonalSecretary() || $user->isStaff()) {
            return $query->where(fn (Builder $letters) => $letters
                ->whereNotIn('nature', self::RESTRICTED_NATURES)->orWhereHas('dispositions', $assignedTo));
        }

        if ($user->isDepartmentHead()) {
            return $query->where(fn (Builder $letters) => $letters
                ->whereHas('dispositions', $assignedTo)
                ->orWhere(fn (Builder $review) => $review->where('publication->reviewer_id', $user->id)
                    ->where('status', 'Menunggu Paraf')));
        }

        return $query->whereRaw('1 = 0');
    }
}
