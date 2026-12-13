<?php

namespace App\Support;

use App\Models\Disposition;
use App\Models\Letter;
use App\Models\LetterAttachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class DocumentAccess
{
    public const PRIVATE_PREFIX = 'naskah-terbatas/';

    public static function diskForPath(?string $path): string
    {
        return str_starts_with($path ?? '', self::PRIVATE_PREFIX) ? 'local' : 'public';
    }

    public static function store(UploadedFile $file, string $folder, ?string $nature): string
    {
        $private = in_array($nature, Letter::RESTRICTED_NATURES, true);
        $path = $file->store($private ? self::PRIVATE_PREFIX.$folder : $folder, $private ? 'local' : 'public');
        abort_unless($path, 500, 'Berkas gagal disimpan.');

        return $path;
    }

    public static function protectExistingFile(Model $record, string $column): bool
    {
        $path = $record->{$column};
        if (! $path || ! preg_match('#\A(?:dokumen-surat|lampiran-surat|file-disposisi)/[a-zA-Z0-9_.-]+\z#', $path)
            || str_contains($path, '..')) {
            return false;
        }

        $public = Storage::disk('public');
        $private = Storage::disk('local');
        if (! $public->exists($path)) {
            return false;
        }
        $target = self::PRIVATE_PREFIX.$path;
        $stream = $public->readStream($path);
        if (! is_resource($stream)) {
            return false;
        }
        try {
            if (! $private->writeStream($target, $stream) || $private->size($target) !== $public->size($path)) {
                return false;
            }
        } finally {
            fclose($stream);
        }

        // Dispositions submitted together can share the same scan.
        $record->newQuery()->where($column, $path)->update([$column => $target]);

        if ($public->delete($path)) {
            return true;
        }

        $record->newQuery()->where($column, $target)->update([$column => $path]);

        return false;
    }

    public static function canCreateDisposition(?User $user): bool
    {
        return $user?->is_active && ($user->isAdmin() || $user->isLeader() || $user->isPersonalSecretary());
    }

    public static function canActOnDisposition(?User $user, ?Disposition $disposition): bool
    {
        return $user?->is_active && $disposition
            && ($user->isAdmin() || $user->isLeader()
                || (($user->isDepartmentHead() || $user->isStaff()) && $disposition->recipient_name === $user->name));
    }

    public static function canForwardDisposition(?User $user, ?Disposition $disposition): bool
    {
        return ! $user?->isStaff() && self::canActOnDisposition($user, $disposition);
    }

    public static function canViewLetter(?User $user, Letter $letter): bool
    {
        return Letter::visibleTo($user)->whereKey($letter->id)->exists();
    }

    public static function canViewAttachment(?User $user, LetterAttachment $attachment): bool
    {
        $letter = $attachment->letter;

        return $letter instanceof Letter && self::canViewLetter($user, $letter);
    }

    public static function canViewDispositionScan(?User $user, Disposition $disposition): bool
    {
        if (! $user?->is_active || ($disposition->letter && ! self::canViewLetter($user, $disposition->letter))) {
            return false;
        }

        if ($user->isAdmin() || $user->isStaff() || $user->isLeader() || $user->isPersonalSecretary()) {
            return true;
        }

        if (! $user->isDepartmentHead()) {
            return false;
        }

        if ($disposition->recipient_name === $user->name || $disposition->sender_name === $user->name) {
            return true;
        }

        return Disposition::query()
            ->where(function ($query) use ($disposition) {
                $query
                    ->where('parent_id', $disposition->id)
                    ->orWhere('id', $disposition->parent_id);
            })
            ->where(function ($query) use ($user) {
                $query
                    ->where('recipient_name', $user->name)
                    ->orWhere('sender_name', $user->name);
            })
            ->exists();
    }
}
