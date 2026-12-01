<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Normalizer;

class YouTubeScraperService
{
    /**
     * Standard realistic browser headers with consent cookies to bypass VPS/Datacenter IP blocks.
     */
    public static function getBrowserHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
            'Cookie' => 'SOCS=CAISNQgDEitib3FfaWRlbnRpdHlmcm9udGVuZHVpc2VydmVyXzIwMjMwODI5LjA3X3AwGgJpZCADGgYIgJ_PpwY; CONSENT=YES+cb.20230531-04-p0.id+FX+119; PREF=tz=Asia.Jakarta;',
            'sec-ch-ua' => '"Chromium";v="128", "Not;A=Brand";v="24", "Google Chrome";v="128"',
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => 'none',
            'Sec-Fetch-User' => '?1',
        ];
    }

    /**
     * Hybrid Multi-Tier Fast Sync for all registered officers.
     * Tier 1: Hashtag live stream scan (#imepolice, #imeroleplay)
     * Tier 2: YouTube RSS XML feeds for officers with channel_id (bypasses VPS datacenter IP blocks)
     * Tier 3: Direct handle live endpoint check (@handle/live) for remaining unmatched officers
     *
     * @param iterable $officers Collection or array of Officer models
     * @return array Map of [officer_id => live_stream_data_or_null]
     */
    public function syncAllActiveOfficers(iterable $officers): array
    {
        $officerList = collect($officers);
        if ($officerList->isEmpty()) {
            return [];
        }

        $results = [];
        $unmatchedOfficers = collect();

        // --- TIER 1: Fast Parallel Hashtag Live Scan (#imepolice, #lspd, #lssd, #bcso, #sasp, #sapr, #polisiime, #imesheriff, #imeroleplay, #imerp, #ime) ---
        $hashtagLiveStreams = [];
        $tags = ['#imepolice', '#lspd', '#lssd', '#bcso', '#sasp', '#sapr', '#polisiime', '#imesheriff', '#imeroleplay', '#imerp', '#ime'];
        try {
            $tagResponses = Http::pool(function ($pool) use ($tags) {
                foreach ($tags as $tag) {
                    $encodedQuery = urlencode($tag);
                    $url = "https://www.youtube.com/results?search_query={$encodedQuery}&sp=EgJAAQ%3D%3D";
                    $pool->as($tag)->withHeaders(self::getBrowserHeaders())->timeout(5)->get($url);
                }
            });

            foreach ($tags as $tag) {
                $res = $tagResponses[$tag] ?? null;
                if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                    $streams = $this->parseSearchResultsHtml($res->body(), 35);
                    foreach ($streams as $s) {
                        if (!empty($s['video_id'])) {
                            $hashtagLiveStreams[$s['video_id']] = $s;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Parallel Tier 1 hashtag scan failed: " . $e->getMessage());
        }

        $claimedVideoIds = [];

        // Match hashtag streams against officers strictly
        foreach ($officerList as $officer) {
            $matchedStream = null;
            $cleanHandle = strtolower(ltrim($officer->handle ?? '', '@'));
            $streamerName = strtolower(trim($officer->streamer_name ?? ''));
            $officerName = strtolower(trim($officer->officer_name ?? ''));
            $callsign = strtolower(trim($officer->callsign ?? ''));
            $channelId = trim($officer->channel_id ?? '');

            foreach ($hashtagLiveStreams as $videoId => $stream) {
                // If video already claimed by another officer in this cycle or blacklisted, skip
                if (isset($claimedVideoIds[$videoId]) || $this->isBlacklistedStream($stream)) {
                    continue;
                }

                $streamHandle = strtolower(ltrim($stream['handle'] ?? '', '@'));
                $streamBrowseId = trim($stream['channel_id'] ?? '');
                $chName = strtolower(trim($stream['channel_name'] ?? ''));
                $title = strtolower(trim($stream['title'] ?? ''));

                // Never match a stream whose real YouTube channel_id conflicts with the officer's channel_id
                if (
                    self::isValidYouTubeChannelId($channelId)
                    && self::isValidYouTubeChannelId($streamBrowseId)
                    && $channelId !== $streamBrowseId
                ) {
                    continue;
                }

                // Match Priority 1: Exact YouTube Channel ID (browseId)
                if (!empty($channelId) && !empty($streamBrowseId) && $channelId === $streamBrowseId) {
                    $matchedStream = $stream;
                    break;
                }

                // Match Priority 2: Exact handle match (@handle)
                if (!empty($cleanHandle) && !empty($streamHandle) && $cleanHandle === $streamHandle) {
                    $matchedStream = $stream;
                    break;
                }

                // Match Priority 3: Exact Channel Name / Streamer Name match (strict non-empty string check)
                if (!empty($chName) && (
                    (!empty($cleanHandle) && strlen($cleanHandle) >= 3 && $chName === $cleanHandle) ||
                    (!empty($streamerName) && strlen($streamerName) >= 3 && $chName === $streamerName) ||
                    (!empty($officerName) && strlen($officerName) >= 3 && $chName === $officerName)
                )) {
                    $matchedStream = $stream;
                    break;
                }

                // Match Priority 4: Exact Callsign in title ONLY IF stream handle strictly matches officer handle
                if (!empty($callsign) && strlen($callsign) >= 6 && preg_match('/\b' . preg_quote($callsign, '/') . '\b/i', $title)) {
                    if (!empty($streamHandle) && $streamHandle === $cleanHandle) {
                        $matchedStream = $stream;
                        break;
                    }
                }
            }

            if ($matchedStream && $this->isPolicePatrolStream($matchedStream['title'] ?? '', $matchedStream['description'] ?? '', $officer)) {
                $vId = $matchedStream['video_id'];
                $claimedVideoIds[$vId] = $officer->id;
                unset($hashtagLiveStreams[$vId]);

                $results[$officer->id] = [
                    'status' => 'LIVE',
                    'video_id' => $vId,
                    'title' => $matchedStream['title'],
                    'thumbnail_url' => $matchedStream['thumbnail_url'] ?? "https://i.ytimg.com/vi/{$vId}/hqdefault.jpg",
                    'viewers_count' => $matchedStream['viewers_count'] ?? 0,
                    'description' => $matchedStream['description'] ?? '',
                    'channel_id' => $matchedStream['channel_id'] ?? $officer->channel_id,
                    'detection_method' => 'HASHTAG_SEARCH',
                ];
            } else {
                $unmatchedOfficers->push($officer);
            }
        }

        // Verify Tier 1 candidate streams via batch telemetry to reject offline streams & get exact live viewers
        if (!empty($claimedVideoIds)) {
            $matchedVids = array_keys($claimedVideoIds);
            $telemetryMap = $this->getBatchStreamsTelemetry($matchedVids);

            foreach ($claimedVideoIds as $vId => $officerId) {
                $t = $telemetryMap[$vId] ?? null;
                if ($t && ($t['status'] ?? '') === 'LIVE') {
                    $results[$officerId]['viewers_count'] = $t['viewers_count'] ?? $results[$officerId]['viewers_count'];
                    if (!empty($t['started_at'])) {
                        $results[$officerId]['started_at'] = $t['started_at'];
                    }
                } else {
                    unset($results[$officerId]);
                    $targetOfficer = $officerList->firstWhere('id', $officerId);
                    if ($targetOfficer) {
                        $unmatchedOfficers->push($targetOfficer);
                    }
                }
            }
        }

        // --- TIER 2: Zero-Quota RSS XML Feeds (Bulletproof on VPS Datacenter IPs) ---
        $rssOfficers = $unmatchedOfficers->filter(fn($o) => !empty($o->channel_id) && str_starts_with($o->channel_id, 'UC'));
        if ($rssOfficers->isNotEmpty()) {
            $rssCandidates = [];
            $rssResponses = Http::pool(function ($pool) use ($rssOfficers) {
                foreach ($rssOfficers as $officer) {
                    $pool->as($officer->id)->withHeaders(self::getBrowserHeaders())->timeout(5)->get("https://www.youtube.com/feeds/videos.xml?channel_id={$officer->channel_id}");
                }
            });

            foreach ($rssOfficers as $officer) {
                $res = $rssResponses[$officer->id] ?? null;
                if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                    $xml = @simplexml_load_string($res->body());
                    if ($xml && isset($xml->entry[0])) {
                        $latest = $xml->entry[0];
                        $videoId = (string) $latest->children('yt', true)->videoId;
                        $title = (string) $latest->title;
                        $published = (string) $latest->published;
                        $pubTime = strtotime($published);

                        // If published in last 72 hours, check if it's currently live
                        if (!empty($videoId) && (time() - $pubTime) < 259200) {
                            $rssCandidates[$officer->id] = [
                                'officer' => $officer,
                                'video_id' => $videoId,
                                'title' => $title,
                                'published' => $published,
                            ];
                        }
                    }
                }
            }

            if (!empty($rssCandidates)) {
                $candidateIds = array_unique(array_column($rssCandidates, 'video_id'));
                $telemetry = $this->getBatchStreamsTelemetry($candidateIds);

                foreach ($rssCandidates as $officerId => $cand) {
                    $vId = $cand['video_id'];
                    $t = $telemetry[$vId] ?? null;
                    if ($t && ($t['status'] ?? '') === 'LIVE' && $this->isPolicePatrolStream($cand['title'] ?? '', '', $cand['officer'])) {
                        $results[$officerId] = [
                            'status' => 'LIVE',
                            'video_id' => $vId,
                            'title' => $cand['title'],
                            'thumbnail_url' => "https://i.ytimg.com/vi/{$vId}/hqdefault.jpg",
                            'viewers_count' => $t['viewers_count'] ?? 0,
                            'description' => '',
                            'channel_id' => $cand['officer']->channel_id,
                            'started_at' => $t['started_at'] ?? null,
                            'detection_method' => 'RSS_FEED',
                        ];
                        // Remove from unmatched
                        $unmatchedOfficers = $unmatchedOfficers->reject(fn($o) => $o->id == $officerId);
                    }
                }
            }
        }

        // --- TIER 3: Targeted Direct Handle Check for Remaining Unmatched Officers ---
        if ($unmatchedOfficers->isNotEmpty()) {
            $handlesToCheck = $unmatchedOfficers->pluck('handle')->toArray();
            $directLiveResults = $this->checkLiveStatusMany($handlesToCheck);

            foreach ($unmatchedOfficers as $officer) {
                $formattedHandle = str_starts_with($officer->handle, '@') ? $officer->handle : '@' . $officer->handle;
                $directData = $directLiveResults[$officer->handle] ?? ($directLiveResults[$formattedHandle] ?? null);

                if ($directData && !$this->isBlacklistedStream($directData)) {
                    $officerChannelId = trim((string) ($officer->channel_id ?? ''));
                    $streamChannelId = trim((string) ($directData['channel_id'] ?? ''));

                    // Strict channel ownership guard: if the officer has a known UC... channel_id,
                    // the scraped /@handle/live stream MUST belong to that exact channel.
                    if (self::isValidYouTubeChannelId($officerChannelId) && $streamChannelId !== $officerChannelId) {
                        Log::warning('Tier 3 handle live stream rejected due to channel_id mismatch', [
                            'officer_id' => $officer->id,
                            'handle' => $officer->handle,
                            'expected_channel_id' => $officerChannelId,
                            'scraped_channel_id' => $streamChannelId ?: null,
                            'video_id' => $directData['video_id'] ?? null,
                        ]);
                        $results[$officer->id] = null;
                        continue;
                    }

                    if ($this->isPolicePatrolStream($directData['title'] ?? '', $directData['description'] ?? '', $officer)) {
                        $results[$officer->id] = [
                            'status' => 'LIVE',
                            'video_id' => $directData['video_id'],
                            'title' => $directData['title'],
                            'thumbnail_url' => $directData['thumbnail_url'],
                            'viewers_count' => $directData['viewers_count'] ?? 0,
                            'description' => $directData['description'] ?? '',
                            'channel_id' => $directData['channel_id'] ?? $officer->channel_id,
                            'started_at' => $directData['started_at'] ?? null,
                            'detection_method' => 'DIRECT_HANDLE',
                        ];
                        continue;
                    }
                }

                $results[$officer->id] = null;
            }
        }

        return $results;
    }

    /**
     * Get live telemetry (viewers count & status) for a batch of video IDs with 30s cache.
     * Supports both optional YouTube Data API v3 and direct HTML scraper.
     *
     * @param array $videoIds Array of YouTube video IDs
     * @return array Map of videoId => telemetry data
     */
    public function getBatchStreamsTelemetry(array $videoIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('trim', $videoIds), function ($id) {
            return strlen($id) === 11 && preg_match('/^[A-Za-z0-9_-]{11}$/', $id);
        })));
        $cleanIds = array_slice($cleanIds, 0, 40);

        if (empty($cleanIds)) {
            return [];
        }

        $results = [];
        $uncachedIds = [];

        foreach ($cleanIds as $id) {
            $cached = Cache::get("yt_telemetry_{$id}");
            if ($cached !== null && is_array($cached)) {
                $results[$id] = $cached;
            } else {
                $uncachedIds[] = $id;
            }
        }

        if (empty($uncachedIds)) {
            return $results;
        }

        $apiKey = config('services.youtube.api_key', env('YOUTUBE_API_KEY'));

        // Strategy A: Official YouTube Data API v3 if API key is provided
        if (!empty($apiKey)) {
            try {
                $response = Http::timeout(6)->get('https://www.googleapis.com/youtube/v3/videos', [
                    'part' => 'snippet,liveStreamingDetails',
                    'id' => implode(',', $uncachedIds),
                    'key' => $apiKey,
                ]);

                if ($response->successful()) {
                    $items = $response->json('items') ?? [];
                    $apiFoundIds = [];

                    foreach ($items as $item) {
                        $vId = $item['id'] ?? null;
                        if (!$vId) continue;
                        $apiFoundIds[] = $vId;

                        $liveBroadcastContent = $item['snippet']['liveBroadcastContent'] ?? '';
                        $liveDetails = $item['liveStreamingDetails'] ?? null;
                        $concurrentViewers = (int) ($liveDetails['concurrentViewers'] ?? 0);

                        $isLive = ($liveBroadcastContent === 'live');
                        $isUpcoming = ($liveBroadcastContent === 'upcoming');
                        $status = $isLive ? 'LIVE' : ($isUpcoming ? 'UPCOMING' : 'OFFLINE');
                        $telemetry = [
                            'video_id' => $vId,
                            'viewers_count' => $concurrentViewers,
                            'status' => $status,
                            'title' => $item['snippet']['title'] ?? '',
                            'started_at' => $liveDetails['actualStartTime'] ?? null,
                            'updated_at' => now()->toIso8601String(),
                        ];

                        Cache::put("yt_telemetry_{$vId}", $telemetry, $isUpcoming ? 10 : 30);
                        $results[$vId] = $telemetry;
                    }

                    // Remaining IDs that were not returned by API
                    $uncachedIds = array_diff($uncachedIds, $apiFoundIds);
                    if (empty($uncachedIds)) {
                        return $results;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("YouTube Data API v3 telemetry fetch failed, falling back to scraper: " . $e->getMessage());
            }
        }

        // Strategy B: Parallel HTML Scraper (Zero API Quota, Datacenter Header Bypass)
        try {
            $responses = Http::pool(function ($pool) use ($uncachedIds) {
                foreach ($uncachedIds as $id) {
                    $pool->as($id)->withHeaders(self::getBrowserHeaders())->timeout(6)->get("https://www.youtube.com/watch?v={$id}");
                }
            });

            foreach ($uncachedIds as $id) {
                $res = $responses[$id] ?? null;
                if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                    $body = $res->body();
                    $isLiveNow = $this->isHtmlCurrentlyLive($body);
                    $isUpcoming = ! $isLiveNow && $this->isHtmlUpcoming($body);
                    $status = $isLiveNow ? 'LIVE' : ($isUpcoming ? 'UPCOMING' : 'OFFLINE');
                    $viewersCount = $isLiveNow ? $this->extractViewersCount($body) : 0;

                    $telemetry = [
                        'video_id' => $id,
                        'viewers_count' => $viewersCount,
                        'status' => $status,
                        'started_at' => $isLiveNow ? $this->extractStartedAt($body) : null,
                        'updated_at' => now()->toIso8601String(),
                    ];

                    Cache::put("yt_telemetry_{$id}", $telemetry, $isUpcoming ? 10 : 30);
                    $results[$id] = $telemetry;
                } else {
                    $fallback = [
                        'video_id' => $id,
                        'viewers_count' => 0,
                        'status' => 'OFFLINE',
                        'updated_at' => now()->toIso8601String(),
                    ];
                    Cache::put("yt_telemetry_{$id}", $fallback, 15);
                    $results[$id] = $fallback;
                }
            }
        } catch (\Throwable $e) {
            Log::error("Batch stream telemetry fetch failed: " . $e->getMessage());
        }

        return $results;
    }

    /**
     * Detect whether a YouTube watch page is an upcoming/scheduled live broadcast
     * that has not flipped to LIVE yet.
     */
    public function isHtmlUpcoming(string $body): bool
    {
        if (empty($body)) {
            return false;
        }

        return str_contains($body, '"isUpcoming":true')
            || str_contains($body, '"status":"UPCOMING"')
            || str_contains($body, '"liveBroadcastContent":"upcoming"');
    }

    /**
     * Check whether a string is a real 24-character YouTube UC... channel ID (not a placeholder like UC_...).
     */
    public static function isValidYouTubeChannelId(?string $channelId): bool
    {
        $clean = trim((string) $channelId);
        if ($clean === '' || str_starts_with($clean, 'UC_')) {
            return false;
        }

        return (bool) preg_match('/^UC[A-Za-z0-9_-]{22}$/', $clean);
    }

    /**
     * Extract and decode ytInitialPlayerResponse JSON from a YouTube watch page HTML.
     */
    private function extractPlayerResponse(string $html): ?array
    {
        if (empty($html)) {
            return null;
        }

        if (
            preg_match('/var\s+ytInitialPlayerResponse\s*=\s*({.*?});\s*(?:var\s|<\/script>)/s', $html, $m)
            || preg_match('/ytInitialPlayerResponse\s*=\s*({.+?});/s', $html, $m)
        ) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Strictly parse a YouTube /@handle/live response into live stream metadata.
     * Rejects non-live channel pages, unrelated sidebar/recommended videoIds, and blank titles.
     */
    private function parseLiveWatchPage(string $body, string $effectiveUrl = ''): ?array
    {
        if (empty($body)) {
            return null;
        }

        $playerJson = $this->extractPlayerResponse($body);

        $videoId = null;
        $channelId = null;
        $title = null;
        $startedAt = null;

        if ($playerJson !== null) {
            $videoDetails = $playerJson['videoDetails'] ?? [];
            $micro = $playerJson['microformat']['playerMicroformatRenderer'] ?? [];
            $liveDetails = $micro['liveBroadcastDetails'] ?? [];
            $playabilityStatus = (string) ($playerJson['playabilityStatus']['status'] ?? '');

            $isLiveNow = !empty($liveDetails['isLiveNow']) || !empty($videoDetails['isLive']);
            $hasEndedTimestamp = !empty($liveDetails['endTimestamp']);
            $isUpcoming = !empty($videoDetails['isUpcoming']);
            $isOffline = $playabilityStatus === 'LIVE_STREAM_OFFLINE';

            if (! $isLiveNow || $hasEndedTimestamp || $isUpcoming || $isOffline) {
                return null;
            }

            $candidateVideoId = trim((string) ($videoDetails['videoId'] ?? ''));
            if (preg_match('/^[A-Za-z0-9_-]{11}$/', $candidateVideoId)) {
                $videoId = $candidateVideoId;
            }

            $candidateChannelId = trim((string) ($videoDetails['channelId'] ?? ($micro['externalChannelId'] ?? '')));
            if (self::isValidYouTubeChannelId($candidateChannelId)) {
                $channelId = $candidateChannelId;
            }

            $candidateTitle = trim((string) ($videoDetails['title'] ?? ($micro['title']['simpleText'] ?? '')));
            if ($candidateTitle !== '' && strcasecmp($candidateTitle, 'YouTube') !== 0) {
                $title = html_entity_decode($candidateTitle, ENT_QUOTES, 'UTF-8');
            }

            $startTs = $liveDetails['startTimestamp'] ?? null;
            if (is_string($startTs) && trim($startTs) !== '') {
                $startedAt = trim($startTs);
            }
        } else {
            // Without ytInitialPlayerResponse, only accept pages that explicitly resolved to a watch?v=... URL
            // (never grab arbitrary "videoId" strings from channel pages or recommendations).
            if (preg_match('/watch\?v=([A-Za-z0-9_-]{11})/', $effectiveUrl, $matches)) {
                $videoId = $matches[1];
            } elseif (preg_match('/<link rel="canonical" href="[^"]*watch\?v=([A-Za-z0-9_-]{11})">/', $body, $matches)) {
                $videoId = $matches[1];
            }

            if (!$videoId || !$this->isHtmlCurrentlyLive($body)) {
                return null;
            }
        }

        if (!$videoId) {
            return null;
        }

        $title = $title ?? $this->extractTitle($body);
        if ($title === null || trim($title) === '' || trim($title) === $videoId) {
            return null;
        }

        $channelId = $channelId ?? $this->extractChannelId($body);

        return [
            'status' => 'LIVE',
            'video_id' => $videoId,
            'title' => $title,
            'thumbnail_url' => "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg",
            'viewers_count' => $this->extractViewersCount($body),
            'description' => $this->extractDescription($body),
            'channel_id' => $channelId,
            'started_at' => $startedAt ?? $this->extractStartedAt($body),
        ];
    }

    /**
     * Determine strictly if YouTube video HTML/JSON represents an active live stream right now.
     * Rejects ended streams (VODs), upcoming streams, and regular offline videos.
     */
    public function isHtmlCurrentlyLive(string $body): bool
    {
        if (empty($body)) {
            return false;
        }

        // 1. Authoritative JSON structure from ytInitialPlayerResponse (do NOT fall through if parsed)
        $playerJson = $this->extractPlayerResponse($body);
        if ($playerJson !== null) {
            $videoDetails = $playerJson['videoDetails'] ?? [];
            $micro = $playerJson['microformat']['playerMicroformatRenderer'] ?? [];
            $liveDetails = $micro['liveBroadcastDetails'] ?? [];
            $playabilityStatus = (string) ($playerJson['playabilityStatus']['status'] ?? '');

            $isLiveNow = (!empty($liveDetails['isLiveNow']) || !empty($videoDetails['isLive']));
            $hasEndedTimestamp = !empty($liveDetails['endTimestamp']);
            $isUpcoming = !empty($videoDetails['isUpcoming']);
            $isOffline = $playabilityStatus === 'LIVE_STREAM_OFFLINE';

            return ($isLiveNow && !$hasEndedTimestamp && !$isUpcoming && !$isOffline);
        }

        // 2. Fallback regex checks (only when ytInitialPlayerResponse JSON was not present)
        $hasLiveNow = (str_contains($body, '"isLiveNow":true') || str_contains($body, '"isLiveNow": true') || str_contains($body, '"isLive":true') || str_contains($body, '"isLive": true'));
        $hasEndTimestamp = str_contains($body, '"endTimestamp":');
        $isEnded = (str_contains($body, '"isEnded":true') || str_contains($body, '"isEnded": true'));
        $isOffline = (str_contains($body, '"status":"LIVE_STREAM_OFFLINE"') || str_contains($body, 'LIVE_STREAM_OFFLINE'));
        $isUpcoming = (str_contains($body, '"isUpcoming":true') || str_contains($body, '"status":"UPCOMING"'));

        return ($hasLiveNow && !$hasEndTimestamp && !$isEnded && !$isOffline && !$isUpcoming);
    }

    /**
     * Check if a YouTube channel is currently streaming live.
     *
     * @param string $handle The YouTube channel handle (e.g. '@ExampleChannel' or 'ExampleChannel')
     * @return array|null Live stream data or null if not live/failed
     */
    public function checkLiveStatus(string $handle): ?array
    {
        if (!str_starts_with($handle, '@')) {
            $handle = '@' . $handle;
        }

        try {
            $url = "https://www.youtube.com/{$handle}/live";

            $response = Http::withHeaders(self::getBrowserHeaders())->timeout(7)->get($url);

            if (!$response->successful()) {
                Log::warning("YouTube scraper HTTP request failed for {$handle} with status: " . $response->status());
                return null;
            }

            return $this->parseLiveWatchPage($response->body(), (string) $response->effectiveUri());
        } catch (\Throwable $e) {
            Log::error("YouTube scraping failed for handle {$handle}: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Check multiple YouTube channels for live status in small parallel chunks.
     *
     * @param array $handles Array of YouTube channel handles
     * @return array Array of live stream data keyed by handle
     */
    public function checkLiveStatusMany(array $handles): array
    {
        if (empty($handles)) {
            return [];
        }

        $results = [];
        $chunks = array_chunk($handles, 24); // Chunks of 24 for high-speed parallel scraping without hitting datacenter IP limits

        foreach ($chunks as $chunk) {
            try {
                $responses = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($chunk) {
                    foreach ($chunk as $handle) {
                        $formattedHandle = str_starts_with($handle, '@') ? $handle : '@' . $handle;
                        $url = "https://www.youtube.com/{$formattedHandle}/live";

                        $pool->as($handle)->withHeaders(self::getBrowserHeaders())->timeout(7)->get($url);
                    }
                });

                foreach ($chunk as $handle) {
                    $response = $responses[$handle] ?? null;
                    if (!$response || !($response instanceof \Illuminate\Http\Client\Response) || !$response->successful()) {
                        continue;
                    }

                    $parsed = $this->parseLiveWatchPage($response->body(), (string) $response->effectiveUri());
                    if ($parsed !== null) {
                        $results[$handle] = $parsed;
                    }
                }
            } catch (\Throwable $e) {
                Log::error("Parallel YouTube scraping chunk failed: " . $e->getMessage());
            }
        }

        return $results;
    }

    /**
     * Search YouTube for live streams matching a keyword or hashtag.
     *
     * @param string $query Keyword or hashtag (e.g. '#imeroleplay' or '#imepolice')
     * @param int $limit Maximum number of live streams to return
     * @return array List of live stream records
     */
    public function searchLiveStreams(string $query, int $limit = 35): array
    {
        $cleanQuery = trim($query);
        if (empty($cleanQuery)) {
            return [];
        }

        try {
            $encodedQuery = urlencode($cleanQuery);
            // sp=EgJAAQ%3D%3D is the YouTube search filter for "Live"
            $url = "https://www.youtube.com/results?search_query={$encodedQuery}&sp=EgJAAQ%3D%3D";

            $response = Http::withHeaders(self::getBrowserHeaders())->timeout(7)->get($url);

            if (!$response->successful()) {
                Log::warning("YouTube search request failed for query: {$cleanQuery} with status: " . $response->status());
                return [];
            }

            return $this->parseSearchResultsHtml($response->body(), $limit);
        } catch (\Throwable $e) {
            Log::error("YouTube live search failed for query {$cleanQuery}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Parse YouTube HTML search results into array of live stream records.
     */
    public function parseSearchResultsHtml(string $html, int $limit = 35): array
    {
        if (empty($html)) {
            return [];
        }

        $data = null;
        if (preg_match('/var ytInitialData = ({.*?});<\/script>/s', $html, $matches) || preg_match('/ytInitialData\s*=\s*({.+?});/s', $html, $matches)) {
            $data = json_decode($matches[1], true);
        }

        if (!$data) {
            return [];
        }

        $contents = $data['contents']['twoColumnSearchResultsRenderer']['primaryContents']['sectionListRenderer']['contents'] ?? [];
        $videos = [];

        foreach ($contents as $section) {
            $items = $section['itemSectionRenderer']['contents'] ?? [];
            foreach ($items as $item) {
                if (isset($item['videoRenderer'])) {
                    $v = $item['videoRenderer'];
                    $videoId = $v['videoId'] ?? null;
                    if (!$videoId) {
                        continue;
                    }

                    $badges = $v['badges'] ?? [];
                    $overlays = $v['thumbnailOverlays'] ?? [];
                    
                    $isLive = false;
                    foreach ($overlays as $overlay) {
                        if (isset($overlay['thumbnailOverlayTimeStatusRenderer'])) {
                            $style = $overlay['thumbnailOverlayTimeStatusRenderer']['style'] ?? '';
                            if ($style === 'LIVE' || $style === 'LIVE_NOW') {
                                $isLive = true;
                            }
                        }
                    }
                    foreach ($badges as $b) {
                        $label = $b['metadataBadgeRenderer']['label'] ?? '';
                        $style = $b['metadataBadgeRenderer']['style'] ?? '';
                        if (stripos($label, 'LIVE') !== false || stripos($style, 'LIVE') !== false) {
                            $isLive = true;
                        }
                    }

                    if ($isLive) {
                        $title = $v['title']['runs'][0]['text'] ?? ($v['headline']['simpleText'] ?? 'Live Stream');
                        
                        $ownerText = $v['ownerText'] ?? null;
                        $channelName = $ownerText['runs'][0]['text'] ?? ($v['shortBylineText']['runs'][0]['text'] ?? 'Streamer');
                        
                        // Extract handle & channelId if available in navigationEndpoint
                        $nav = $ownerText['runs'][0]['navigationEndpoint']['browseEndpoint'] ?? ($v['shortBylineText']['runs'][0]['navigationEndpoint']['browseEndpoint'] ?? null);
                        $canonical = $nav['canonicalBaseUrl'] ?? null;
                        $browseId = $nav['browseId'] ?? null;
                        $handle = null;
                        if ($canonical && str_starts_with($canonical, '/@')) {
                            $handle = ltrim($canonical, '/');
                        }

                        // Extract viewers count safely
                        $viewers = 'Live';
                        if (isset($v['viewCountText']['runs']) && is_array($v['viewCountText']['runs'])) {
                            $viewers = trim(implode('', array_column($v['viewCountText']['runs'], 'text')));
                        } elseif (isset($v['viewCountText']['simpleText'])) {
                            $viewers = trim($v['viewCountText']['simpleText']);
                        } elseif (isset($v['shortViewCountText']['simpleText'])) {
                            $viewers = trim($v['shortViewCountText']['simpleText']);
                        }

                        $viewersCount = 0;
                        if (preg_match('/(\d[\d.,]*)\s*(?:menonton|watching)/iu', $viewers, $vm)) {
                            $viewersCount = (int) preg_replace('/[^\d]/', '', $vm[1]);
                        } elseif (str_contains(strtolower($viewers), 'menonton') || str_contains(strtolower($viewers), 'watching')) {
                            $viewersCount = (int) preg_replace('/[^\d]/', '', $viewers);
                        }

                        // Extract description snippet
                        $description = '';
                        if (isset($v['detailedMetadataSnippets'][0]['snippetText']['runs']) && is_array($v['detailedMetadataSnippets'][0]['snippetText']['runs'])) {
                            $description = trim(implode('', array_column($v['detailedMetadataSnippets'][0]['snippetText']['runs'], 'text')));
                        } elseif (isset($v['descriptionSnippet']['runs']) && is_array($v['descriptionSnippet']['runs'])) {
                            $description = trim(implode('', array_column($v['descriptionSnippet']['runs'], 'text')));
                        } elseif (isset($v['descriptionSnippet']['simpleText'])) {
                            $description = trim($v['descriptionSnippet']['simpleText']);
                        }

                        $videos[] = [
                            'video_id' => $videoId,
                            'title' => $title,
                            'channel_name' => $channelName,
                            'handle' => $handle,
                            'channel_id' => $browseId,
                            'thumbnail_url' => "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg",
                            'viewers' => $viewers,
                            'viewers_count' => $viewersCount,
                            'description' => $description,
                            'status' => 'LIVE',
                        ];

                        if (count($videos) >= $limit) {
                            break 2;
                        }
                    }
                }
            }
        }

        return $videos;
    }

    /**
     * Fetch complete details (full description, title, viewers) for a specific video ID.
     */
    public function scrapeVideoDetails(string $videoId): ?array
    {
        $cleanId = trim($videoId);
        if (strlen($cleanId) !== 11) {
            return null;
        }

        try {
            $response = Http::withHeaders(self::getBrowserHeaders())->timeout(7)->get("https://www.youtube.com/watch?v={$cleanId}");

            if (!$response->successful()) {
                return null;
            }

            $body = $response->body();
            $playerJson = $this->extractPlayerResponse($body);
            $title = trim((string) ($playerJson['videoDetails']['title'] ?? '')) ?: $this->extractTitle($body);
            $description = $this->extractDescription($body);
            $viewersCount = $this->extractViewersCount($body);
            $channelId = trim((string) ($playerJson['videoDetails']['channelId'] ?? '')) ?: $this->extractChannelId($body);

            return [
                'video_id' => $cleanId,
                'channel_id' => self::isValidYouTubeChannelId($channelId) ? $channelId : null,
                'title' => $title,
                'description' => $description,
                'viewers_count' => $viewersCount,
                'started_at' => $this->extractStartedAt($body),
                'thumbnail_url' => "https://i.ytimg.com/vi/{$cleanId}/hqdefault.jpg",
            ];
        } catch (\Throwable $e) {
            Log::error("Failed to scrape video details for {$cleanId}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Extract actual live broadcast start timestamp (ISO-8601) from YouTube watch page HTML.
     */
    public function extractStartedAt(string $html): ?string
    {
        if (empty($html)) {
            return null;
        }

        if (preg_match('/ytInitialPlayerResponse\s*=\s*({.+?});/s', $html, $m)) {
            $playerJson = json_decode($m[1], true);
            $startTs = $playerJson['microformat']['playerMicroformatRenderer']['liveBroadcastDetails']['startTimestamp'] ?? null;
            if (is_string($startTs) && trim($startTs) !== '') {
                return trim($startTs);
            }
        }

        if (preg_match('/"startTimestamp"\s*:\s*"([^"]+)"/', $html, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Extract title from YouTube HTML.
     */
    private function extractTitle(string $html): ?string
    {
        if (preg_match('/<title>(.*?)<\/title>/', $html, $matches)) {
            $title = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
            $clean = trim(preg_replace('/\s*-\s*YouTube$/i', '', $title));
            if ($clean !== '' && strcasecmp($clean, 'YouTube') !== 0) {
                return $clean;
            }
        }
        return null;
    }

    /**
     * Extract channel ID (browseId UC...) from YouTube HTML.
     */
    private function extractChannelId(string $html): ?string
    {
        $playerJson = $this->extractPlayerResponse($html);
        $playerChannelId = trim((string) ($playerJson['videoDetails']['channelId'] ?? ($playerJson['microformat']['playerMicroformatRenderer']['externalChannelId'] ?? '')));
        if (self::isValidYouTubeChannelId($playerChannelId)) {
            return $playerChannelId;
        }
        if (preg_match('/<meta itemprop="channelId" content="(UC[A-Za-z0-9_-]{22})">/i', $html, $matches)) {
            return $matches[1];
        }
        if (preg_match('/"channelId":"(UC[A-Za-z0-9_-]{22})"/', $html, $matches) || preg_match('/"externalId":"(UC[A-Za-z0-9_-]{22})"/', $html, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Extract stream description from YouTube HTML.
     */
    public function extractDescription(string $html): string
    {
        if (preg_match('/"shortDescription":\s*"((?:[^"\\\\]|\\\\.)*)"/s', $html, $matches)) {
            $decoded = json_decode('"' . $matches[1] . '"');
            if (is_string($decoded) && trim($decoded) !== '') {
                return trim($decoded);
            }
            $stripped = stripcslashes($matches[1]);
            if (trim($stripped) !== '') {
                return trim($stripped);
            }
        }

        if (preg_match('/"attributedDescription":\s*\{\s*"content":\s*"((?:[^"\\\\]|\\\\.)*)"/s', $html, $matches)) {
            $decoded = json_decode('"' . $matches[1] . '"');
            if (is_string($decoded) && trim($decoded) !== '') {
                return trim($decoded);
            }
            $stripped = stripcslashes($matches[1]);
            if (trim($stripped) !== '') {
                return trim($stripped);
            }
        }

        if (preg_match('/<meta name="description" content="([^"]*)">/i', $html, $matches)) {
            return trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'));
        }

        return '';
    }

    /**
     * Extract live concurrent viewers count from YouTube HTML.
     */
    public function extractViewersCount(string $html): int
    {
        if (empty($html)) {
            return 0;
        }

        // Method 1: Parse ytInitialData JSON for live videoPrimaryInfoRenderer
        if (preg_match('/ytInitialData\s*=\s*({.+?});/s', $html, $m)) {
            $data = json_decode($m[1], true);
            if ($data) {
                $contents = $data['contents']['twoColumnWatchNextResults']['results']['results']['contents'] ?? [];
                foreach ($contents as $c) {
                    if (isset($c['videoPrimaryInfoRenderer']['viewCount']['videoViewCountRenderer'])) {
                        $vv = $c['videoPrimaryInfoRenderer']['viewCount']['videoViewCountRenderer'];
                        $runsJson = json_encode($vv['viewCount']['runs'] ?? []);
                        if (!empty($vv['isLive']) || str_contains($runsJson, 'menonton') || str_contains($runsJson, 'watching')) {
                            if (isset($vv['originalViewCount']) && is_numeric($vv['originalViewCount'])) {
                                return (int) $vv['originalViewCount'];
                            }
                            if (isset($vv['viewCount']['runs']) && is_array($vv['viewCount']['runs'])) {
                                $fullText = implode('', array_column($vv['viewCount']['runs'], 'text'));
                                if (preg_match('/(\d[\d.,]*)/', $fullText, $num)) {
                                    return (int) preg_replace('/[^\d]/', '', $num[1]);
                                }
                            }
                        }
                    }
                }
            }
        }

        // Method 2: Match videoViewCountRenderer with watching / menonton
        if (preg_match('/"videoViewCountRenderer":\{"viewCount":\{"runs":\[\{"text":"([^"]+)"\},\{"text":"[^"]*(?:menonton|watching|live)[^"]*"\}/iu', $html, $matches)) {
            return (int) preg_replace('/[^\d]/', '', $matches[1]);
        }

        // Method 3: Match concurrentViewers JSON field
        if (preg_match('/"concurrentViewers":"(\d+)"/', $html, $matches)) {
            return (int) $matches[1];
        }

        // Method 4: Match videoViewCountRenderer with originalViewCount if isLive is true
        if (preg_match('/"videoViewCountRenderer":\{"viewCount":\{"runs":\[\{"text":"([^"]+)"\}\],"isLive":true/i', $html, $matches)) {
            return (int) preg_replace('/[^\d]/', '', $matches[1]);
        }

        return 0;
    }

    /**
     * Fetch latest offline video / replay / VOD for a collection of officers.
     * Uses parallel HTTP pooling with 30-minute caching per officer.
     *
     * @param iterable $officers
     * @param int $limit
     * @return array
     */
    /**
     * Batch fetch the latest LIVE STREAM archives (past broadcasts) for offline officers.
     * Targets exclusively the /@handle/streams tab with freshness and roleplay relevance filtering.
     *
     * @param iterable $officers
     * @param int $limit
     * @return array
     */
    public function fetchLatestOfficerVideos(iterable $officers, int $limit = 100): array
    {
        $officerList = collect($officers);
        if ($officerList->isEmpty()) {
            return [];
        }

        $results = [];
        $uncachedOfficers = collect();

        // 1. Check cache first
        foreach ($officerList as $officer) {
            $cached = Cache::get("officer_latest_vod_{$officer->id}");
            if ($cached && is_array($cached) && !empty($cached['video_id'])) {
                $results[$officer->id] = $cached;
            } else {
                $uncachedOfficers->push($officer);
            }
        }

        // 2. Fetch for uncached in parallel chunks
        if ($uncachedOfficers->isNotEmpty()) {
            $chunks = $uncachedOfficers->chunk(10);

            $isStreamTooOld = function (string $timeText): bool {
                $t = strtolower($timeText);
                if (str_contains($t, 'tahun') || str_contains($t, 'year') || str_contains($t, 'thn')) {
                    return true;
                }
                if (str_contains($t, 'bulan') || str_contains($t, 'month') || str_contains($t, 'bln')) {
                    return true;
                }
                // Reject VOD replays older than 2 weeks (14 days)
                if (preg_match('/([2-9]|[1-9][0-9])\s*(minggu|week|mgg)/i', $t)) {
                    return true;
                }
                return false;
            };

            $calculateRelevanceScore = function (string $title): int {
                if (empty($title)) return 0;
                $rawText = $title;
                if (class_exists('Normalizer')) {
                    $rawText = Normalizer::normalize($rawText, Normalizer::FORM_KD) ?? $rawText;
                }
                $t = mb_strtolower(preg_replace('/\p{M}/u', '', $rawText), 'UTF-8');

                $highScoreKeywords = [
                    '#imeroleplay', '#imepolice', '#imerp', '#imesheriff', '#ime',
                    'imeroleplay', 'imepolice', 'imerp', 'imesheriff',
                    'ime roleplay', 'ime police', 'ime rp',
                    'lspd', 'bcso', 'sasp', 'sapr'
                ];

                foreach ($highScoreKeywords as $kw) {
                    if (str_contains($t, $kw)) {
                        return 10;
                    }
                }

                $mediumScoreKeywords = [
                    'police', 'polisi', 'patrol', 'patroli', 'cop', 'dinas', 'reserse',
                    'satlantas', 'k9', 'swat', 'srt', 'trooper', '10-8', 'officer', 'sheriff'
                ];

                $score = 0;
                foreach ($mediumScoreKeywords as $kw) {
                    if (str_contains($t, $kw)) {
                        $score += 3;
                    }
                }

                return $score;
            };

            $cleanTimeText = function (string $rawTime): string {
                $clean = preg_replace('/^(Streaming|Streamed|Disiarkan)\s+/i', '', trim($rawTime));
                if (!$clean) return 'Baru saja';

                $lower = strtolower($clean);
                $isIndonesian = str_contains($lower, 'lalu');

                if (preg_match('/(\d+)/', $lower, $m)) {
                    $num = (int)$m[1];

                    if (str_contains($lower, 'tahun') || str_contains($lower, 'year') || preg_match('/\b\d+\s*(?:y|thn|th)\b/', $lower)) {
                        return "{$num} tahun yang lalu";
                    }
                    if (str_contains($lower, 'bulan') || str_contains($lower, 'month') || preg_match('/\b\d+\s*(?:mo|bln)\b/', $lower)) {
                        return "{$num} bulan yang lalu";
                    }
                    if (str_contains($lower, 'minggu') || str_contains($lower, 'week') || preg_match('/\b\d+\s*w\b/', $lower)) {
                        return "{$num} minggu yang lalu";
                    }
                    if (str_contains($lower, 'hari') || str_contains($lower, 'day') || ($isIndonesian && preg_match('/\b\d+\s*h\b/', $lower)) || (!$isIndonesian && preg_match('/\b\d+\s*d\b/', $lower))) {
                        return "{$num} hari yang lalu";
                    }
                    if (str_contains($lower, 'jam') || str_contains($lower, 'hour') || ($isIndonesian && preg_match('/\b\d+\s*j\b/', $lower)) || (!$isIndonesian && preg_match('/\b\d+\s*h\b/', $lower))) {
                        return "{$num} jam yang lalu";
                    }
                    if (str_contains($lower, 'menit') || str_contains($lower, 'minute') || str_contains($lower, 'min') || preg_match('/\b\d+\s*m\b/', $lower)) {
                        return "{$num} menit yang lalu";
                    }
                    if (str_contains($lower, 'detik') || str_contains($lower, 'second') || str_contains($lower, 'sec') || preg_match('/\b\d+\s*s\b/', $lower)) {
                        return "{$num} detik yang lalu";
                    }
                }

                return $clean;
            };

            foreach ($chunks as $chunk) {
                try {
                    $responses = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($chunk) {
                        foreach ($chunk as $officer) {
                            $cleanHandle = ltrim($officer->handle, '@');
                            $pool->as($officer->id)
                                ->withHeaders(array_merge(self::getBrowserHeaders(), [
                                    'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
                                ]))
                                ->timeout(6)
                                ->get("https://www.youtube.com/@{$cleanHandle}/streams");
                        }
                    });

                    foreach ($chunk as $officer) {
                        $res = $responses[$officer->id] ?? null;
                        if (!$res instanceof \Illuminate\Http\Client\Response || !$res->successful()) {
                            continue;
                        }

                        $html = $res->body();
                        $candidateStreams = [];

                        // Method A: Parse ytInitialData JSON
                        if (preg_match('/var ytInitialData = ({.*?});<\/script>/s', $html, $m)) {
                            $data = json_decode($m[1], true);
                            $tabs = $data['contents']['twoColumnBrowseResultsRenderer']['tabs'] ?? [];
                            foreach ($tabs as $tab) {
                                if (!empty($tab['tabRenderer']['selected'])) {
                                    $contents = $tab['tabRenderer']['content']['richGridRenderer']['contents'] ?? [];
                                    foreach ($contents as $c) {
                                        // Modern Lockup View Model
                                        $lockup = $c['richItemRenderer']['content']['lockupViewModel'] ?? null;
                                        if ($lockup && !empty($lockup['contentId'])) {
                                            $vId = $lockup['contentId'];
                                            $title = $lockup['metadata']['lockupMetadataViewModel']['title']['content'] ?? '';
                                            $timeText = '';
                                            $metaRows = $lockup['metadata']['lockupMetadataViewModel']['metadata']['contentMetadataViewModel']['metadataRows'] ?? [];
                                            foreach ($metaRows as $row) {
                                                foreach ($row['metadataParts'] ?? [] as $part) {
                                                    $txt = $part['text']['content'] ?? '';
                                                    if (stripos($txt, 'streaming') !== false || stripos($txt, 'streamed') !== false || stripos($txt, 'lalu') !== false || stripos($txt, 'ago') !== false) {
                                                        $timeText = $txt;
                                                    }
                                                }
                                            }
                                            $candidateStreams[] = [
                                                'video_id' => $vId,
                                                'title' => html_entity_decode(strip_tags($title), ENT_QUOTES, 'UTF-8'),
                                                'time_text' => $timeText,
                                            ];
                                        }

                                        // Video Renderer fallback
                                        $vr = $c['richItemRenderer']['content']['videoRenderer'] ?? null;
                                        if ($vr && !empty($vr['videoId'])) {
                                            $candidateStreams[] = [
                                                'video_id' => $vr['videoId'],
                                                'title' => html_entity_decode(strip_tags($vr['title']['runs'][0]['text'] ?? $vr['title']['simpleText'] ?? ''), ENT_QUOTES, 'UTF-8'),
                                                'time_text' => $vr['publishedTimeText']['simpleText'] ?? '',
                                            ];
                                        }
                                    }
                                }
                            }
                        }

                        // Method B: Direct regex fallback if ytInitialData parsing was empty
                        if (empty($candidateStreams)) {
                            if (preg_match_all('/"videoId":"([A-Za-z0-9_-]{11})"/s', $html, $allVids)) {
                                $uniqueVids = array_slice(array_unique($allVids[1] ?? []), 0, 5);
                                foreach ($uniqueVids as $vId) {
                                    $pos = strpos($html, $vId);
                                    if ($pos !== false) {
                                        $snippet = substr($html, $pos, 4000);
                                        $title = '';
                                        if (preg_match('/"title":\s*\{\s*"content":\s*"([^"]+)"/s', $snippet, $tm)) {
                                            $title = html_entity_decode(strip_tags($tm[1]), ENT_QUOTES, 'UTF-8');
                                        } elseif (preg_match('/"title":\s*\{\s*"runs":\s*\[\s*\{\s*"text":\s*"([^"]+)"/s', $snippet, $tm)) {
                                            $title = html_entity_decode(strip_tags($tm[1]), ENT_QUOTES, 'UTF-8');
                                        }
                                        $timeText = '';
                                        if (preg_match('/"simpleText":\s*"(Streaming[^"]+|[^"]+lalu|[^"]+ago)"/i', $snippet, $pm)) {
                                            $timeText = $pm[1];
                                        }
                                        if ($title) {
                                            $candidateStreams[] = [
                                                'video_id' => $vId,
                                                'title' => $title,
                                                'time_text' => $timeText,
                                            ];
                                        }
                                    }
                                }
                            }
                        }

                        // Filter candidate streams: finished (not live or scheduled), fresh (< 30 days),
                        // IME RP / police content (relevance >= 3) and passing the same patrol check
                        // as "Sedang live", so a stream rejected there cannot surface here as a replay.
                        $validCandidates = array_values(array_filter($candidateStreams, function ($s) use ($isStreamTooOld, $calculateRelevanceScore, $officer) {
                            if (empty($s['video_id']) || ! self::isFinishedStreamTimeText($s['time_text']) || $isStreamTooOld($s['time_text'])) {
                                return false;
                            }
                            if ($calculateRelevanceScore($s['title']) < 3) {
                                return false;
                            }
                            return $this->isPolicePatrolStream($s['title'], '', $officer);
                        }));

                        if (!empty($validCandidates)) {
                            // Pick the latest stream chronologically that passed relevance checks
                            $best = $validCandidates[0];
                            foreach ($validCandidates as $cand) {
                                if ($calculateRelevanceScore($cand['title']) >= 10) {
                                    $best = $cand;
                                    break;
                                }
                            }

                            $timeLabel = $cleanTimeText($best['time_text']);
                            $vId = $best['video_id'];

                            $vodData = [
                                'id' => 'vod-' . $officer->id . '-' . $vId,
                                'video_id' => $vId,
                                'title' => $best['title'] ?: ($officer->officer_name . ' - Patrol Archive Replay'),
                                'thumbnail' => "https://i.ytimg.com/vi/{$vId}/hqdefault.jpg",
                                'status' => 'OFFLINE_VOD',
                                'incident_code' => $timeLabel ? "Streaming {$timeLabel}" : '10-7 Patrol Replay',
                                'streamed_at' => $timeLabel,
                                'description' => "Arsip siaran langsung patroli kepolisian oleh {$officer->officer_name} ({$timeLabel})",
                                'viewers_count' => 0,
                                'officer' => [
                                    'id' => $officer->id,
                                    'channel_id' => $officer->channel_id,
                                    'handle' => $officer->handle,
                                    'streamer_name' => $officer->streamer_name,
                                    'officer_name' => $officer->officer_name,
                                    'callsign' => $officer->callsign,
                                    'badge_number' => $officer->badge_number,
                                    'department' => $officer->department,
                                    'rank' => $officer->rank,
                                    'station' => $officer->station,
                                    'avatar_url' => $officer->avatar_url,
                                    'subscriber_count' => $officer->subscriber_count,
                                    'subscriber_count_text' => $officer->subscriber_count_text,
                                ],
                            ];

                            // Cache for 30 minutes
                            Cache::put("officer_latest_vod_{$officer->id}", $vodData, 1800);
                            $results[$officer->id] = $vodData;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error("Failed to batch fetch latest officer past live streams: " . $e->getMessage());
                }
            }
        }

        $sortedResults = array_values($results);
        usort($sortedResults, function ($a, $b) {
            $timeA = self::parseRelativeTimeToSeconds($a['streamed_at'] ?? $a['incident_code'] ?? '');
            $timeB = self::parseRelativeTimeToSeconds($b['streamed_at'] ?? $b['incident_code'] ?? '');
            return $timeA <=> $timeB;
        });

        return array_slice($sortedResults, 0, $limit);
    }

    /**
     * Parse relative time string (e.g. "2 jam yang lalu", "1 hari yang lalu", "30 mins ago") to estimated seconds ago.
     */
    public static function parseRelativeTimeToSeconds(?string $str): int
    {
        if (empty($str)) {
            return 999999999;
        }
        $text = mb_strtolower(trim($str), 'UTF-8');
        if (str_contains($text, 'baru saja') || str_contains($text, 'just now') || str_contains($text, 'sedang tayang')) {
            return 0;
        }

        if (preg_match('/(\d+)/', $text, $matches)) {
            $num = (int) $matches[1];
            if (str_contains($text, 'tahun') || str_contains($text, 'year') || str_contains($text, 'thn')) {
                return $num * 31536000;
            }
            if (str_contains($text, 'bulan') || str_contains($text, 'month') || str_contains($text, 'bln')) {
                return $num * 2592000;
            }
            if (str_contains($text, 'minggu') || str_contains($text, 'week') || str_contains($text, 'mgg')) {
                return $num * 604800;
            }
            if (str_contains($text, 'hari') || str_contains($text, 'day') || str_contains($text, 'hr')) {
                return $num * 86400;
            }
            if (str_contains($text, 'jam') || str_contains($text, 'hour') || str_contains($text, 'j')) {
                return $num * 3600;
            }
            if (str_contains($text, 'menit') || str_contains($text, 'min') || str_contains($text, 'm')) {
                return $num * 60;
            }
            if (str_contains($text, 'detik') || str_contains($text, 'sec') || str_contains($text, 's')) {
                return $num;
            }
        }

        return 999999999;
    }

    /**
     * Parse numerical subscriber count from localized YouTube string.
     * e.g., "559 subscriber" -> 559, "1,4 rb subscriber" -> 1400, "61 rb subscriber" -> 61000, "1.2M subscribers" -> 1200000
     */
    public static function parseSubscriberCount(?string $text): ?int
    {
        if (empty($text)) {
            return null;
        }

        $clean = str_replace(["\xc2\xa0", "\u{00a0}", "&nbsp;"], ' ', $text);
        $clean = strtolower(trim($clean));
        $clean = preg_replace('/\s*(subscriber|subscribers|pelanggan).*$/iu', '', $clean);
        $clean = trim($clean);

        if (empty($clean) || !preg_match('/[0-9]/', $clean)) {
            return null;
        }

        if (str_contains($clean, 'rb') || str_contains($clean, 'ribu') || str_contains($clean, 'k') || str_contains($clean, 'jt') || str_contains($clean, 'juta') || str_contains($clean, 'm')) {
            $numPart = preg_replace('/[^0-9.,]/', '', $clean);
            $numPart = str_replace(',', '.', $numPart);
            $val = (float) $numPart;

            if (str_contains($clean, 'rb') || str_contains($clean, 'ribu') || str_contains($clean, 'k')) {
                return (int) round($val * 1000);
            }
            if (str_contains($clean, 'jt') || str_contains($clean, 'juta') || str_contains($clean, 'm')) {
                return (int) round($val * 1000000);
            }
        }

        $digits = preg_replace('/[^0-9]/', '', $clean);
        return !empty($digits) ? (int) $digits : null;
    }

    /**
     * Extract subscriber count and text from raw YouTube channel page HTML.
     */
    public static function extractSubscriberCountFromHtml(string $html): array
    {
        $patterns = [
            '/"accessibilityLabel":"([0-9.,\s\x{00a0}]+(?:\s*(?:ribu|rb|jt|juta|k|m))?\s*(?:subscriber|subscribers|pelanggan)[^"]*)"/iu',
            '/"content":"([0-9.,\s\x{00a0}]+(?:\s*(?:ribu|rb|jt|juta|k|m))?\s*(?:subscriber|subscribers|pelanggan)[^"]*)"/iu',
            '/"subscriberCountText":\{"accessibility":\{"accessibilityData":\{"label":"([^"]+)"\}\}/iu',
            '/"subscriberCountText":\{"simpleText":"([^"]+)"\}/iu',
            '/"subscriberCountText":\{"runs":\[\{"text":"([^"]+)"\}/iu',
            '/([0-9]+[0-9.,\s\x{00a0}]*(?:\s*(?:rb|ribu|k|m|jt|juta))?\s*(?:subscriber|subscribers|pelanggan))/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $m)) {
                $raw = trim($m[1]);
                $count = self::parseSubscriberCount($raw);
                if ($count !== null && $count > 0) {
                    return ['text' => $raw, 'count' => $count];
                }
            }
        }

        return ['text' => null, 'count' => null];
    }

    /**
     * Fetch complete channel info (channel ID, avatar, title, subscribers) by handle or URL.
     */
    public function fetchChannelInfo(string $query): ?array
    {
        $query = trim($query);
        if (empty($query)) {
            return null;
        }

        // Determine URL & normalized handle
        $normalizedHandle = null;
        $url = null;

        // 1. If full URL (e.g. https://www.youtube.com/@handle or youtube.com/@handle)
        if (preg_match('/(?:https?:\/\/)?(?:www\.)?youtube\.com\/(?:@([a-zA-Z0-9_.-]+)|channel\/(UC[a-zA-Z0-9_-]{22})|c\/([a-zA-Z0-9_.-]+)|user\/([a-zA-Z0-9_.-]+))/i', $query, $matches)) {
            if (!empty($matches[1])) {
                $normalizedHandle = '@' . $matches[1];
                $url = "https://www.youtube.com/@{$matches[1]}";
            } elseif (!empty($matches[2])) {
                $url = "https://www.youtube.com/channel/{$matches[2]}";
            } elseif (!empty($matches[3])) {
                $url = "https://www.youtube.com/c/{$matches[3]}";
            } elseif (!empty($matches[4])) {
                $url = "https://www.youtube.com/user/{$matches[4]}";
            }
        }

        if (!$url) {
            if (str_starts_with($query, 'http://') || str_starts_with($query, 'https://')) {
                $url = $query;
            } elseif (str_starts_with($query, 'UC') && strlen($query) === 24) {
                $url = "https://www.youtube.com/channel/{$query}";
            } else {
                $cleanHandle = ltrim($query, '@');
                $cleanHandle = preg_replace('/[^a-zA-Z0-9_.-]/', '', $cleanHandle);
                $normalizedHandle = '@' . $cleanHandle;
                $url = "https://www.youtube.com/@{$cleanHandle}";
            }
        }

        try {
            $response = Http::withHeaders(self::getBrowserHeaders())->timeout(10)->get($url);
            if (!$response->successful()) {
                return null;
            }

            $html = $response->body();

            // Extract channel ID
            $channelId = null;
            if (preg_match('/"externalId":"(UC[a-zA-Z0-9_-]{22})"/i', $html, $m)) {
                $channelId = $m[1];
            } elseif (preg_match('/"channelId":"(UC[a-zA-Z0-9_-]{22})"/i', $html, $m)) {
                $channelId = $m[1];
            } elseif (preg_match('/itemprop="channelId"\s+content="(UC[a-zA-Z0-9_-]{22})"/i', $html, $m)) {
                $channelId = $m[1];
            } elseif (preg_match('/<link rel="alternate" type="application\/rss\+xml" title="RSS" href="https:\/\/www\.youtube\.com\/feeds\/videos\.xml\?channel_id=(UC[a-zA-Z0-9_-]{22})"/i', $html, $m)) {
                $channelId = $m[1];
            }

            // Extract channel title / streamer name
            $title = null;
            if (preg_match('/<meta property="og:title" content="([^"]+)"/i', $html, $m)) {
                $title = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
            } elseif (preg_match('/"channelMetadataRenderer":\{"title":"([^"]+)"/i', $html, $m)) {
                $title = $m[1];
            }

            // Extract avatar URL
            $avatarUrl = null;
            if (preg_match('/"avatar":\{"thumbnails":\[\{"url":"([^"]+)"/i', $html, $m)) {
                $avatarUrl = $m[1];
            } elseif (preg_match('/<meta property="og:image" content="([^"]+)"/i', $html, $m)) {
                $avatarUrl = $m[1];
            }

            // Extract canonical handle
            $canonicalHandle = $normalizedHandle;
            if (preg_match('/"canonicalBaseUrl":"\/(@[a-zA-Z0-9_.-]+)"/i', $html, $m)) {
                $canonicalHandle = $m[1];
            }

            // Extract subscribers
            $subs = self::extractSubscriberCountFromHtml($html);

            return [
                'channel_id' => $channelId,
                'handle' => $canonicalHandle ?: ($normalizedHandle ?: '@' . ltrim($query, '@')),
                'streamer_name' => $title,
                'avatar_url' => $avatarUrl,
                'subscriber_count' => $subs['count'],
                'subscriber_count_text' => $subs['text'],
            ];
        } catch (\Throwable $e) {
            Log::error("Failed to fetch YouTube channel info for [{$query}]: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Verify whether a live stream title/description matches IME Roleplay keywords & hashtags.
     */
    public function isImeRpContent(string $title, string $description = ''): bool
    {
        $rawText = $title . ' ' . $description;
        if (class_exists('Normalizer')) {
            $rawText = Normalizer::normalize($rawText, Normalizer::FORM_KD) ?? $rawText;
        }
        $text = mb_strtolower(preg_replace('/\p{M}/u', '', $rawText), 'UTF-8');

        $policeKeywords = [
            '#imepolice', 'imepolice', 'ime police',
            '#imesheriff', 'imesheriff', 'ime sheriff',
            'lspd', 'lssd', 'bcso', 'sasp', 'sapr', 'park ranger', 'parkranger',
            'police', 'polisi', 'patrol', 'patroli', 'cop', 'dinas', 'reserse',
            'satlantas', '10-8', 'sheriff', 'trooper', 'officer'
        ];

        foreach ($policeKeywords as $kw) {
            if (str_contains($text, $kw)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A finished stream on a channel's Streams tab always carries a relative time
     * ("Streaming 3 jam yang lalu" / "Streamed 3 hours ago"). Live ("123 sedang
     * menonton") and scheduled entries do not, so they must not be listed as replays.
     */
    public static function isFinishedStreamTimeText(?string $timeText): bool
    {
        return (bool) preg_match('/\b(lalu|ago)\b/iu', (string) $timeText);
    }

    /**
     * Verify whether a live stream title/description represents an active 10-8 Police Duty stream
     * vs a Badside / Non-Police stream.
     */
    public function isPolicePatrolStream(string $title, string $description = '', ?\App\Models\Officer $officer = null): bool
    {
        // Admin Override: If officer has bypass_hashtag_check active, always treat stream as valid 10-8 Police Patrol
        if ($officer && $officer->bypass_hashtag_check) {
            return true;
        }

        // Only evaluate the stream title (ignore default channel descriptions)
        $rawText = $title;
        if (class_exists('Normalizer')) {
            $rawText = Normalizer::normalize($rawText, Normalizer::FORM_KD) ?? $rawText;
        }
        $text = mb_strtolower(preg_replace('/\p{M}/u', '', $rawText), 'UTF-8');

        // 0. The streamer's own #imepolice tag is an explicit opt-in and wins over
        //    badside words: "Rampok tapi polisi2an dulu #imepolice" is a patrol, and
        //    "rampok" can just as well mean chasing robbers.
        if (preg_match('/#\s*imepolice\b/u', $text)) {
            return true;
        }

        // 1. Badside / Non-Police Exclusion Signals
        $badsideExclusions = [
            'badside', 'bad side', 'rampok', 'perampok', 'robb', 'heist',
            'mafia', 'begal', 'gangster', 'gengster', 'ems', 'dokter',
            'mekanik', 'bengkel', 'civilian', 'warga'
        ];

        // 2. Explicit Police 10-8 Duty Signals
        $policeDutySignals = [
            '#imepolice', 'imepolice', 'ime police',
            '10-8', '108', 'on duty', 'onduty',
            '#lspd', 'lspd', '#lssd', 'lssd', '#bcso', 'bcso', '#sasp', 'sasp', '#sapr', 'sapr',
            'patroli', 'polisi', 'sheriff', 'trooper', 'swat', 'k9'
        ];

        $hasPoliceSignal = false;
        foreach ($policeDutySignals as $sig) {
            if (str_contains($text, $sig)) {
                $hasPoliceSignal = true;
                break;
            }
        }

        // If badside exclusion keyword is present, exclude stream unless officer has bypass flag
        foreach ($badsideExclusions as $bad) {
            if (str_contains($text, $bad)) {
                return false;
            }
        }

        // Must have explicit police duty signal in title
        return $hasPoliceSignal;
    }

    /**
     * List of blacklisted YouTube channel IDs / handles that must NEVER be synced or matched.
     */
    public static array $blacklistedChannels = [
        'UCfWJd57ZpsLB9skmiDmFlQQ', // @falldie24 / Kanata (Memories RP)
        '@falldie24',
        'falldie24',
        '@windahbasudara',
        'windahbasudara',
        'windah basudara',
        '@mplindonesia',
        'mplindonesia',
        'mpl indonesia',
        '@mobilelegendsbangbang',
        'mobile legends: bang bang',
        'mobile legends indonesia',
    ];

    /**
     * Check if a YouTube stream or channel is blacklisted.
     */
    public function isBlacklistedStream(array|string $streamOrHandle): bool
    {
        $channelId = '';
        $handle = '';
        $channelName = '';

        if (is_array($streamOrHandle)) {
            $channelId = trim($streamOrHandle['channel_id'] ?? '');
            $handle = strtolower(ltrim(trim($streamOrHandle['handle'] ?? ''), '@'));
            $channelName = strtolower(trim($streamOrHandle['channel_name'] ?? ''));
        } elseif (is_string($streamOrHandle)) {
            $handle = strtolower(ltrim(trim($streamOrHandle), '@'));
            if (str_starts_with($streamOrHandle, 'UC')) {
                $channelId = trim($streamOrHandle);
            }
        }

        foreach (self::$blacklistedChannels as $blocked) {
            $cleanBlocked = strtolower(ltrim(trim($blocked), '@'));
            if (!empty($channelId) && $channelId === $blocked) {
                return true;
            }
            if (!empty($handle) && $handle === $cleanBlocked) {
                return true;
            }
            if (!empty($channelName) && str_contains($channelName, $cleanBlocked)) {
                return true;
            }
        }

        return false;
    }
}

