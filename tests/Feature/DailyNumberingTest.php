<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Letter;
use App\Models\User;
use App\Support\DailyNumbering;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class DailyNumberingTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(8, 0));
        AppSetting::putValue('daily_numbering', [
            'starts_on' => '2026-12-01',
            'annual_from_year' => 2027,
            'letter' => DailyNumbering::DEFAULT_FORMAT,
            'sk' => '{kode_klasifikasi}/{urut}/{kode_unit}/{bulan}/{tahun}',
        ]);
    }

    public function test_slots_follow_the_document_date_and_are_independent_per_register_and_unit(): void
    {
        $letter = DailyNumbering::allocate('letter', '2026-12-10', 'SEK', '800', null, 'date', fn ($slot) => $slot);
        $second = DailyNumbering::allocate('letter', '2026-12-10', 'SEK', '800', null, 'date', fn ($slot) => $slot);
        $sk = DailyNumbering::allocate('sk', '2026-12-10', 'SEK', 'SK', null, 'date', fn ($slot) => $slot);

        $this->assertSame('019/800/SEK/XII/2026', $letter['number']);
        $this->assertSame(20, $second['sequence']);
        $this->assertSame('SK/019/SEK/12/2026', $sk['number']);
        $this->assertSame('Tersedia', DailyNumbering::slots('letter', '2026-12-10', 'UNIT', '800')[0]['status']);
        $this->assertSame('Terlewati', DailyNumbering::slots('letter', '2026-12-09', 'SEK', '800')[0]['status']);
        $this->assertSame(1, DailyNumbering::slots('letter', '2027-01-01', 'SEK', '800')[0]['sequence']);

        $this->expectException(ValidationException::class);
        DailyNumbering::allocate('letter', '2026-12-10', 'SEK', '800', null, 'date', fn ($slot) => $slot);
    }

    public function test_admin_can_open_daily_forms_settings_and_monitoring(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());

        $this->get('/?view=monitoring')->assertOk()->assertSee('Kalender Nomor Surat');
        $this->get('/?view=sk&decision_date=2026-12-10&slot=19')->assertOk()->assertSee('Pilih slot pertama');
        $this->get('/?view=pengaturan&tab=nomor')->assertOk()->assertSee('Penomoran Dua Slot per Tanggal');
        $this->get('/?create=Keluar&letter_date=2026-12-10')->assertOk()->assertSee('Simpan Konsep');

        \Livewire\Livewire::test('settings')
            ->set('dailyNumbering.letter', '{urut}/{kode_unit}/{bulan}/{tahun}')
            ->call('saveDailyNumbering')->assertHasNoErrors();
        $this->assertSame(2027, DailyNumbering::settings()['annual_from_year']);
    }

    public function test_annual_sequence_continues_through_months_and_resets_on_january_first(): void
    {
        $this->assertSame(61, DailyNumbering::slots('letter', '2026-12-31', 'SEK', '800')[0]['sequence']);
        $this->assertSame(63, DailyNumbering::slots('letter', '2027-02-01', 'SEK', '800')[0]['sequence']);
        $this->assertSame(730, DailyNumbering::slots('letter', '2027-12-31', 'SEK', '800')[1]['sequence']);

        $this->travelTo(now()->setDate(2028, 12, 31)->setTime(8, 0));
        $slot = DailyNumbering::allocate('sk', '2028-12-31', 'SEK', 'SK', 732, 'date', fn ($slot) => $slot);
        $this->assertSame('SK/732/SEK/12/2028', $slot['number']);
        $this->assertDatabaseHas('daily_number_slots', ['sequence' => 732, 'document_date' => '2028-12-31']);

        $calendar = DailyNumbering::calendarSlots('sk', ['2028-12-31', '2029-01-01'], ['SEK']);
        $this->assertSame([731, 732], $calendar['2028-12-31']->pluck('sequence')->all());
        $this->assertSame([1, 2], $calendar['2029-01-01']->pluck('sequence')->all());
        $this->assertSame('SK/001/SEK/01/2029', $calendar['2029-01-01'][0]['number']);
    }

    public function test_monitoring_orders_outgoing_letters_by_date_then_number(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        $unit = AppSetting::defaultLetterUnitCode();

        foreach ([
            ['01/LATER', '2026-12-09', 'Keluar'],
            ['10/SAME-DAY', '2026-12-08', 'Keluar'],
            ['02/SAME-DAY', '2026-12-08', 'Keluar'],
            ['00/INCOMING', '2026-12-08', 'Masuk'],
        ] as [$number, $date, $type]) {
            Letter::create([
                'number' => $number,
                'letter_date' => $date,
                'type' => $type,
                'unit_code' => $unit,
                'subject' => 'Surat uji monitoring',
                'external_party' => 'Penerima',
            ]);
        }

        $this->get('/?view=monitoring&monitorCalendarPage=12')->assertOk()
            ->assertSeeInOrder(['No</th>', 'Tanggal</th>', 'Nomor</th>', 'Status</th>', 'rowspan="2"', '02/SAME-DAY', '10/SAME-DAY', '01/LATER'], false)
            ->assertDontSee('00/INCOMING');
    }

    public function test_monitoring_shows_one_calendar_month_per_page_with_continuous_row_numbers(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        AppSetting::putValue('letter_units', [
            ['code' => 'UNIT01', 'name' => 'Unit 1', 'is_default' => true],
        ]);
        $this->travelTo(now()->setDate(2026, 12, 1));
        DailyNumbering::allocate('letter', '2026-12-01', 'UNIT01', '800', null, 'date', fn ($slot) => $slot);

        \Livewire\Livewire::test('number-monitor-page')
            ->assertSee('1-Jan-26')
            ->assertSee('31-Jan-26')
            ->assertDontSee('1-Feb-26')
            ->call('setPage', 2, 'monitorCalendarPage')
            ->assertSee('1-Feb-26')
            ->assertSee('>32</td>', false)
            ->assertSee('28-Feb-26')
            ->assertDontSee('1-Mar-26')
            ->call('setPage', 12, 'monitorCalendarPage')
            ->assertSee('001/800/UNIT01/XII/2026')
            ->assertSee('002/800/UNIT01/XII/2026')
            ->assertSee('Terpakai')
            ->assertSee('Belum')
            ->assertSee('31-Des-26')
            ->assertSee('>365</td>', false)
            ->assertSee('062/800/UNIT01/XII/2026')
            ->set('year', 2028)
            ->assertSee('1-Jan-28')
            ->assertDontSee('31-Des-28')
            ->call('setPage', 2, 'monitorCalendarPage')
            ->assertSee('29-Feb-28')
            ->assertSee('120/800/UNIT01/II/2028')
            ->assertDontSee('121/800/UNIT01/II/2028')
            ->call('setPage', 12, 'monitorCalendarPage')
            ->assertSee('>366</td>', false)
            ->set('year', 2027)
            ->call('setPage', 2, 'monitorCalendarPage')
            ->assertDontSee('29-Feb-27')
            ->assertSee('118/800/UNIT01/II/2027')
            ->assertDontSee('119/800/UNIT01/II/2027')
            ->set('year', 2025)
            ->assertSee('1-Jan-25')
            ->assertSee('Belum')
            ->call('setPage', 12, 'monitorCalendarPage')
            ->assertSee('31-Des-25');
    }

    public function test_android_issues_from_the_same_register_slots_and_preserves_cancelled_sk(): void
    {
        $admin = User::where('role', 'Admin Sekretariat')->firstOrFail();
        $head = User::where('role', 'Kepala Bagian')->firstOrFail();
        $leader = User::where('role', 'Pimpinan MRP')->firstOrFail();
        $this->actingAs($admin);
        Storage::fake('local');
        $unit = AppSetting::defaultLetterUnitCode();

        $id = $this->postJson('/api/mobile/letters', [
            'type' => 'Keluar', 'unit_code' => $unit, 'subject' => 'Surat uji',
            'classification_code' => '000',
            'external_party' => 'Penerima', 'letter_date' => '2026-12-10',
        ])->assertCreated()->assertJsonPath('letter.status', 'Konsep')
            ->assertJsonPath('letter.official_number', null)->json('letter.id');
        $this->postJson("/api/mobile/letters/$id/publication/issue")->assertUnprocessable();
        $this->getJson('/api/mobile/numbering?letter_date=2026-12-10')
            ->assertOk()->assertJsonPath('numbering.next_sequence', 19);

        $otherHead = User::factory()->create(['role' => 'Kepala Bagian', 'is_active' => true]);
        $this->postJson("/api/mobile/letters/$id/approvals/start", ['reviewer_id' => $head->id])->assertOk();
        [$review, $approval, $signature] = Letter::findOrFail($id)->approvals()->pluck('id')->all();
        $this->assertFalse(\App\Support\TaskInbox::pendingApprovals($leader)->contains('id', $signature));
        $this->postJson("/api/mobile/approvals/$review/approve")->assertForbidden();
        $this->actingAs($otherHead)->getJson("/api/mobile/letters/$id")->assertNotFound();
        $this->postJson("/api/mobile/approvals/$review/approve")->assertForbidden();
        $this->assertFalse(\App\Support\TaskInbox::pendingApprovals($otherHead)->contains('id', $review));
        $this->actingAs($head)->get('/?detail='.$id)->assertOk()->assertSee('Paraf Konsep');
        $this->postJson("/api/mobile/approvals/$review/reject", ['note' => 'Perbaiki perihal'])->assertOk()
            ->assertJsonPath('letter.status', 'Revisi Konsep');
        $this->actingAs($admin)->postJson("/api/mobile/letters/$id/approvals/start")->assertOk();
        $this->actingAs($head)->postJson("/api/mobile/approvals/$review/approve")->assertOk();
        $this->actingAs($leader)->postJson("/api/mobile/approvals/$approval/approve")->assertOk();
        $this->assertTrue(\App\Support\TaskInbox::pendingApprovals($leader)->contains('id', $signature));
        $this->postJson("/api/mobile/approvals/$signature/approve")->assertUnprocessable();
        \Livewire\Livewire::test('dashboard')->call('openDetailModal', $id)
            ->assertSee('wire:click="approveLetterStep('.$signature.')"', false)
            ->call('approveLetterStep', $signature)->assertHasNoErrors();
        $this->assertSame('Siap Dicatat', Letter::findOrFail($id)->status);
        $this->postJson("/api/mobile/letters/$id/publication/issue")->assertForbidden();
        $this->actingAs($admin)->get('/?publication=ready')->assertOk()->assertSee('Surat uji');
        $existingNumber = Letter::whereKeyNot($id)->value('number');
        \Livewire\Livewire::test('dashboard')->call('openDetailModal', $id)
            ->assertSee('Catat Nomor Resmi')
            ->call('fillSuggestedOfficialNumber', $id)->assertSet('officialNumber', '019/000/'.$unit.'/XII/2026')
            ->set('officialNumber', $existingNumber)
            ->call('issueOfficialNumber', $id)->assertHasErrors('publicationAction')
            ->set('officialNumber', '019/KUSTOM/'.$unit.'/XII/2026')
            ->call('issueOfficialNumber', $id)->assertHasNoErrors();
        $this->assertDatabaseHas('letters', ['id' => $id, 'number' => '019/KUSTOM/'.$unit.'/XII/2026']);
        $this->assertDatabaseHas('daily_number_slots', ['sequence' => 19, 'number' => '019/KUSTOM/'.$unit.'/XII/2026']);
        $this->postJson("/api/mobile/letters/$id/publication/issue")->assertUnprocessable();
        $this->post("/api/mobile/letters/$id/publication/dispatch", [
            'date' => '2026-12-10', 'recipient' => 'Penerima', 'method' => 'Kurir',
            'final_document' => UploadedFile::fake()->create('naskah-final.pdf', 32, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('letter.status', 'Terkirim');
        $this->postJson("/api/mobile/letters/$id/publication/archive", ['location' => 'Rak A'])->assertOk()
            ->assertJsonPath('letter.status', 'Diarsipkan');
        $this->get(route('letters.publication.file', [$id, 'final_document']))->assertOk();
        $this->get('/?view=pelacakan&letter='.$id)->assertOk()->assertSee('Surat diarsipkan');

        $this->getJson('/api/mobile/numbering?letter_date=2026-12-10')
            ->assertOk()->assertJsonPath('numbering.slots.0.status', 'Terpakai')
            ->assertJsonPath('numbering.next_sequence', 20);

        $payload = [
            'unit_code' => $unit, 'classification_code' => 'SK', 'year' => 2026,
            'title' => 'SK uji', 'decision_date' => '2026-12-10', 'status' => 'Dipakai',
        ];
        $record = $this->postJson('/api/mobile/sk-numbers', $payload)
            ->assertCreated()->assertJsonPath('record.sequence', 19)->json('record');

        $this->deleteJson('/api/mobile/sk-numbers/'.$record['id'])->assertOk();
        $this->assertDatabaseHas('decision_letter_numbers', ['id' => $record['id'], 'status' => 'Batal', 'numbering_month' => 12]);
        $this->postJson('/api/mobile/sk-numbers', $payload)->assertCreated()->assertJsonPath('record.sequence', 20);
        $this->postJson('/api/mobile/sk-numbers', $payload)->assertUnprocessable()->assertJsonValidationErrors('sequence');
    }

    public function test_slot_is_released_when_document_save_fails(): void
    {
        try {
            DailyNumbering::allocate('letter', '2026-12-10', 'SEK', '800', null, 'date', function () {
                throw new RuntimeException('Save failed');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Save failed', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('daily_number_slots')->count());
    }

    public function test_superadmin_can_run_all_publication_steps_but_cannot_skip_a_step(): void
    {
        $user = User::factory()->create(['role' => 'Staf Sekretariat', 'is_active' => true]);
        $this->artisan('users:promote-superadmin', ['email' => $user->email])->assertSuccessful();
        $this->actingAs($user->fresh());

        $id = $this->postJson('/api/mobile/letters', [
            'type' => 'Keluar',
            'classification_code' => '000',
            'subject' => 'Surat uji Superadmin',
            'external_party' => 'Penerima',
            'letter_date' => '2026-12-10',
        ])->assertCreated()->json('letter.id');

        $this->postJson("/api/mobile/letters/$id/approvals/start")->assertOk();
        [$review, $approval, $signature] = Letter::findOrFail($id)->approvals()->pluck('id')->all();
        $this->postJson("/api/mobile/approvals/$signature/approve", ['signed_paper_confirmed' => true])->assertForbidden();
        $this->assertTrue(\App\Support\TaskInbox::pendingApprovals($user->fresh())->contains('id', $review));

        foreach ([$review, $approval, $signature] as $step) {
            \Livewire\Livewire::test('dashboard')->call('openDetailModal', $id)
                ->assertSee('wire:click="approveLetterStep('.$step.')"', false)
                ->call('approveLetterStep', $step)->assertHasNoErrors();
            $this->assertDatabaseHas('letter_approvals', ['id' => $step, 'actor_role' => User::SUPERADMIN_ROLE, 'actor_name' => $user->name]);
        }

        $this->postJson("/api/mobile/letters/$id/publication/issue")->assertOk()->assertJsonPath('letter.status', 'Terbit');
    }

    public function test_sk_draft_is_issued_in_its_own_register_and_can_be_archived_directly(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::SUPERADMIN_ROLE, 'is_active' => true]));
        Storage::fake('local');
        \Livewire\Livewire::withQueryParams(['create' => 'SK'])->test('dashboard')
            ->assertSet('draftRegister', 'sk')->assertDontSee('Tujuan Surat')->set('subject', 'SK panitia')
            ->set('classificationCode', '000')->call('saveLetter')->assertHasNoErrors();
        $letter = Letter::where('subject', 'SK panitia')->firstOrFail();
        $this->assertTrue($letter->isDecision());
        $this->assertSame('', $letter->external_party);
        $this->assertDatabaseMissing('decision_letter_numbers', ['letter_id' => $letter->id]);
        $this->get('/?view=sk')->assertOk()->assertSee('SK dalam Proses')->assertSee('SK panitia');

        $this->postJson("/api/mobile/letters/{$letter->id}/approvals/start")->assertOk();
        foreach ($letter->approvals()->pluck('id') as $step) {
            $this->postJson("/api/mobile/approvals/$step/approve", ['signed_paper_confirmed' => true])->assertOk();
        }
        $this->postJson("/api/mobile/letters/{$letter->id}/publication/issue", ['official_number' => 'SK/019/UJI'])
            ->assertOk()->assertJsonPath('letter.register', 'sk');
        $this->assertDatabaseHas('decision_letter_numbers', ['letter_id' => $letter->id, 'number' => 'SK/019/UJI']);
        $this->assertDatabaseHas('daily_number_slots', ['register' => 'sk', 'number' => 'SK/019/UJI']);

        $this->post("/api/mobile/letters/{$letter->id}/publication/archive", [
            'location' => 'Register SK',
            'final_document' => UploadedFile::fake()->create('sk-final.pdf', 32, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('letter.status', 'Diarsipkan');
        $this->get('/?view=sk')->assertOk()->assertSee('SK/019/UJI')->assertSee('Diarsipkan');
    }

    public function test_issued_sk_import_keeps_the_original_number_and_final_file_after_cancellation(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        Storage::fake('local');
        $unit = AppSetting::defaultLetterUnitCode();
        $register = \Livewire\Livewire::test('sk-numbering-page')->set('showArchiveImport', true)
            ->set('originalNumber', 'SK/ARSIP/2025')->set('originalDate', '2025-07-15')
            ->set('originalTitle', 'Keputusan lama')->set('originalClassification', '000')
            ->set('originalFile', UploadedFile::fake()->create('sk-asli.pdf', 24, 'application/pdf'))
            ->call('importIssuedDecision')->assertHasNoErrors()->assertSet('year', 2025);
        $record = \App\Models\DecisionLetterNumber::where('number', 'SK/ARSIP/2025')->firstOrFail();
        $this->assertSame($unit, $record->unit_code);
        $this->get(route('sk-numbering.file.download', $record))->assertOk();
        $register->set('cancelReason', 'Dicabut oleh penerbit')->call('cancelRecordedDecision', $record->id)->assertHasNoErrors();
        $this->assertSame('Batal', $record->fresh()->status);
        Storage::disk('local')->assertExists($record->file_path);
    }
}
