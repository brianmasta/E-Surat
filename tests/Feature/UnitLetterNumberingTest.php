<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Letter;
use App\Models\User;
use App\Support\LetterNumbering;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UnitLetterNumberingTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        AppSetting::putValue('letter_units', [
            ['code' => 'UNIT-A', 'name' => 'Unit A', 'is_default' => true],
            ['code' => 'UNIT-B', 'name' => 'Unit B', 'is_default' => false],
            ['code' => 'UNIT-C', 'name' => 'Unit C', 'is_default' => false],
        ]);
        AppSetting::putValue('letter_numbering', [
            'prefix' => '800',
            'unit_code' => 'UNIT-A',
            'separator' => '/',
            'include_month' => false,
            'include_year' => false,
            'next_sequence' => 42,
        ]);
    }

    public function test_existing_units_continue_their_own_history_and_new_units_start_at_one(): void
    {
        Letter::create([
            'type' => 'Keluar', 'unit_code' => 'UNIT-B', 'number' => '800/007/UNIT-B',
            'subject' => 'Riwayat unit B', 'external_party' => 'Instansi',
            'letter_date' => now()->toDateString(), 'status' => 'Selesai',
        ]);

        $this->assertSame('800/042/UNIT-A', LetterNumbering::nextLetterNumber('UNIT-A'));
        $this->assertSame('800/008/UNIT-B', LetterNumbering::nextLetterNumber('UNIT-B'));
        $this->assertSame('800/001/UNIT-C', LetterNumbering::nextLetterNumber('UNIT-C'));
    }

    public function test_saving_an_outgoing_draft_does_not_advance_the_unit_counter(): void
    {
        Livewire::test('dashboard')
            ->call('openLetterForm', 'Keluar', 'UNIT-B')
            ->set('number', '800/050/UNIT-B')
            ->set('subject', 'Nomor lompat unit B')->set('externalParty', 'Instansi')
            ->call('saveLetter')->assertHasNoErrors();

        $this->assertSame('800/001/UNIT-B', LetterNumbering::nextLetterNumber('UNIT-B'));
        $letter = Letter::where('subject', 'Nomor lompat unit B')->firstOrFail();
        $this->assertSame('Konsep', $letter->status);
        $this->assertStringStartsWith('KONSEP-', $letter->number);
        $this->assertSame('800/042/UNIT-A', LetterNumbering::nextLetterNumber('UNIT-A'));
        $this->assertSame('800/001/UNIT-C', LetterNumbering::nextLetterNumber('UNIT-C'));

        LetterNumbering::advanceNextLetterSequence('800/003/UNIT-B', 'UNIT-B');
        $this->assertSame('800/004/UNIT-B', LetterNumbering::nextLetterNumber('UNIT-B'));

        $letter->update(['status' => 'Siap Dicatat', 'classification_code' => '000']);
        Livewire::test('dashboard')->call('openDetailModal', $letter->id)->call('issueOfficialNumber', $letter->id)
            ->assertHasNoErrors()
            ->set('cancellationReason', 'Naskah ditarik sebelum dikirim')
            ->call('cancelPublication', $letter->id)->assertHasNoErrors();
        $this->assertDatabaseHas('letters', ['id' => $letter->id, 'number' => '000/004/UNIT-B', 'status' => 'Batal']);
        $this->assertSame('800/005/UNIT-B', LetterNumbering::nextLetterNumber('UNIT-B'));
    }

    public function test_settings_can_change_each_unit_counter_independently(): void
    {
        Livewire::test('settings')
            ->call('setSettingsTab', 'nomor')
            ->assertSet('numbering.next_sequence', 42)
            ->set('numbering.next_sequence', 60)->call('saveNumbering')->assertHasNoErrors()
            ->set('numbering.unit_code', 'UNIT-B')->assertSet('numbering.next_sequence', 1)
            ->set('numbering.next_sequence', 9)->call('saveNumbering')->assertHasNoErrors()
            ->set('numbering.unit_code', 'UNIT-A')->assertSet('numbering.next_sequence', 60);

        $this->assertSame('800/060/UNIT-A', LetterNumbering::nextLetterNumber('UNIT-A'));
        $this->assertSame('800/009/UNIT-B', LetterNumbering::nextLetterNumber('UNIT-B'));
        $this->assertSame('800/001/UNIT-C', LetterNumbering::nextLetterNumber('UNIT-C'));
    }

    public function test_creating_a_new_default_unit_keeps_the_existing_units_counters(): void
    {
        Livewire::test('settings')
            ->set('unitCode', 'UNIT-D')->set('unitName', 'Unit D')->set('unitIsDefault', true)
            ->call('saveUnit')->assertHasNoErrors();

        $this->assertSame('800/001/UNIT-D', LetterNumbering::nextLetterNumber('UNIT-D'));
        $this->assertSame('800/042/UNIT-A', LetterNumbering::nextLetterNumber('UNIT-A'));

        Livewire::test('settings')->call('deleteUnit', 3);
        $this->assertSame('800/042/UNIT-A', LetterNumbering::nextLetterNumber('UNIT-A'));
        $this->assertArrayNotHasKey('UNIT-D', AppSetting::getValue('letter_numbering')['unit_sequences']);
    }

    public function test_mobile_creation_and_number_monitoring_use_independent_counters(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail(), 'sanctum');
        foreach (['UNIT-A', 'UNIT-B'] as $unit) {
            $this->postJson('/api/mobile/letters', [
                'type' => 'Keluar', 'unit_code' => $unit, 'subject' => 'Surat '.$unit,
                'external_party' => 'Instansi', 'letter_date' => now()->toDateString(),
            ])->assertCreated()->assertJsonPath('letter.status', 'Konsep')->assertJsonPath('letter.official_number', null);
        }

        $this->getJson('/api/mobile/numbering?unit_code=UNIT-A')
            ->assertOk()->assertJsonPath('numbering.next_sequence', 42);
        $this->getJson('/api/mobile/numbering?unit_code=UNIT-B')
            ->assertOk()->assertJsonPath('numbering.next_sequence', 1);

        Livewire::test('number-monitor-page')->set('unitCode', 'UNIT-B')
            ->assertSee('800/001/UNIT-B');
        $settings = Livewire::test('settings')->set('numberMonitorUnit', 'UNIT-B');
        $this->assertSame(1, $settings->instance()->numberMonitor()['next_sequence']);
    }
}
