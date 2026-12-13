<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use App\Support\WorkspaceNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_mobile_token_stops_working_when_account_is_disabled(): void
    {
        $admin = User::where('role', 'Admin Sekretariat')->firstOrFail();
        $token = $admin->createToken('uji')->plainTextToken;
        $admin->update(['is_active' => false]);

        foreach (['me', 'numbering', 'letters'] as $endpoint) {
            $this->withToken($token)->getJson('/api/mobile/'.$endpoint)->assertForbidden();
        }
    }

    public function test_staff_can_update_own_disposition_but_not_read_unassigned_restricted_letters(): void
    {
        $staff = User::where('role', 'Staf Sekretariat')->firstOrFail();
        $secretary = User::where('role', 'Sekretaris Pribadi')->firstOrFail();
        $secret = Letter::create([
            'type' => 'Masuk', 'unit_code' => 'SET-MRP', 'number' => 'ACCESS/SECRET/001',
            'subject' => 'Surat terbatas untuk uji akses', 'external_party' => 'Instansi',
            'letter_date' => now()->toDateString(), 'nature' => 'Terbatas', 'status' => 'Baru',
        ]);
        $this->actingAs($staff);
        $this->getJson('/api/mobile/numbering')->assertForbidden();
        $this->getJson('/api/mobile/letters/'.$secret->id)->assertNotFound();
        $this->get(route('letters.document.review', $secret))->assertForbidden();
        $this->actingAs($secretary)->getJson('/api/mobile/letters/'.$secret->id)->assertNotFound();
        $this->postJson('/api/mobile/letters/'.$secret->id.'/dispositions')->assertForbidden();

        $assigned = $secret->dispositions()->create([
            'sender_name' => 'Pimpinan', 'recipient_name' => $staff->name,
            'instruction' => 'Tindak lanjuti', 'status' => 'Belum Dibaca',
        ]);
        $this->actingAs($staff)->getJson('/api/mobile/letters/'.$secret->id)->assertOk();
        $this->patchJson('/api/mobile/dispositions/'.$assigned->id.'/status', ['status' => 'Selesai'])->assertOk();
        $this->postJson('/api/mobile/dispositions/'.$assigned->id.'/forward')->assertForbidden();
    }

    public function test_existing_restricted_files_can_be_moved_out_of_public_storage(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::fake('local');
        $admin = User::where('role', 'Admin Sekretariat')->firstOrFail();
        $this->actingAs($admin);
        $path = 'dokumen-surat/terbatas.pdf';
        \Illuminate\Support\Facades\Storage::disk('public')->put($path, 'isi uji');
        $letter = Letter::create([
            'type' => 'Masuk', 'unit_code' => 'SET-MRP', 'number' => 'ACCESS/FILE/001',
            'subject' => 'Dokumen uji', 'external_party' => 'Instansi', 'letter_date' => now()->toDateString(),
            'nature' => 'Rahasia', 'file_path' => $path,
        ]);

        $this->artisan('documents:protect-restricted')->assertSuccessful();
        $this->assertSame('naskah-terbatas/'.$path, $letter->fresh()->file_path);
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($path);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists('naskah-terbatas/'.$path);
        $this->get(route('letters.document.review', $letter))->assertOk();
    }

    public function test_access_settings_show_role_permissions_to_admin_only(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        $this->get('/?view=pengaturan&tab=hak-akses')->assertOk()
            ->assertSee('Tahap Penerbitan')->assertSee('Kelola Pengguna')->assertSee('Superadmin');
        $this->actingAs(User::where('role', 'Staf Sekretariat')->firstOrFail());
        $this->get('/?view=pengaturan&tab=hak-akses')->assertForbidden();
    }

    public function test_regular_admin_cannot_grant_or_edit_superadmin_access(): void
    {
        $admin = User::where('role', 'Admin Sekretariat')->firstOrFail();
        $superadmin = User::factory()->create(['role' => User::SUPERADMIN_ROLE, 'is_active' => true]);
        $this->actingAs($admin);

        Livewire::test('settings')->set('userRole', User::SUPERADMIN_ROLE)->call('saveUser')->assertForbidden();
        Livewire::test('settings')->call('editUser', $superadmin->id)->assertForbidden();
        Livewire::test('settings')->set('editingUserId', $superadmin->id)->call('saveUser')->assertForbidden();
        Livewire::test('settings')->call('toggleUser', $superadmin->id)->assertForbidden();
        Livewire::test('settings')->call('deleteUser', $superadmin->id)->assertForbidden();
    }

    protected bool $seed = true;

    public function test_admin_opens_all_features_inside_one_workspace(): void
    {
        $admin = User::where('role', 'Admin Sekretariat')->firstOrFail();
        $this->actingAs($admin);

        foreach (WorkspaceNavigation::pages($admin) as $page) {
            $response = $this->get('/?view='.$page)->assertOk()->assertSeeLivewire('workspace');
            $this->assertSame(1, substr_count($response->getContent(), 'aria-label="Menu utama"'));
        }
    }

    public function test_role_access_is_enforced_for_direct_urls_and_livewire_navigation(): void
    {
        foreach (['Pimpinan MRP', 'Sekretaris Pribadi', 'Kepala Bagian', 'Staf Sekretariat'] as $role) {
            $user = User::where('role', $role)->firstOrFail();
            $this->actingAs($user);
            $this->get('/')->assertOk()->assertSeeLivewire('workspace');
            foreach (['monitoring', 'sk', 'pengaturan'] as $page) {
                $this->get('/?view='.$page)->assertForbidden();
            }
            Livewire::test('workspace')->call('navigate', 'pengaturan')->assertForbidden();

            if ($user->isLeader() || $user->isPersonalSecretary()) {
                $this->get('/?view=disposisi')->assertOk()->assertSeeLivewire('leadership-page');
                $this->get('/?view=tindak-lanjut')->assertForbidden();
            } else {
                $this->get('/?view=tindak-lanjut')->assertOk()->assertSeeLivewire('department-head-page');
                $this->get('/?view=disposisi')->assertForbidden();
            }
        }
    }

    public function test_changing_the_public_page_property_cannot_bypass_role_checks(): void
    {
        $this->actingAs(User::where('role', 'Staf Sekretariat')->firstOrFail());
        Livewire::test('workspace')->set('activePage', 'pengaturan')->assertForbidden();
        Livewire::test('workspace')->call('createLetter', 'Keluar')->assertForbidden();
        Livewire::test('settings')->assertForbidden();
        Livewire::test('number-monitor-page')->assertForbidden();
        Livewire::test('sk-numbering-page')->assertForbidden();
    }

    public function test_child_components_recheck_permissions_after_the_role_changes(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        $settings = Livewire::test('settings');
        $this->actingAs(User::where('role', 'Staf Sekretariat')->firstOrFail());
        $settings->call('saveAgency')->assertForbidden();
    }

    public function test_department_head_only_sees_assigned_letters_in_the_dashboard_tracking_and_export(): void
    {
        $head = User::where('role', 'Kepala Bagian')->firstOrFail();
        $this->actingAs($head);
        $visible = Letter::create([
            'type' => 'Masuk', 'unit_code' => 'SET-MRP', 'number' => 'ACCESS/HEAD/001',
            'subject' => 'Surat khusus penugasan kepala bagian', 'external_party' => 'Instansi',
            'letter_date' => now()->toDateString(), 'received_date' => now()->toDateString(), 'status' => 'Baru',
        ]);
        $visible->dispositions()->create([
            'sender_name' => 'Pimpinan', 'recipient_name' => $head->name,
            'instruction' => 'Tindak lanjuti surat ini', 'status' => 'Belum Dibaca',
        ]);
        $hidden = Letter::create([
            'type' => 'Masuk', 'unit_code' => 'SET-MRP', 'number' => 'ACCESS/OTHER/002',
            'subject' => 'Surat milik bagian lain yang tidak ditugaskan', 'external_party' => 'Instansi',
            'letter_date' => now()->toDateString(), 'received_date' => now()->toDateString(), 'status' => 'Baru',
        ]);

        foreach (['surat', 'pelacakan'] as $page) {
            $this->get('/?view='.$page)->assertOk()->assertSee($visible->subject)->assertDontSee($hidden->subject)
                ->assertDontSee('navigate(\'pelacakan\')', false);
        }
        Livewire::test('dashboard')->call('openDetailModal', $visible->id)
            ->assertSee('Riwayat / Pelacakan')
            ->assertSee(route('dashboard', ['view' => 'pelacakan', 'letter' => $visible->id]));
        $this->get('/?view=pelacakan&letter='.$visible->id)->assertOk()
            ->assertSee('<h2 id="tracking-detail-title" class="mt-1 text-xl font-bold">'.$visible->number.'</h2>', false);
        $this->get('/?view=pelacakan&letter='.$hidden->id)->assertNotFound();
        Livewire::test('dashboard')->call('openDetailModal', $hidden->id)->assertNotFound();
        Livewire::test('letter-tracking-page')->call('selectLetter', $hidden->id)->assertNotFound();
        $csv = $this->get(route('letters.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString($visible->subject, $csv);
        $this->assertStringNotContainsString($hidden->subject, $csv);
    }

    public function test_staff_can_only_act_on_dispositions_addressed_to_them(): void
    {
        $staff = User::where('role', 'Staf Sekretariat')->firstOrFail();
        $this->actingAs($staff);
        $letter = Letter::where('type', 'Masuk')->firstOrFail();
        $own = $letter->dispositions()->create([
            'sender_name' => 'Kepala Bagian', 'recipient_name' => $staff->name,
            'instruction' => 'Kerjakan tugas staf ini', 'status' => 'Belum Dibaca',
        ]);
        $other = $letter->dispositions()->create([
            'sender_name' => 'Pimpinan', 'recipient_name' => 'Pengguna lain',
            'instruction' => 'Tugas milik pengguna lain', 'status' => 'Belum Dibaca',
        ]);

        Livewire::test('department-head-page')
            ->assertSee($own->instruction)->assertDontSee($other->instruction)
            ->call('updateDispositionStatus', $own->id, 'Diproses')->assertHasNoErrors();
        $this->assertSame('Diproses', $own->fresh()->status);
        Livewire::test('department-head-page')->call('updateDispositionStatus', $other->id, 'Selesai')->assertForbidden();
        Livewire::test('department-head-page')->call('openForwardModal', $own->id)->assertForbidden();
        $this->assertSame('Belum Dibaca', $other->fresh()->status);
    }

    public function test_sidebar_actions_dispatch_to_the_current_panel_or_open_the_requested_panel(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        $this->get('/')->assertOk()
            ->assertSeeInOrder(['Daftar Surat</h2>', 'Input Surat</span>'], false)
            ->assertDontSee('Input Surat Masuk')
            ->assertDontSee('Input Surat Keluar');
        Livewire::test('workspace')->call('createLetter', 'Masuk')
            ->assertDispatched('workspace-create-letter', type: 'Masuk');
        Livewire::test('workspace')->call('navigate', 'monitoring')->call('createLetter', 'Keluar')
            ->assertSet('activePage', 'surat')->assertSet('initialAction', 'Keluar');
        Livewire::test('dashboard', ['embedded' => true, 'initialAction' => 'Keluar'])
            ->assertSet('showLetterForm', true)->assertSet('type', 'Keluar');
        Livewire::test('workspace')->call('openSettings', 'pengguna')
            ->assertSet('activePage', 'pengaturan')->assertSet('settingsTab', 'pengguna')
            ->call('openSettings', 'unit')->assertDispatched('workspace-settings-tab', tab: 'unit');
    }

    public function test_legacy_pages_redirect_into_the_same_dashboard(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        $this->get('/monitoring-nomor-surat')->assertRedirect(route('dashboard', ['view' => 'monitoring']));
        $this->get('/pimpinan')->assertRedirect(route('dashboard', ['view' => 'disposisi']));
        $this->get('/settings?tab=pengguna')->assertRedirect(route('dashboard', ['view' => 'pengaturan', 'tab' => 'pengguna']));
    }

    public function test_inactive_or_unrecognized_roles_cannot_open_the_workspace(): void
    {
        $staff = User::where('role', 'Staf Sekretariat')->firstOrFail();
        $staff->update(['is_active' => false]);
        $this->actingAs($staff)->get('/')->assertForbidden();
        $staff->update(['is_active' => true, 'role' => 'Role tanpa izin']);
        $this->actingAs($staff->fresh())->get('/')->assertForbidden();
    }

    public function test_letter_pagination_does_not_conflict_with_workspace_navigation(): void
    {
        $this->actingAs(User::where('role', 'Admin Sekretariat')->firstOrFail());
        foreach (range(1, 21) as $number) {
            Letter::create([
                'type' => 'Masuk', 'unit_code' => 'SET-MRP', 'number' => 'WORKSPACE/PAGINATION/'.$number,
                'subject' => 'Surat halaman '.$number, 'external_party' => 'Instansi',
                'letter_date' => now()->toDateString(), 'received_date' => now()->toDateString(), 'status' => 'Baru',
            ]);
        }

        $this->get('/?page=2')->assertOk()->assertSeeLivewire('workspace')->assertSee('Menampilkan 11-20');
        $this->get('/?view=surat&page=2')->assertOk()->assertSee('Dasbor Persuratan')->assertSee('Menampilkan 11-20');
    }
}
