<?php

namespace App\Http\Controllers;

use App\Models\TimestampNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TimestampNoteController extends Controller
{
    public function page(Request $request): Response
    {
        $user = $request->user();

        if (! $user || ! $user->canUseTimestampNotes()) {
            return Inertia::render('TimestampNotes', [
                'notes' => [],
                'totalCount' => 0,
            ]);
        }

        $notes = TimestampNote::where('user_id', $user->id)
            ->latest()
            ->take(300)
            ->get();

        return Inertia::render('TimestampNotes', [
            'notes' => $notes,
            'totalCount' => TimestampNote::where('user_id', $user->id)->count(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if (! $request->user()->canUseTimestampNotes()) {
            return response()->json(['message' => 'Fitur catatan timestamp khusus untuk clipper dan admin.'], 403);
        }

        $userId = $request->user()->id;
        $videoId = $request->query('video_id');

        $query = TimestampNote::where('user_id', $userId);

        if (is_string($videoId) && $videoId !== '') {
            $request->validate([
                'video_id' => ['string', 'regex:/^[A-Za-z0-9_-]{11}$/'],
            ]);

            $notes = (clone $query)
                ->where('video_id', $videoId)
                ->orderBy('timestamp_seconds')
                ->orderBy('id')
                ->get();

            return response()->json([
                'notes' => $notes,
                'video_count' => $notes->count(),
                'total_count' => (clone $query)->count(),
            ]);
        }

        $notes = (clone $query)
            ->latest()
            ->take(200)
            ->get();

        return response()->json([
            'notes' => $notes,
            'total_count' => (clone $query)->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->canUseTimestampNotes()) {
            return response()->json(['message' => 'Fitur catatan timestamp khusus untuk clipper dan admin.'], 403);
        }

        $validated = $request->validate([
            'video_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{11}$/'],
            'timestamp_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'note' => ['required', 'string', 'max:255'],
            'video_title' => ['nullable', 'string', 'max:255'],
            'officer_name' => ['nullable', 'string', 'max:120'],
        ]);

        $userId = $request->user()->id;

        $note = TimestampNote::create([
            'user_id' => $userId,
            'video_id' => $validated['video_id'],
            'timestamp_seconds' => $validated['timestamp_seconds'],
            'note' => trim($validated['note']),
            'video_title' => isset($validated['video_title']) ? trim($validated['video_title']) : null,
            'officer_name' => isset($validated['officer_name']) ? trim($validated['officer_name']) : null,
        ]);

        $counts = $this->countsFor($userId, $note->video_id);

        return response()->json([
            'message' => 'Catatan timestamp berhasil disimpan.',
            'note' => $note,
            'video_count' => $counts['video_count'],
            'total_count' => $counts['total_count'],
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (! $request->user()->canUseTimestampNotes()) {
            return response()->json(['message' => 'Fitur catatan timestamp khusus untuk clipper dan admin.'], 403);
        }

        $note = TimestampNote::findOrFail($id);

        if ($note->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Anda tidak berhak mengubah catatan ini.'], 403);
        }

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:255'],
            'timestamp_seconds' => ['sometimes', 'integer', 'min:0', 'max:86400'],
        ]);

        $note->update([
            'note' => trim($validated['note']),
            'timestamp_seconds' => $validated['timestamp_seconds'] ?? $note->timestamp_seconds,
        ]);

        return response()->json([
            'message' => 'Catatan timestamp berhasil diperbarui.',
            'note' => $note->fresh(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (! $request->user()->canUseTimestampNotes()) {
            return response()->json(['message' => 'Fitur catatan timestamp khusus untuk clipper dan admin.'], 403);
        }

        $note = TimestampNote::findOrFail($id);

        if ($note->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Anda tidak berhak menghapus catatan ini.'], 403);
        }

        $userId = $request->user()->id;
        $videoId = $note->video_id;
        $note->delete();

        $counts = $this->countsFor($userId, $videoId);

        return response()->json([
            'message' => 'Catatan timestamp berhasil dihapus.',
            'video_count' => $counts['video_count'],
            'total_count' => $counts['total_count'],
        ]);
    }

    private function countsFor(int $userId, string $videoId): array
    {
        return [
            'video_count' => TimestampNote::where('user_id', $userId)->where('video_id', $videoId)->count(),
            'total_count' => TimestampNote::where('user_id', $userId)->count(),
        ];
    }
}
