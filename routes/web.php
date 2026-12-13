<?php

use App\Models\ActivityLog;
use App\Models\DecisionLetterNumber;
use App\Models\Disposition;
use App\Models\Letter;
use App\Models\LetterAttachment;
use App\Support\DocumentAccess;
use App\Support\OutgoingLetterDocx;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/login', function () {
    return view('login');
})->middleware('guest')->name('login');

Route::post('/logout', function () {
    auth()->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    return redirect()->route('login');
})->middleware('auth')->name('logout');

Route::get('/downloads/esurat-android.apk', function () {
    $path = public_path('downloads/esurat-android.apk');

    abort_unless(File::exists($path), 404);

    return response()->download($path, 'esurat-android.apk', [
        'Content-Type' => 'application/vnd.android.package-archive',
    ]);
})->name('android.download');

Route::get('/', function () {
    return view('dashboard');
})->middleware('auth')->name('dashboard');

Route::get('/letters/{letter}/publication/{kind}', function (Letter $letter, string $kind) {
    abort_unless(DocumentAccess::canViewLetter(auth()->user(), $letter), 403);
    $path = $letter->publication[$kind] ?? null;
    abort_unless($path && Storage::disk('local')->exists($path), 404);

    return Storage::disk('local')->download($path);
})->whereIn('kind', ['final_document', 'dispatch_proof'])->middleware('auth')->name('letters.publication.file');

Route::get('/monitoring-nomor-surat', function () {
    abort_unless(auth()->user()?->isAdmin(), 403);

    return redirect()->route('dashboard', ['view' => 'monitoring']);
})->middleware('auth')->name('number-monitor');

Route::get('/penomoran-sk', function () {
    abort_unless(auth()->user()?->isAdmin(), 403);

    return redirect()->route('dashboard', ['view' => 'sk']);
})->middleware('auth')->name('sk-numbering');

Route::get('/tracking-surat', function () {
    return redirect()->route('dashboard', ['view' => 'pelacakan']);
})->middleware('auth')->name('tracking');

Route::get('/tugas-saya', function () {
    return redirect()->route('dashboard', ['view' => 'tugas']);
})->middleware('auth')->name('my-tasks');

Route::get('/pimpinan', function () {
    $user = auth()->user();
    abort_unless($user?->isAdmin() || $user?->isLeader() || $user?->isPersonalSecretary(), 403);

    return redirect()->route('dashboard', ['view' => 'disposisi']);
})->middleware('auth')->name('leadership');

Route::get('/kepala-bagian', function () {
    $user = auth()->user();
    abort_unless($user?->isAdmin() || $user?->isDepartmentHead() || $user?->isStaff(), 403);

    return redirect()->route('dashboard', ['view' => 'tindak-lanjut']);
})->middleware('auth')->name('department-head');

Route::get('/letters/{letter}/document', function (Letter $letter) {
    abort_unless(DocumentAccess::canViewLetter(auth()->user(), $letter), 403);
    abort_unless($letter->file_path && Storage::disk(DocumentAccess::diskForPath($letter->file_path))->exists($letter->file_path), 404);

    ActivityLog::record('document.reviewed', 'Dokumen surat direview: '.$letter->number, $letter);

    return response()->file(Storage::disk(DocumentAccess::diskForPath($letter->file_path))->path($letter->file_path));
})->middleware('auth')->name('letters.document.review');

Route::get('/letters/{letter}/document/download', function (Letter $letter) {
    abort_unless(DocumentAccess::canViewLetter(auth()->user(), $letter), 403);
    abort_unless($letter->file_path && Storage::disk(DocumentAccess::diskForPath($letter->file_path))->exists($letter->file_path), 404);

    ActivityLog::record('document.downloaded', 'Dokumen surat didownload: '.$letter->number, $letter);

    return response()->download(
        Storage::disk(DocumentAccess::diskForPath($letter->file_path))->path($letter->file_path),
        basename($letter->file_path),
    );
})->middleware('auth')->name('letters.document.download');

Route::get('/letter-attachments/{attachment}/review', function (LetterAttachment $attachment) {
    abort_unless(DocumentAccess::canViewAttachment(auth()->user(), $attachment), 403);
    abort_unless(Storage::disk(DocumentAccess::diskForPath($attachment->file_path))->exists($attachment->file_path), 404);

    ActivityLog::record('attachment.reviewed', 'Lampiran direview: '.$attachment->original_name, $attachment);

    return response()->file(Storage::disk(DocumentAccess::diskForPath($attachment->file_path))->path($attachment->file_path));
})->middleware('auth')->name('letter-attachments.review');

Route::get('/letter-attachments/{attachment}/download', function (LetterAttachment $attachment) {
    abort_unless(DocumentAccess::canViewAttachment(auth()->user(), $attachment), 403);
    abort_unless(Storage::disk(DocumentAccess::diskForPath($attachment->file_path))->exists($attachment->file_path), 404);

    ActivityLog::record('attachment.downloaded', 'Lampiran didownload: '.$attachment->original_name, $attachment);

    return response()->download(
        Storage::disk(DocumentAccess::diskForPath($attachment->file_path))->path($attachment->file_path),
        $attachment->original_name,
    );
})->middleware('auth')->name('letter-attachments.download');

Route::get('/dispositions/{disposition}/scan', function (Disposition $disposition) {
    abort_unless(DocumentAccess::canViewDispositionScan(auth()->user(), $disposition), 403);
    abort_unless($disposition->scan_path && Storage::disk(DocumentAccess::diskForPath($disposition->scan_path))->exists($disposition->scan_path), 404);

    ActivityLog::record('disposition_scan.reviewed', 'Scan disposisi direview: '.$disposition->letter?->number, $disposition);

    return response()->file(Storage::disk(DocumentAccess::diskForPath($disposition->scan_path))->path($disposition->scan_path));
})->middleware('auth')->name('dispositions.scan.review');

Route::get('/dispositions/{disposition}/scan/download', function (Disposition $disposition) {
    abort_unless(DocumentAccess::canViewDispositionScan(auth()->user(), $disposition), 403);
    abort_unless($disposition->scan_path && Storage::disk(DocumentAccess::diskForPath($disposition->scan_path))->exists($disposition->scan_path), 404);

    ActivityLog::record('disposition_scan.downloaded', 'Scan disposisi didownload: '.$disposition->letter?->number, $disposition);

    return response()->download(
        Storage::disk(DocumentAccess::diskForPath($disposition->scan_path))->path($disposition->scan_path),
        $disposition->scan_original_name ?: basename($disposition->scan_path),
    );
})->middleware('auth')->name('dispositions.scan.download');

Route::get('/decision-letter-numbers/{record}/file', function (DecisionLetterNumber $record) {
    abort_unless(auth()->user()?->isAdmin(), 403);
    $disk = Storage::disk($record->documentDisk());
    abort_unless($record->file_path && $disk->exists($record->file_path), 404);

    ActivityLog::record('sk_number.file_reviewed', 'File SK dibuka: '.$record->number, $record);

    return response()->file($disk->path($record->file_path));
})->middleware('auth')->name('sk-numbering.file.review');

Route::get('/decision-letter-numbers/{record}/file/download', function (DecisionLetterNumber $record) {
    abort_unless(auth()->user()?->isAdmin(), 403);
    $disk = Storage::disk($record->documentDisk());
    abort_unless($record->file_path && $disk->exists($record->file_path), 404);

    ActivityLog::record('sk_number.file_downloaded', 'File SK didownload: '.$record->number, $record);

    return response()->download(
        $disk->path($record->file_path),
        $record->file_original_name ?: basename($record->file_path),
    );
})->middleware('auth')->name('sk-numbering.file.download');

Route::get('/letters/{letter}/template/pdf', function (Letter $letter) {
    abort_unless(DocumentAccess::canViewLetter(auth()->user(), $letter), 403);
    abort_unless($letter->type === 'Keluar' && $letter->outgoing_body, 404);

    ActivityLog::record('letter.template_pdf_viewed', 'Template surat keluar dibuka untuk PDF: '.$letter->number, $letter);

    return view('letters.outgoing-template', [
        'letter' => $letter,
        'agency' => \App\Models\AppSetting::agency(),
    ]);
})->middleware('auth')->name('letters.template.pdf');

Route::get('/letters/{letter}/template/docx', function (Letter $letter) {
    abort_unless(DocumentAccess::canViewLetter(auth()->user(), $letter), 403);
    abort_unless($letter->type === 'Keluar' && $letter->outgoing_body, 404);

    $path = OutgoingLetterDocx::make($letter);

    ActivityLog::record('letter.template_docx_downloaded', 'Template surat keluar diexport DOCX: '.$letter->number, $letter);

    return response()->download($path, 'surat-keluar-'.str_replace(['/', '\\'], '-', $letter->number).'.docx')->deleteFileAfterSend(true);
})->middleware('auth')->name('letters.template.docx');

Route::get('/letters/export/csv', function () {
    $filters = [
        'search' => request('search', ''),
        'type' => request('type', 'Semua'),
        'unit' => request('unit', 'Semua'),
        'status' => request('status', 'Semua'),
        'urgency' => request('urgency', 'Semua'),
        'due' => request('due', 'Semua'),
        'date_from' => request('date_from', ''),
        'date_to' => request('date_to', ''),
    ];

    $letters = Letter::query()
        ->visibleTo(auth()->user())
        ->with('classification')
        ->applyDashboardFilters($filters)
        ->latest('letter_date')
        ->latest()
        ->get();

    ActivityLog::record('letters.exported', 'Daftar surat diexport ke CSV.', null, [
        'filters' => $filters,
        'total' => $letters->count(),
    ]);

    $filename = 'daftar-surat-'.now()->format('Ymd-His').'.csv';

    return response()->streamDownload(function () use ($letters) {
        $output = fopen('php://output', 'w');
        fputcsv($output, [
            'Nomor Surat',
            'Nomor Agenda',
            'Jenis',
            'Unit',
            'Kode Arsip',
            'Nama Klasifikasi',
            'Perihal',
            'Pihak Luar',
            'Tanggal Surat',
            'Tanggal Diterima',
            'Sifat',
            'Prioritas',
            'Batas Waktu',
            'Status',
        ]);

        foreach ($letters as $letter) {
            fputcsv($output, [
                $letter->number,
                $letter->agenda_number,
                $letter->type,
                $letter->unit_code,
                $letter->classification_code,
                $letter->classification?->name,
                $letter->subject,
                $letter->external_party,
                $letter->letter_date?->format('Y-m-d'),
                $letter->received_date?->format('Y-m-d'),
                $letter->nature,
                $letter->urgency,
                $letter->due_date?->format('Y-m-d'),
                $letter->status,
            ]);
        }

        fclose($output);
    }, $filename, [
        'Content-Type' => 'text/csv; charset=UTF-8',
    ]);
})->middleware('auth')->name('letters.export');

Route::get('/archive-classifications/import-template', function () {
    abort_unless(auth()->user()?->isAdmin(), 403);

    ActivityLog::record('classification.template_downloaded', 'Template import kode klasifikasi arsip didownload.');

    $path = tempnam(sys_get_temp_dir(), 'template-kode-arsip-');
    $zip = new \ZipArchive();
    $zip->open($path, \ZipArchive::OVERWRITE);

    $rows = [
        ['kode', 'nama', 'kode_induk', 'deskripsi'],
        ['000', 'Umum', '', 'Kelompok arsip umum'],
        ['000.1', 'Ketatausahaan dan Kerumahtanggaan', '000', 'Turunan dari kode 000'],
        ['000.1.2', 'Perjalanan Dinas Dalam Negeri', '000.1', 'Contoh kode klasifikasi arsip'],
    ];
    $columns = ['A', 'B', 'C', 'D'];
    $sheetRows = '';

    foreach ($rows as $rowIndex => $row) {
        $number = $rowIndex + 1;
        $sheetRows .= '<row r="'.$number.'">';
        foreach ($row as $columnIndex => $value) {
            $cell = $columns[$columnIndex].$number;
            $sheetRows .= '<c r="'.$cell.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
        }
        $sheetRows .= '</row>';
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<sheets><sheet name="Kode Arsip" sheetId="1" r:id="rId1"/></sheets>
</workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
<cols><col min="1" max="1" width="18" customWidth="1"/><col min="2" max="2" width="42" customWidth="1"/><col min="3" max="3" width="18" customWidth="1"/><col min="4" max="4" width="44" customWidth="1"/></cols>
<sheetData>'.$sheetRows.'</sheetData>
</worksheet>');
    $zip->close();

    return response()->download($path, 'template-import-kode-arsip.xlsx', [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ])->deleteFileAfterSend(true);
})->middleware('auth')->name('archive-classifications.import-template');

Route::get('/settings', function () {
    abort_unless(auth()->user()?->isAdmin(), 403);

    return redirect()->route('dashboard', ['view' => 'pengaturan', 'tab' => request('tab', 'profil')]);
})->middleware('auth')->name('settings');
