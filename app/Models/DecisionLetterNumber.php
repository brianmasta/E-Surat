<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DecisionLetterNumber extends Model
{
    protected $fillable = [
        'letter_id',
        'unit_code',
        'classification_code',
        'sequence',
        'year',
        'numbering_month',
        'number',
        'title',
        'decision_date',
        'status',
        'notes',
        'file_path',
        'file_original_name',
        'file_mime_type',
        'file_size',
        'created_by',
    ];

    protected $casts = [
        'decision_date' => 'date',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function publicationLetter(): BelongsTo
    {
        return $this->belongsTo(Letter::class, 'letter_id');
    }

    public function documentDisk(): string
    {
        return str_starts_with($this->file_path ?? '', 'file-sk-arsip/') ? 'local' : 'public';
    }
}
