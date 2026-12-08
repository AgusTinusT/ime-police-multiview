<?php

namespace Tests\Feature;

use App\Models\TimestampNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TimestampNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_timestamp_notes_api(): void
    {
        $this->getJson('/api/v1/timestamp-notes')->assertStatus(401);

        $this->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 42,
            'note' => 'Test note',
        ])->assertStatus(401);
    }

    public function test_regular_user_cannot_use_timestamp_notes_api_but_clips_and_admin_can(): void
    {
        $regularUser = User::factory()->create(['role' => 'user']);
        $clipsUser = User::factory()->create(['role' => 'clips']);
        $adminUser = User::factory()->create(['role' => 'admin']);

        $this->actingAs($regularUser)->getJson('/api/v1/timestamp-notes')->assertStatus(403);
        $this->actingAs($regularUser)->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 42,
            'note' => 'Blocked',
        ])->assertStatus(403);

        $this->actingAs($clipsUser)->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 42,
            'note' => 'Clipper mark',
        ])->assertStatus(201);

        $this->actingAs($adminUser)->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 84,
            'note' => 'Admin mark',
        ])->assertStatus(201)
            ->assertJsonPath('video_count', 1)
            ->assertJsonPath('total_count', 1);
    }

    public function test_user_can_create_and_count_personal_timestamp_notes(): void
    {
        $user = User::factory()->create(['role' => 'clips']);
        $otherUser = User::factory()->create(['role' => 'admin']);

        TimestampNote::create([
            'user_id' => $user->id,
            'video_id' => 'AAAAAAAAAAA',
            'timestamp_seconds' => 10,
            'note' => 'Video lain',
        ]);

        TimestampNote::create([
            'user_id' => $otherUser->id,
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 25,
            'note' => 'Catatan user lain',
        ]);

        $response = $this->actingAs($user)->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 125,
            'note' => 'Pengejaran di Vinewood',
            'video_title' => 'Patroli Malam',
            'officer_name' => 'Officer Budi',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('note.video_id', 'dQw4w9WgXcQ')
            ->assertJsonPath('note.timestamp_seconds', 125)
            ->assertJsonPath('note.note', 'Pengejaran di Vinewood')
            ->assertJsonPath('video_count', 1)
            ->assertJsonPath('total_count', 2);

        $this->actingAs($user)
            ->getJson('/api/v1/timestamp-notes?video_id=dQw4w9WgXcQ')
            ->assertStatus(200)
            ->assertJsonCount(1, 'notes')
            ->assertJsonPath('video_count', 1)
            ->assertJsonPath('total_count', 2);

        $this->actingAs($user)
            ->getJson('/api/v1/timestamp-notes')
            ->assertStatus(200)
            ->assertJsonCount(2, 'notes')
            ->assertJsonPath('total_count', 2);
    }

    public function test_validation_rejects_invalid_timestamp_note_payload(): void
    {
        $user = User::factory()->create(['role' => 'clips']);

        $this->actingAs($user)->postJson('/api/v1/timestamp-notes', [
            'video_id' => 'invalid',
            'timestamp_seconds' => -5,
            'note' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['video_id', 'timestamp_seconds', 'note']);
    }

    public function test_user_can_update_and_delete_own_note_but_not_others(): void
    {
        $owner = User::factory()->create(['role' => 'clips']);
        $intruder = User::factory()->create(['role' => 'admin']);

        $note = TimestampNote::create([
            'user_id' => $owner->id,
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 60,
            'note' => 'Awal',
        ]);

        $this->actingAs($intruder)
            ->patchJson("/api/v1/timestamp-notes/{$note->id}", ['note' => 'Hack'])
            ->assertStatus(403);

        $this->actingAs($intruder)
            ->deleteJson("/api/v1/timestamp-notes/{$note->id}")
            ->assertStatus(403);

        $this->actingAs($owner)
            ->patchJson("/api/v1/timestamp-notes/{$note->id}", [
                'note' => 'Revisi catatan',
                'timestamp_seconds' => 75,
            ])
            ->assertStatus(200)
            ->assertJsonPath('note.note', 'Revisi catatan')
            ->assertJsonPath('note.timestamp_seconds', 75);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/timestamp-notes/{$note->id}")
            ->assertStatus(200)
            ->assertJsonPath('video_count', 0)
            ->assertJsonPath('total_count', 0);

        $this->assertDatabaseMissing('timestamp_notes', ['id' => $note->id]);
    }

    public function test_watch_page_includes_personal_notes_and_total_count(): void
    {
        $user = User::factory()->create(['role' => 'admin']);

        TimestampNote::create([
            'user_id' => $user->id,
            'video_id' => 'dQw4w9WgXcQ',
            'timestamp_seconds' => 30,
            'note' => 'Momen pertama',
        ]);
        TimestampNote::create([
            'user_id' => $user->id,
            'video_id' => 'BBBBBBBBBBB',
            'timestamp_seconds' => 90,
            'note' => 'Di video lain',
        ]);

        $this->actingAs($user)
            ->get('/watch/dQw4w9WgXcQ')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Watch')
                ->has('personalNotes', 1)
                ->where('personalNotes.0.note', 'Momen pertama')
                ->where('personalNotesTotalCount', 2)
            );
    }

    public function test_catatan_page_renders_all_personal_notes_for_authenticated_user(): void
    {
        $user = User::factory()->create(['role' => 'clips']);

        TimestampNote::create([
            'user_id' => $user->id,
            'video_id' => 'dQw4w9WgXcQ',
            'video_title' => 'Patroli Malam',
            'officer_name' => 'Officer Budi',
            'timestamp_seconds' => 45,
            'note' => 'Catatan 1',
        ]);
        TimestampNote::create([
            'user_id' => $user->id,
            'video_id' => 'BBBBBBBBBBB',
            'video_title' => 'Patroli Pagi',
            'officer_name' => 'Deputy Andi',
            'timestamp_seconds' => 95,
            'note' => 'Catatan 2',
        ]);

        $this->get('/catatan')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('TimestampNotes')
                ->has('notes', 0)
                ->where('totalCount', 0)
            );

        $this->actingAs($user)
            ->get('/catatan')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('TimestampNotes')
                ->has('notes', 2)
                ->where('totalCount', 2)
            );
    }
}
