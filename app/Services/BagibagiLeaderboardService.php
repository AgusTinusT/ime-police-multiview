<?php

namespace App\Services;

use App\Models\SupportDonation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class BagibagiLeaderboardService
{
    private const STALE_TTL_SECONDS = 86400;
    private const BACKOFF_TTL_SECONDS = 60;

    /**
     * Ambil daftar top donatur dari endpoint partner BagiBagi, simpan ke database lokal
     * agar tidak hilang saat BagiBagi mereset periode bulanan, lalu kembalikan agregasi
     * seluruh donasi aktif untuk event/goal berjalan.
     *
     * @return array{
     *     enabled: bool,
     *     synced: bool,
     *     synced_date: ?string,
     *     donators: array<int, array{rank: int, name: string, amount: int, is_verified: bool, is_anonymous: bool}>,
     *     total_amount: int
     * }
     */
    public function getLeaderboard(?string $goalKey = null): array
    {
        $resolvedGoalKey = $goalKey ?: $this->resolveActiveGoalKey();
        $url = $this->resolveEndpointUrl();
        $remoteResult = null;

        if ($url !== null) {
            $remoteResult = $this->fetchCachedOrRemote($url, $resolvedGoalKey);
        }

        if ($this->hasDonationsTable()) {
            $stored = $this->loadAggregatedFromDatabase($resolvedGoalKey);

            return [
                'enabled' => $url !== null,
                'synced' => $remoteResult['synced'] ?? false,
                'synced_date' => $remoteResult['synced_date'] ?? ($stored['latest_date'] ?? null),
                'donators' => $stored['donators'] ?? [],
                'total_amount' => $stored['total_amount'] ?? 0,
            ];
        }

        if ($remoteResult !== null) {
            return $remoteResult;
        }

        return $this->emptyResult(enabled: false);
    }

    /**
     * Tentukan goal_key aktif pertama dari config/support.php.
     */
    public function resolveActiveGoalKey(): string
    {
        $goals = config('support.goals', []);

        foreach ($goals as $goal) {
            if (($goal['status'] ?? '') === 'active' && ($goal['auto_collect'] ?? true) && ! empty($goal['key'])) {
                return (string) $goal['key'];
            }
        }

        if (! empty($goals[0]['key'])) {
            return (string) $goals[0]['key'];
        }

        return 'event-top-patrol';
    }

    /**
     * Hapus cache leaderboard BagiBagi untuk endpoint saat ini.
     */
    public function clearCache(): void
    {
        $url = $this->resolveEndpointUrl();

        if ($url === null) {
            return;
        }

        $hash = substr(sha1($url), 0, 16);
        Cache::forget("bagibagi:leaderboard:fresh:{$hash}");
        Cache::forget("bagibagi:leaderboard:stale:{$hash}");
        Cache::forget("bagibagi:leaderboard:backoff:{$hash}");
    }

    /**
     * Menerima baik streamKey mentah maupun URL lengkap hasil salin dari dashboard BagiBagi.
     */
    public function resolveEndpointUrl(): ?string
    {
        $raw = trim((string) config('support.bagibagi.stream_key', ''));

        if ($raw === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $raw) === 1) {
            return $raw;
        }

        $endpoint = rtrim(
            (string) config(
                'support.bagibagi.endpoint',
                'https://bagibagi.co/api/partnerintegration/top-donator/streamkey'
            ),
            '?&'
        );

        $separator = str_contains($endpoint, '?') ? '&' : '?';

        return $endpoint . $separator . http_build_query(['streamkey' => $raw]);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     synced: bool,
     *     synced_date: ?string,
     *     donators: array<int, array{rank: int, name: string, amount: int, is_verified: bool, is_anonymous: bool}>,
     *     total_amount: int
     * }
     */
    private function fetchCachedOrRemote(string $url, string $goalKey): array
    {
        $hash = substr(sha1($url), 0, 16);
        $freshKey = "bagibagi:leaderboard:fresh:{$hash}";
        $staleKey = "bagibagi:leaderboard:stale:{$hash}";
        $backoffKey = "bagibagi:leaderboard:backoff:{$hash}";

        $ttl = max(0, (int) config('support.bagibagi.cache_ttl', 300));

        if ($ttl > 0) {
            $cached = Cache::get($freshKey);
            if (is_array($cached)) {
                return $cached;
            }

            if (Cache::has($backoffKey)) {
                $stale = Cache::get($staleKey);

                return is_array($stale) ? $stale : $this->emptyResult(enabled: true);
            }
        }

        $fetched = $this->fetchFromRemote($url);

        if ($fetched !== null) {
            $this->persistSnapshot($goalKey, $fetched['donators']);

            if ($ttl > 0) {
                Cache::put($freshKey, $fetched, $ttl);
                Cache::put($staleKey, $fetched, self::STALE_TTL_SECONDS);
            }

            return $fetched;
        }

        if ($ttl > 0) {
            Cache::put($backoffKey, true, self::BACKOFF_TTL_SECONDS);
            $stale = Cache::get($staleKey);
            if (is_array($stale)) {
                return $stale;
            }
        }

        return $this->emptyResult(enabled: true);
    }

    /**
     * Simpan snapshot donatur bulan berjalan ke tabel support_donations.
     *
     * @param  array<int, array{rank: int, name: string, amount: int, is_verified: bool, is_anonymous: bool}>  $donators
     */
    private function persistSnapshot(string $goalKey, array $donators): void
    {
        if (empty($donators) || ! $this->hasDonationsTable()) {
            return;
        }

        $period = now()->format('Y-m');
        $now = now();
        $anonIndex = 1;

        foreach ($donators as $item) {
            $amount = (int) ($item['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $isAnonymous = (bool) ($item['is_anonymous'] ?? false);
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                $name = 'Seseorang';
                $isAnonymous = true;
            }

            $donorKey = $isAnonymous
                ? 'anon#' . $anonIndex++
                : mb_strtolower($name);

            // Jika event sudah pernah di-reset pada bulan yang sama, kurangi nominal
            // yang sudah diarsipkan agar donasi event sebelumnya tidak masuk lagi.
            $alreadyArchived = (int) SupportDonation::query()
                ->where('goal_key', $goalKey)
                ->where('period', $period)
                ->where('donor_key', $donorKey)
                ->where('source', 'bagibagi')
                ->whereNotNull('archived_at')
                ->sum('amount');

            $activeAmount = $amount - $alreadyArchived;
            if ($activeAmount <= 0) {
                continue;
            }

            $existing = SupportDonation::query()
                ->where('goal_key', $goalKey)
                ->where('period', $period)
                ->where('donor_key', $donorKey)
                ->where('source', 'bagibagi')
                ->whereNull('archived_at')
                ->first();

            if ($existing) {
                $existing->update([
                    'name' => $name,
                    'amount' => max($existing->amount, $activeAmount),
                    'is_verified' => $existing->is_verified || (bool) ($item['is_verified'] ?? false),
                    'is_anonymous' => $isAnonymous,
                    'donated_at' => $now,
                ]);
            } else {
                SupportDonation::create([
                    'goal_key' => $goalKey,
                    'period' => $period,
                    'donor_key' => $donorKey,
                    'name' => $name,
                    'amount' => $activeAmount,
                    'is_verified' => (bool) ($item['is_verified'] ?? false),
                    'is_anonymous' => $isAnonymous,
                    'source' => 'bagibagi',
                    'donated_at' => $now,
                ]);
            }
        }
    }

    /**
     * Agregasi seluruh donasi aktif (lintas bulan) untuk event berjalan dari database.
     *
     * @return array{
     *     donators: array<int, array{rank: int, name: string, amount: int, is_verified: bool, is_anonymous: bool}>,
     *     total_amount: int,
     *     latest_date: ?string
     * }|null
     */
    private function loadAggregatedFromDatabase(string $goalKey): ?array
    {
        if (! $this->hasDonationsTable()) {
            return null;
        }

        $records = SupportDonation::activeForGoal($goalKey)
            ->orderByDesc('donated_at')
            ->orderByDesc('id')
            ->get();

        if ($records->isEmpty()) {
            return null;
        }

        $grouped = [];

        foreach ($records as $record) {
            $groupKey = $record->is_anonymous
                ? "anon:{$record->period}:{$record->donor_key}:{$record->id}"
                : 'named:' . mb_strtolower(trim($record->name));

            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'name' => $record->name,
                    'amount' => (int) $record->amount,
                    'is_verified' => (bool) $record->is_verified,
                    'is_anonymous' => (bool) $record->is_anonymous,
                ];
            } else {
                $grouped[$groupKey]['amount'] += (int) $record->amount;
                $grouped[$groupKey]['is_verified'] = $grouped[$groupKey]['is_verified'] || (bool) $record->is_verified;
            }
        }

        $rows = collect(array_values($grouped))
            ->filter(fn (array $item) => $item['amount'] > 0)
            ->sortByDesc('amount')
            ->values()
            ->map(fn (array $item, int $index) => array_merge(['rank' => $index + 1], $item))
            ->all();

        $latestTimestamp = $records
            ->map(fn (SupportDonation $r) => $r->donated_at ?? $r->updated_at)
            ->filter()
            ->max();

        return [
            'donators' => $rows,
            'total_amount' => array_sum(array_column($rows, 'amount')),
            'latest_date' => $latestTimestamp?->toDateString(),
        ];
    }

    private function hasDonationsTable(): bool
    {
        try {
            return Schema::hasTable('support_donations');
        } catch (\Throwable) {
            return false;
        }
    }

    private function fetchFromRemote(string $url): ?array
    {
        $timeout = max(1, (int) config('support.bagibagi.timeout', 5));

        try {
            $response = Http::acceptJson()
                ->timeout($timeout)
                ->get($url);

            if (! $response->successful()) {
                Log::warning('BagiBagi leaderboard HTTP error', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            $payload = $response->json();

            if (! is_array($payload) || ($payload['success'] ?? false) !== true || ! is_array($payload['data'] ?? null)) {
                Log::warning('BagiBagi leaderboard payload invalid', [
                    'message' => is_array($payload) ? ($payload['message'] ?? null) : 'non-json',
                ]);

                return null;
            }

            $rows = collect($payload['data'])
                ->filter(fn ($item) => is_array($item) && (int) ($item['amount'] ?? 0) > 0)
                ->map(function (array $item) {
                    $name = trim((string) ($item['userName'] ?? ''));

                    return [
                        'name' => $name !== '' ? $name : 'Seseorang',
                        'amount' => (int) $item['amount'],
                        'is_verified' => (bool) ($item['isVerified'] ?? false),
                        'is_anonymous' => (bool) ($item['isAnonymous'] ?? false),
                    ];
                })
                ->sortByDesc('amount')
                ->values()
                ->map(fn (array $item, int $index) => array_merge(['rank' => $index + 1], $item))
                ->all();

            return [
                'enabled' => true,
                'synced' => true,
                'synced_date' => now()->toDateString(),
                'donators' => $rows,
                'total_amount' => array_sum(array_column($rows, 'amount')),
            ];
        } catch (\Throwable $e) {
            Log::warning('BagiBagi leaderboard request exception', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function emptyResult(bool $enabled): array
    {
        return [
            'enabled' => $enabled,
            'synced' => false,
            'synced_date' => null,
            'donators' => [],
            'total_amount' => 0,
        ];
    }
}
