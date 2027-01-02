<?php

namespace App\Http\Controllers;

use App\Models\Officer;
use App\Models\OfficerClaim;
use App\Models\TacClip;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Public duty profile of one roster officer (/officers/{id}-{name}).
 * Roster data and activity live here; the officer's own links live on /@{slug}.
 */
class OfficerProfileController extends Controller
{
    private const MOMENTS_LIMIT = 6;

    private const COLLEAGUES_LIMIT = 4;

    public function show(Request $request, string $officer): Response|RedirectResponse
    {
        $officer = $this->findRosterOfficer($officer);

        // Names can change; the id keeps old links working.
        if ('/' . $request->path() !== $officer->profile_path) {
            $query = $request->getQueryString();

            return redirect()->to($officer->profile_path . ($query ? "?{$query}" : ''), 301);
        }

        $officer->load(['agency', 'rankRelation', 'division', 'activeStream', 'bioProfile']);
        $stream = $officer->activeStream;
        $rank = $officer->rankRelation?->rank_title ?: $officer->rank;
        $department = $officer->agency?->agency_code ?: $officer->department;

        return Inertia::render('OfficerProfile', [
            'officer' => [
                'id' => $officer->id,
                'officer_name' => $officer->officer_name,
                'streamer_name' => $officer->streamer_name,
                'callsign' => $officer->callsign,
                'badge_number' => $officer->badge_number,
                'department' => $department,
                'agency_name' => $officer->agency?->agency_name ?: $officer->department,
                'division' => $officer->division?->division_name,
                'rank' => $rank,
                'station' => $officer->station,
                'avatar_url' => $officer->public_avatar_url,
                'youtube_url' => $officer->youtube_url,
                'subscriber_count' => (int) $officer->subscriber_count,
                'monthly_duty_minutes' => (int) $officer->monthly_duty_minutes,
                'last_duty_at' => $officer->last_duty_at?->toIso8601String(),
                'is_hiatus' => (bool) $officer->is_hiatus,
                'bio_slug' => $this->publicBioSlug($officer),
                'profile_url' => $officer->profile_path,
            ],
            'liveStream' => $stream ? [
                'video_id' => $stream->video_id,
                'title' => $stream->title ?: 'Siaran Patroli',
                'thumbnail' => $stream->thumbnail_url ?: "https://i.ytimg.com/vi/{$stream->video_id}/hqdefault.jpg",
                'viewers_count' => (int) $stream->viewers_count,
            ] : null,
            'moments' => TacClip::where('is_approved', true)
                ->where('officer_id', $officer->id)
                ->latest()
                ->take(self::MOMENTS_LIMIT)
                ->get(['id', 'video_id', 'title', 'start_seconds']),
            'colleagues' => $this->colleagues($officer),
            'claimState' => $this->claimState($officer, $request->user()),
            // ?claim=1 is where the sign-in detour lands: the claim dialog opens by itself.
            'openClaim' => $request->boolean('claim'),
            'meta' => [
                'title' => "{$officer->officer_name} ({$officer->callsign}) — Profil Dinas {$department}",
                'description' => "Profil dinas {$officer->officer_name}, {$rank} {$department}: jam patroli, siaran, dan momen aksi.",
                'image' => $officer->public_avatar_url ?: asset('images/icons/icon-512x512.png'),
                'url' => url($officer->profile_path),
                'canonical' => url($officer->profile_path),
                'type' => 'profile',
            ],
        ]);
    }

    /**
     * Claim entry for visitors who still have to sign in or verify their email.
     * The route's middleware remembers this URL, so they come back to this officer.
     */
    public function claim(string $officer): RedirectResponse
    {
        return redirect()->to($this->findRosterOfficer($officer)->profile_path . '?claim=1');
    }

    private function findRosterOfficer(string $key): Officer
    {
        return Officer::roster()->findOrFail((int) $key);
    }

    /**
     * What this visitor can do about ownership of the profile:
     * owner | claimed | pending_mine | pending_other | pending_elsewhere | sign_in | available | none
     */
    private function claimState(Officer $officer, ?User $user): string
    {
        if ($officer->user_id !== null) {
            return $user && $user->id === $officer->user_id ? 'owner' : 'claimed';
        }

        $pendingUserId = OfficerClaim::pending()->where('officer_id', $officer->id)->value('user_id');
        if ($pendingUserId !== null) {
            return $user && $user->id === $pendingUserId ? 'pending_mine' : 'pending_other';
        }

        if (! $user || ! $user->hasVerifiedEmail()) {
            return 'sign_in';
        }

        // Admins bind officers from the admin page; a bound user cannot claim a second officer.
        if ($user->isAdmin() || $user->isBanned() || $user->officer()->exists()) {
            return 'none';
        }

        return $user->claims()->pending()->exists() ? 'pending_elsewhere' : 'available';
    }

    private function publicBioSlug(Officer $officer): ?string
    {
        $bio = $officer->bioProfile;

        return $officer->user_id !== null && $bio?->is_active && ! $bio->is_suspended ? $bio->slug : null;
    }

    private function colleagues(Officer $officer): array
    {
        return Officer::roster()
            ->where('department', $officer->department)
            ->whereKeyNot($officer->id)
            ->with('rankRelation:id,rank_title')
            ->withExists('activeStream as is_live')
            ->orderByDesc('is_live')
            ->orderByDesc('last_duty_at')
            ->take(self::COLLEAGUES_LIMIT)
            ->get()
            ->map(fn (Officer $o) => [
                'id' => $o->id,
                'officer_name' => $o->officer_name,
                'callsign' => $o->callsign,
                'rank' => $o->rankRelation?->rank_title ?: $o->rank,
                'avatar_url' => $o->public_avatar_url,
                'is_live' => (bool) $o->is_live,
                'profile_url' => $o->profile_path,
            ])
            ->all();
    }
}
