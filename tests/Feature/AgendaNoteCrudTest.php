<?php

namespace Tests\Feature;

use App\Models\Agenda;
use App\Models\Employee;
use App\Models\Room;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgendaNoteCrudTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgenda(string $type = 'rapat'): Agenda
    {
        return Agenda::factory()->create([
            'type' => $type,
            'unit_id' => Unit::factory()->create()->id,
            'event_leader_id' => Employee::factory()->create()->id,
            'room_id' => Room::factory()->create()->id,
            'event_time' => '09:00',
            'created_by' => User::factory()->create()->id,
        ]);
    }

    private function notePayload(array $overrides = []): array
    {
        return array_merge([
            'topic' => 'Topik Pembahasan',
            'decision' => 'Keputusan Rapat',
            'remarks' => 'Keterangan tambahan',
            'pj' => 'Nama PJ',
        ], $overrides);
    }

    public function test_admin_can_store_note_from_edit_page(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();

        $response = $this->actingAs($user)->post(
            route('admin.agendas.notes.store', $agenda),
            $this->notePayload(),
        );

        $response->assertRedirect(route('admin.agendas.show', $agenda));
        $this->assertDatabaseHas('agenda_notes', [
            'agenda_id' => $agenda->id,
            'topic' => 'Topik Pembahasan',
            'pj' => 'Nama PJ',
        ]);
    }

    public function test_store_note_requires_topic_decision_and_pj(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();

        $response = $this->actingAs($user)->post(
            route('admin.agendas.notes.store', $agenda),
            ['topic' => '', 'decision' => '', 'pj' => ''],
        );

        $response->assertSessionHasErrors(['topic', 'decision', 'pj']);
        $this->assertDatabaseCount('agenda_notes', 0);
    }

    public function test_store_note_rejected_for_non_rapat_agenda(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda('diklat');

        $response = $this->actingAs($user)->post(
            route('admin.agendas.notes.store', $agenda),
            $this->notePayload(),
        );

        $response->assertForbidden();
        $this->assertDatabaseCount('agenda_notes', 0);
    }

    public function test_admin_can_update_note(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();
        $note = $agenda->notes()->create($this->notePayload());

        $response = $this->actingAs($user)->put(
            route('admin.agendas.notes.update', [$agenda, $note]),
            $this->notePayload(['topic' => 'Topik Baru', 'decision' => 'Keputusan Baru']),
        );

        $response->assertRedirect(route('admin.agendas.show', $agenda));
        $this->assertDatabaseHas('agenda_notes', [
            'id' => $note->id,
            'topic' => 'Topik Baru',
            'decision' => 'Keputusan Baru',
        ]);
    }

    public function test_admin_can_destroy_note(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();
        $note = $agenda->notes()->create($this->notePayload());

        $response = $this->actingAs($user)->delete(
            route('admin.agendas.notes.destroy', [$agenda, $note]),
        );

        $response->assertRedirect(route('admin.agendas.show', $agenda));
        $this->assertDatabaseMissing('agenda_notes', ['id' => $note->id]);
    }

    public function test_destroy_note_from_other_agenda_returns_404(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();
        $otherAgenda = $this->makeAgenda();
        $note = $otherAgenda->notes()->create($this->notePayload());

        $response = $this->actingAs($user)->delete(
            route('admin.agendas.notes.destroy', [$agenda, $note]),
        );

        $response->assertNotFound();
        $this->assertDatabaseHas('agenda_notes', ['id' => $note->id]);
    }

    public function test_note_crud_available_without_agendas_manage_permission(): void
    {
        $user = User::factory()->create();
        $user->roles()->detach();
        $agenda = $this->makeAgenda();

        // Selama halaman detail agenda bisa diakses, notulensi bisa dikelola.
        $this->actingAs($user)
            ->post(route('admin.agendas.notes.store', $agenda), $this->notePayload())
            ->assertRedirect(route('admin.agendas.show', $agenda));

        $note = $agenda->notes()->firstOrFail();

        $this->actingAs($user)
            ->put(route('admin.agendas.notes.update', [$agenda, $note]), $this->notePayload(['topic' => 'Diubah']))
            ->assertRedirect(route('admin.agendas.show', $agenda));

        $this->assertDatabaseHas('agenda_notes', ['id' => $note->id, 'topic' => 'Diubah']);

        $this->actingAs($user)
            ->delete(route('admin.agendas.notes.destroy', [$agenda, $note]))
            ->assertRedirect(route('admin.agendas.show', $agenda));

        $this->assertDatabaseMissing('agenda_notes', ['id' => $note->id]);
    }

    public function test_note_crud_available_even_when_unit_differs(): void
    {
        $user = User::factory()->create();
        $user->roles()->detach();

        $otherUnit = Unit::factory()->create();
        Employee::factory()->create(['user_id' => $user->id, 'unit_id' => $otherUnit->id]);

        $agenda = $this->makeAgenda();

        $this->actingAs($user)
            ->post(route('admin.agendas.notes.store', $agenda), $this->notePayload())
            ->assertRedirect(route('admin.agendas.show', $agenda));

        $this->assertDatabaseCount('agenda_notes', 1);
    }

    public function test_note_crud_has_no_time_restriction(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();

        // Agenda masa lalu dan masa depan sama-sama boleh dikelola dari admin.
        foreach ([now()->subYear(), now()->addYear()] as $date) {
            $agenda->update(['event_date' => $date]);

            $this->actingAs($user)
                ->post(route('admin.agendas.notes.store', $agenda), $this->notePayload(['topic' => 'Topik '.$date->year]))
                ->assertRedirect(route('admin.agendas.show', $agenda));
        }

        $this->assertDatabaseCount('agenda_notes', 2);
    }

    public function test_show_page_shows_notulensi_section_with_forms(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();
        $agenda->notes()->create($this->notePayload(['topic' => 'Topik Tampil']));

        $response = $this->actingAs($user)->get(route('admin.agendas.show', $agenda));

        $response->assertOk();
        $response->assertSee('Notulensi Rapat');
        $response->assertSee('Tambah Notulensi');
        $response->assertSee('Topik Tampil');
        $response->assertSee(route('admin.agendas.notes.store', $agenda), false);
    }

    public function test_show_page_renders_notulensi_form_for_user_without_any_role(): void
    {
        $user = User::factory()->create();
        $user->roles()->detach();
        $agenda = $this->makeAgenda();

        $response = $this->actingAs($user)->get(route('admin.agendas.show', $agenda));

        $response->assertOk();
        $response->assertSee('Tambah Notulensi');
        $response->assertSee(route('admin.agendas.notes.store', $agenda), false);
    }

    public function test_show_page_hides_notulensi_section_for_non_rapat(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda('diklat');

        $response = $this->actingAs($user)->get(route('admin.agendas.show', $agenda));

        $response->assertOk();
        $response->assertDontSee('Tambah Notulensi');
        $response->assertDontSee(route('admin.agendas.notes.store', $agenda), false);
    }

    public function test_edit_page_does_not_contain_notulensi_section(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();

        $response = $this->actingAs($user)->get(route('admin.agendas.edit', $agenda));

        $response->assertOk();
        $response->assertDontSee('Tambah Notulensi');
        $response->assertDontSee(route('admin.agendas.notes.store', $agenda), false);
    }

    public function test_show_page_notes_section_matches_public_note_page(): void
    {
        $user = User::factory()->create();
        $agenda = $this->makeAgenda();
        $agenda->update(['event_date' => today()]);
        $agenda->notes()->create($this->notePayload(['topic' => 'Topik Sama']));

        $admin = $this->actingAs($user)->get(route('admin.agendas.show', $agenda))->getContent();
        $public = $this->get(route('agenda.note.index', $agenda))->getContent();

        $normalize = function (string $html) use ($agenda): string {
            $start = strpos($html, '<section id="note-form-section"');
            $this->assertNotFalse($start, 'Section notulensi tidak ditemukan.');
            $end = strpos($html, '</section>', $start) + strlen('</section>');

            $section = substr($html, $start, $end - $start);

            $section = str_replace([
                route('admin.agendas.notes.store', $agenda),
                route('admin.agendas.notes.update', [$agenda, '__NOTE__']),
                route('agenda.note.store', $agenda),
                route('agenda.note.update', [$agenda, '__NOTE__']),
            ], '/NOTES', $section);

            // Token CSRF & id note bisa berbeda antar request.
            $section = preg_replace('/value="[A-Za-z0-9]{40}"/', 'value="TOKEN"', $section);
            $section = preg_replace('/note-form-\d+/', 'note-form-ID', $section);
            $section = preg_replace('/data-note-id="\d+"/', 'data-note-id="ID"', $section);
            $section = preg_replace('/startEdit\(\d+\)/', 'startEdit(ID)', $section);
            $section = preg_replace('/saveEdit\(\d+\)/', 'saveEdit(ID)', $section);
            $section = preg_replace('/editingId !== \d+/', 'editingId !== ID', $section);
            $section = preg_replace('/editingId === \d+/', 'editingId === ID', $section);

            return trim(preg_replace('/\s+/', ' ', $section));
        };

        $this->assertSame($normalize($public), $normalize($admin));
    }
}
