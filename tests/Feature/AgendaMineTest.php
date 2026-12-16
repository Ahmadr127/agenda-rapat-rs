<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Employee;
use App\Models\Room;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgendaMineTest extends TestCase
{
    use RefreshDatabase;

    private function userWithEmployee(): array
    {
        $user = User::factory()->create();
        $employee = Employee::factory()->create(['user_id' => $user->id]);

        return [$user, $employee];
    }

    private function makeAgenda(array $attrs = []): Agenda
    {
        return Agenda::factory()->create(array_merge([
            'unit_id' => Unit::factory()->create()->id,
            'event_leader_id' => Employee::factory()->create()->id,
            'room_id' => Room::factory()->create()->id,
            'event_time' => '09:00',
        ], $attrs));
    }

    public function test_mine_lists_agendas_created_by_user(): void
    {
        [$user] = $this->userWithEmployee();
        $agenda = $this->makeAgenda(['created_by' => $user->id, 'title' => 'Rapat Saya Buat']);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertOk();
        $response->assertSee('Rapat Saya Buat');
        $response->assertSee('Saya Buat');
    }

    public function test_mine_lists_agendas_user_attended(): void
    {
        [$user, $employee] = $this->userWithEmployee();

        $agenda = $this->makeAgenda(['title' => 'Rapat Saya Hadiri']);
        $agenda->employees()->attach($employee->id, [
            'signature_image_path' => 'signatures/ttd.png',
        ]);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertOk();
        $response->assertSee('Rapat Saya Hadiri');
        $response->assertSee('Saya Hadiri');
    }

    public function test_mine_does_not_list_agenda_without_attendance_signature(): void
    {
        [$user, $employee] = $this->userWithEmployee();

        $agenda = $this->makeAgenda(['title' => 'Rapat Belum Hadir']);
        // Terdaftar sebagai anggota, tetapi belum menandatangani kehadiran.
        $agenda->employees()->attach($employee->id);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertOk();
        $response->assertDontSee('Rapat Belum Hadir');
    }

    public function test_mine_excludes_unrelated_agendas(): void
    {
        [$user] = $this->userWithEmployee();

        $this->makeAgenda(['title' => 'Rapat Orang Lain', 'created_by' => User::factory()->create()->id]);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertOk();
        $response->assertDontSee('Rapat Orang Lain');
    }

    public function test_mine_filter_created_only(): void
    {
        [$user, $employee] = $this->userWithEmployee();

        $created = $this->makeAgenda(['created_by' => $user->id, 'title' => 'Rapat Buatan Saya']);
        $attended = $this->makeAgenda(['title' => 'Rapat Hadir Saja']);
        $attended->employees()->attach($employee->id, [
            'signature_image_path' => 'signatures/ttd.png',
        ]);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine', ['relation' => 'created']));

        $response->assertOk();
        $response->assertSee($created->title);
        $response->assertDontSee($attended->title);
    }

    public function test_mine_filter_attended_only(): void
    {
        [$user, $employee] = $this->userWithEmployee();

        $created = $this->makeAgenda(['created_by' => $user->id, 'title' => 'Rapat Buatan Saya']);
        $attended = $this->makeAgenda(['title' => 'Rapat Hadir Saja']);
        $attended->employees()->attach($employee->id, [
            'signature_image_path' => 'signatures/ttd.png',
        ]);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine', ['relation' => 'attended']));

        $response->assertOk();
        $response->assertSee($attended->title);
        $response->assertDontSee($created->title);
    }

    public function test_mine_without_employee_only_shows_created_agendas(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda(['created_by' => $user->id, 'title' => 'Rapat Tanpa Pegawai']);

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertOk();
        $response->assertSee($agenda->title);
    }

    public function test_mine_requires_agendas_mine_permission(): void
    {
        $user = User::factory()->create();
        $user->roles()->detach();

        $response = $this->actingAs($user)->get(route('admin.agendas.mine'));

        $response->assertForbidden();
    }
}
