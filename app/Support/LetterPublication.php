<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\DecisionLetterNumber;
use App\Models\Letter;
use App\Models\LetterApproval;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class LetterPublication
{
    public const SIGNATURE_STEP = 'Konfirmasi Tanda Tangan Basah';

    public const REVIEW_STAGES = [
        'Paraf Konsep' => 'Menunggu Paraf',
        'Persetujuan Pimpinan' => 'Menunggu Persetujuan',
        self::SIGNATURE_STEP => 'Menunggu Tanda Tangan',
    ];

    public static function canReview(User $user, LetterApproval $approval, Letter $letter): bool
    {
        return $user->canReviewAs($approval->target_role)
            && ($approval->step !== 'Paraf Konsep' || $user->isSuperadmin()
                || (int) ($letter->publication['reviewer_id'] ?? 0) === $user->id)
            && (! $letter->isDecision() || $approval->step !== self::SIGNATURE_STEP
                || $user->isSuperadmin() || (int) ($letter->publication['signer_id'] ?? 0) === $user->id);
    }

    public static function reviewers()
    {
        return User::query()->where('role', 'Kepala Bagian')->where('is_active', true)->orderBy('name');
    }

    public static function assignReviewer(int $id, ?int $reviewerId): Letter
    {
        abort_unless(auth()->user()?->isAdmin() && auth()->user()->is_active, 403);

        return DB::transaction(function () use ($id, $reviewerId) {
            $letter = Letter::query()->lockForUpdate()->findOrFail($id);
            abort_unless($letter->usesPublicationWorkflow()
                && in_array($letter->status, ['Konsep', 'Revisi Konsep', 'Menunggu Paraf'], true), 422);
            $currentId = $letter->publication['reviewer_id'] ?? null;
            $reviewer = self::reviewers()->find($reviewerId ?? $currentId ?? 0);
            if (! $reviewer && $reviewerId === null) {
                $candidates = self::reviewers()->limit(2)->get();
                $reviewer = $candidates->count() === 1 ? $candidates->first() : null;
            }
            if (! $reviewer) {
                throw ValidationException::withMessages(['reviewerId' => 'Pilih Kepala Bagian yang aktif sebagai pemeriksa.']);
            }
            if ((int) $currentId !== $reviewer->id) {
                $letter->update(['publication' => [...$letter->publication, 'reviewer_id' => $reviewer->id, 'reviewer_name' => $reviewer->name]]);
                ActivityLog::record('letter.reviewer_assigned', 'Pemeriksa konsep ditetapkan: '.$reviewer->name, $letter, ['reviewer_id' => $reviewer->id]);
            }

            return $letter;
        });
    }

    public static function draft(string $register = 'letter'): array
    {
        $reference = 'KONSEP-'.Str::ulid();

        return ['number' => $reference, 'status' => 'Konsep', 'publication' => ['concept_reference' => $reference, 'register' => $register]];
    }

    public static function review(LetterApproval $approval, bool $approved, ?string $note = null): Letter
    {
        return DB::transaction(function () use ($approval, $approved, $note) {
            $letter = Letter::query()->lockForUpdate()->findOrFail($approval->letter_id);
            $approval = $letter->approvals()->whereKey($approval->id)->firstOrFail();
            $reviewer = auth()->user();
            $stage = self::REVIEW_STAGES[$approval->step] ?? null;
            abort_unless($reviewer && self::canReview($reviewer, $approval, $letter), 403);
            abort_unless($letter->usesPublicationWorkflow() && $letter->status === $stage && $approval->status === 'Menunggu', 422);

            $approval->update([
                'status' => $approved ? ($approval->step === self::SIGNATURE_STEP ? 'Ditandatangani' : 'Disetujui') : 'Ditolak',
                'actor_name' => $reviewer->name,
                'actor_role' => $reviewer->role,
                'acted_at' => now(),
                'note' => $note,
            ]);
            $letter->update(['status' => $approved ? match ($stage) {
                'Menunggu Paraf' => 'Menunggu Persetujuan',
                'Menunggu Persetujuan' => 'Menunggu Tanda Tangan',
                'Menunggu Tanda Tangan' => 'Siap Dicatat',
            } : 'Revisi Konsep']);
            ActivityLog::record($approved ? 'letter.approval_completed' : 'letter.approval_rejected',
                $approved ? $approval->step.' selesai.' : $approval->step.' meminta revisi: '.$note,
                $approval, ['letter_id' => $letter->id]);

            return $letter;
        });
    }

    public static function suggestedNumber(Letter $letter): ?string
    {
        $date = DailyNumbering::today();

        if (DailyNumbering::applies($date)) {
            return collect(DailyNumbering::slots($letter->isDecision() ? 'sk' : 'letter', $date, $letter->unit_code, $letter->classification_code))
                ->firstWhere('status', 'Tersedia')['number'] ?? null;
        }

        if ($letter->isDecision()) {
            return self::decisionNumber($letter, $date, self::nextDecisionSequence($letter, $date));
        }

        return self::availableLegacyNumber($letter, $date);
    }

    private static function nextDecisionSequence(Letter $letter, string $date): int
    {
        return (int) DecisionLetterNumber::where('unit_code', $letter->unit_code)
            ->where('year', substr($date, 0, 4))->where('numbering_month', 0)->max('sequence') + 1;
    }

    private static function decisionNumber(Letter $letter, string $date, int $sequence): string
    {
        return DailyNumbering::format(DailyNumbering::settings()['sk'], $date, $letter->unit_code, $letter->classification_code, $sequence);
    }

    private static function availableLegacyNumber(Letter $letter, string $date): string
    {
        $sequence = LetterNumbering::settings($letter->unit_code)['next_sequence'];

        do {
            $number = LetterNumbering::nextLetterNumber($letter->unit_code, $letter->classification_code, $date, $sequence++);
        } while (Letter::where('number', $number)->exists() || DailyNumbering::issued('letter', $number));

        return $number;
    }

    public static function issue(int $id, ?string $customNumber = null): Letter
    {
        $customNumber = trim($customNumber ?? '');
        $customNumber = $customNumber === '' ? null : $customNumber;
        try {
            return DB::transaction(function () use ($id, $customNumber) {
                $letter = self::letterAt($id, 'Siap Dicatat');
                $date = DailyNumbering::today();
                $register = $letter->isDecision() ? 'sk' : 'letter';

                if (! $letter->classification_code) {
                    throw ValidationException::withMessages(['publicationAction' => 'Kode klasifikasi arsip wajib diisi sebelum penerbitan.']);
                }

                if ($customNumber !== null) {
                    if (mb_strlen($customNumber) > 100 || preg_match('/[\x00-\x1f\x7f]/', $customNumber)) {
                        throw ValidationException::withMessages(['publicationAction' => 'Masukkan nomor resmi satu baris dengan maksimal 100 karakter.']);
                    }
                    if (Letter::where('number', $customNumber)->exists() || DailyNumbering::issued($register, $customNumber)
                        || ($letter->isDecision() && DecisionLetterNumber::where('number', $customNumber)->exists())) {
                        throw ValidationException::withMessages(['publicationAction' => 'Nomor resmi sudah digunakan.']);
                    }
                }

                $record = function (string $number, ?int $sequence = null, int $month = 0) use ($letter, $date, $customNumber): Letter {
                    $letter->update([
                        'number' => $number,
                        'letter_date' => $date,
                        'status' => 'Terbit',
                        'publication' => [...$letter->publication, 'issued_at' => now()->toIso8601String(), 'issued_by' => auth()->id()],
                    ]);
                    if ($letter->isDecision()) {
                        DecisionLetterNumber::create([
                            'letter_id' => $letter->id, 'number' => $number, 'unit_code' => $letter->unit_code,
                            'classification_code' => $letter->classification_code, 'sequence' => $sequence,
                            'year' => (int) substr($date, 0, 4), 'numbering_month' => $month,
                            'decision_date' => $date, 'title' => $letter->subject, 'status' => 'Dipakai',
                            'created_by' => auth()->id(),
                        ]);
                    }
                    ActivityLog::record('letter.official_number_issued', 'Nomor resmi dicatat: '.$number, $letter, [
                        'custom_number' => $customNumber !== null,
                    ]);

                    return $letter;
                };

                if (DailyNumbering::applies($date)) {
                    return DailyNumbering::allocate($register, $date, $letter->unit_code, $letter->classification_code,
                        null, 'publicationAction', fn ($slot) => $record($slot['number'], $slot['sequence'], (int) substr($date, 5, 2)), $customNumber);
                }

                if ($letter->isDecision()) {
                    $sequence = self::nextDecisionSequence($letter, $date);

                    return $record($customNumber ?? self::decisionNumber($letter, $date, $sequence), $sequence);
                }

                AppSetting::query()->where('key', 'letter_numbering')->lockForUpdate()->first();
                $number = self::availableLegacyNumber($letter, $date);
                $record($customNumber ?? $number);
                LetterNumbering::advanceNextLetterSequence($number, $letter->unit_code);

                return $letter;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['publicationAction' => 'Nomor resmi sudah digunakan. Periksa register penomoran sebelum mencoba lagi.']);
        }
    }

    public static function recordDispatch(int $id, array $dispatch, UploadedFile $finalFile, ?UploadedFile $proof = null): Letter
    {
        $files = [];
        try {
            return DB::transaction(function () use ($id, $dispatch, $finalFile, $proof, &$files) {
                $letter = self::letterAt($id, 'Terbit');
                if ($dispatch['date'] < $letter->letter_date->toDateString() || $dispatch['date'] > DailyNumbering::today()) {
                    throw ValidationException::withMessages(['dispatchDate' => 'Tanggal pengiriman harus antara tanggal terbit dan hari ini.']);
                }

                foreach (['final_document' => $finalFile, 'dispatch_proof' => $proof] as $key => $file) {
                    if ($file) {
                        $path = $file->store('penerbitan-surat', 'local');
                        if (! $path) {
                            throw ValidationException::withMessages(['publicationAction' => 'Berkas penerbitan gagal disimpan.']);
                        }
                        $files[$key] = $path;
                    }
                }

                $letter->update([
                    'status' => 'Terkirim',
                    'publication' => [...$letter->publication, ...$files, 'dispatch' => $dispatch, 'sent_by' => auth()->id()],
                ]);
                ActivityLog::record('letter.dispatched', 'Pengiriman surat dicatat: '.$letter->number, $letter, $dispatch);

                return $letter;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete(array_values($files));

            throw $exception;
        }
    }

    public static function archive(int $id, string $location): Letter
    {
        return DB::transaction(function () use ($id, $location) {
            $letter = self::letterAt($id, 'Terkirim');
            $letter->update([
                'status' => 'Diarsipkan',
                'archive_location' => $location,
                'publication' => [...$letter->publication, 'archived_at' => now()->toIso8601String(), 'archived_by' => auth()->id()],
            ]);
            ActivityLog::record('letter.archived', 'Surat diarsipkan: '.$letter->number, $letter, ['location' => $location]);

            return $letter;
        });
    }

    public static function archiveDecision(int $id, string $location, UploadedFile $file): Letter
    {
        $path = null;
        try {
            return DB::transaction(function () use ($id, $location, $file, &$path) {
                $letter = self::letterAt($id, 'Terbit');
                abort_unless($letter->isDecision(), 422);
                $path = $file->store('penerbitan-surat', 'local');
                if (! $path) {
                    throw ValidationException::withMessages(['publicationAction' => 'Naskah final gagal disimpan.']);
                }

                $letter->update([
                    'status' => 'Diarsipkan', 'archive_location' => $location,
                    'publication' => [...$letter->publication, 'final_document' => $path,
                        'archived_at' => now()->toIso8601String(), 'archived_by' => auth()->id()],
                ]);
                ActivityLog::record('letter.archived', 'SK diarsipkan: '.$letter->number, $letter, ['location' => $location]);

                return $letter;
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }
    }

    public static function cancel(int $id, string $reason): Letter
    {
        return DB::transaction(function () use ($id, $reason) {
            $letter = self::letterAt($id, 'Terbit');
            $letter->update([
                'status' => 'Batal',
                'publication' => [...$letter->publication, 'cancellation_reason' => $reason, 'cancelled_at' => now()->toIso8601String(), 'cancelled_by' => auth()->id()],
            ]);
            DecisionLetterNumber::where('letter_id', $id)->update(['status' => 'Batal']);
            ActivityLog::record('letter.cancelled', 'Penerbitan surat dibatalkan: '.$letter->number, $letter, ['reason' => $reason]);

            return $letter;
        });
    }

    private static function letterAt(int $id, string $status): Letter
    {
        abort_unless(auth()->user()?->is_active && auth()->user()->isAdmin(), 403);
        $letter = Letter::query()->lockForUpdate()->findOrFail($id);
        if (! $letter->usesPublicationWorkflow() || $letter->status !== $status) {
            throw ValidationException::withMessages(['publicationAction' => 'Surat belum berada pada tahap yang diperlukan.']);
        }

        return $letter;
    }
}
