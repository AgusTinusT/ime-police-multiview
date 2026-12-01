<?php

namespace Tests\Feature;

use App\Models\SupportDonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SupportPageTest extends TestCase
{
    use RefreshDatabase;
    public function test_support_page_renders_config_driven_sections(): void
    {
        config([
            'support.monthly_costs' => [
                ['label' => 'VPS', 'amount' => 150000],
                ['label' => 'Domain', 'amount' => 20000],
            ],
            'support.goals' => [
                ['key' => 'vps', 'title' => 'Upgrade VPS', 'target' => 1000000, 'collected' => 250000, 'status' => 'active'],
                ['key' => 'event', 'title' => 'Event Top 3', 'target' => null, 'collected' => 0, 'status' => 'weird'],
            ],
            'support.perks' => [['title' => 'Nama di dinding']],
            'support.supporters' => [['name' => 'Alpha']],
        ]);

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Support')
            ->where('monthlyTotal', 170000)
            ->where('goals.0.percent', 25)
            ->where('goals.1.percent', null)
            ->where('goals.1.status', 'planned')
            ->where('perks.0.icon', 'heart')
            ->where('supporters.0.name', 'Alpha'));
    }

    public function test_total_is_hidden_while_any_cost_is_unknown(): void
    {
        config(['support.monthly_costs' => [
            ['label' => 'VPS', 'amount' => 150000],
            ['label' => 'Domain', 'amount' => null],
        ]]);

        $this->get('/dukung')->assertInertia(fn (Assert $page) => $page
            ->where('monthlyTotal', null)
            ->where('monthlyCosts.1.amount', null));
    }

    public function test_sponsored_cost_counts_as_zero_and_keeps_labels(): void
    {
        config([
            'support.monthly_costs' => [
                ['label' => 'VPS', 'amount' => 50000, 'covered_by' => 'Ditanggung pengembang'],
                ['label' => 'Domain', 'sponsor' => 'MotionLife'],
            ],
            'support.costs_note' => 'Donasi untuk event.',
        ]);

        $this->get('/dukung')->assertInertia(fn (Assert $page) => $page
            ->where('monthlyTotal', 50000)
            ->where('monthlyCosts.0.covered_by', 'Ditanggung pengembang')
            ->where('monthlyCosts.1.amount', 0)
            ->where('monthlyCosts.1.sponsor', 'MotionLife')
            ->where('costsNote', 'Donasi untuk event.'));
    }

    public function test_old_support_urls_redirect(): void
    {
        $this->get('/donate')->assertRedirect('/dukung');
        $this->get('/support')->assertRedirect('/dukung');
    }

    public function test_bagibagi_leaderboard_populates_supporters_and_active_goal(): void
    {
        Http::fake([
            'https://bagibagi.co/api/partnerintegration/top-donator/streamkey*' => Http::response([
                'data' => [
                    ['userName' => 'Seseorang', 'amount' => 80000, 'isVerified' => false, 'isAnonymous' => true],
                    ['userName' => 'SultanLSPD', 'amount' => 300000, 'isVerified' => true, 'isAnonymous' => false],
                    ['userName' => '   ', 'amount' => 20000, 'isVerified' => false, 'isAnonymous' => true],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200),
        ]);

        config([
            'support.bagibagi.stream_key' => 'test_stream_key_123',
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Event Top 3', 'target' => 500000, 'collected' => 50000, 'status' => 'active'],
                ['key' => 'next-goal', 'title' => 'Second Active', 'target' => 500000, 'collected' => 0, 'status' => 'active'],
            ],
            'support.supporters' => [
                ['name' => 'ManualSponsor', 'note' => 'Sponsor awal'],
            ],
        ]);

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Support')
            ->where('leaderboardSynced', true)
            ->where('goals.0.collected', 450000)
            ->where('goals.0.percent', 90)
            ->where('goals.1.collected', 0)
            ->has('supporters', 4)
            ->where('supporters.0.rank', 1)
            ->where('supporters.0.name', 'SultanLSPD')
            ->where('supporters.0.amount', 300000)
            ->where('supporters.0.is_verified', true)
            ->where('supporters.1.rank', 2)
            ->where('supporters.1.name', 'Seseorang')
            ->where('supporters.2.name', 'Seseorang')
            ->where('supporters.3.rank', null)
            ->where('supporters.3.name', 'ManualSponsor')
            ->where('supporters.3.note', 'Sponsor awal'));

        Http::assertSent(fn ($request) => $request->url() === 'https://bagibagi.co/api/partnerintegration/top-donator/streamkey?streamkey=test_stream_key_123');
    }

    public function test_bagibagi_accepts_full_copied_endpoint_url_in_stream_key_env(): void
    {
        $fullUrl = 'https://bagibagi.co/api/partnerintegration/top-donator/streamkey?streamkey=copied_full_url_key';

        Http::fake([
            $fullUrl => Http::response([
                'data' => [
                    ['userName' => 'KomandanBudi', 'amount' => 150000, 'isVerified' => true, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200),
        ]);

        config(['support.bagibagi.stream_key' => $fullUrl]);

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leaderboardSynced', true)
            ->where('supporters.0.name', 'KomandanBudi')
            ->where('supporters.0.amount', 150000));

        Http::assertSentCount(1);
    }

    public function test_bagibagi_validation_failure_or_error_gracefully_falls_back_to_config(): void
    {
        Http::fake([
            'https://bagibagi.co/api/partnerintegration/top-donator/streamkey*' => Http::response([
                'data' => null,
                'success' => false,
                'message' => 'Validation Failed',
            ], 422),
        ]);

        config([
            'support.bagibagi.stream_key' => 'invalid_key',
            'support.updated_at' => '2026-11-21',
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Event Top 3', 'target' => 500000, 'collected' => 100000, 'status' => 'active'],
            ],
            'support.supporters' => [
                ['name' => 'FallbackDonor'],
            ],
        ]);

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leaderboardSynced', false)
            ->where('updatedAt', '2026-11-21')
            ->where('goals.0.collected', 100000)
            ->has('supporters', 1)
            ->where('supporters.0.name', 'FallbackDonor'));
    }

    public function test_bagibagi_serves_stale_cache_when_upstream_temporarily_fails(): void
    {
        Http::fakeSequence()
            ->push([
                'data' => [
                    ['userName' => 'CachedDonor', 'amount' => 200000, 'isVerified' => true, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200)
            ->pushStatus(503);

        config([
            'support.bagibagi.stream_key' => 'stale_test_key',
            'support.bagibagi.cache_ttl' => 60,
        ]);

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leaderboardSynced', true)
            ->where('supporters.0.name', 'CachedDonor'));

        // Simulate fresh cache expiry while keeping 24h stale cache intact.
        $url = 'https://bagibagi.co/api/partnerintegration/top-donator/streamkey?streamkey=stale_test_key';
        $hash = substr(sha1($url), 0, 16);
        Cache::forget("bagibagi:leaderboard:fresh:{$hash}");

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leaderboardSynced', true)
            ->where('supporters.0.name', 'CachedDonor')
            ->where('supporters.0.amount', 200000));
    }

    public function test_support_highlight_api_returns_active_goal_and_top_three_supporters(): void
    {
        Http::fake([
            'https://bagibagi.co/api/partnerintegration/top-donator/streamkey*' => Http::response([
                'data' => [
                    ['userName' => 'DonorSatu', 'amount' => 150000, 'isVerified' => true, 'isAnonymous' => false],
                    ['userName' => 'DonorDua', 'amount' => 75000, 'isVerified' => false, 'isAnonymous' => false],
                    ['userName' => 'ucupmeletup', 'amount' => 25000, 'isVerified' => false, 'isAnonymous' => true],
                    ['userName' => 'DonorEmpat', 'amount' => 10000, 'isVerified' => false, 'isAnonymous' => true],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200),
        ]);

        config([
            'support.bagibagi.stream_key' => 'highlight_key_123',
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Hadiah Top 1-3 Patroli', 'target' => 500000, 'collected' => 0, 'status' => 'active'],
            ],
            'support.supporters' => [
                ['name' => 'DonorLima'],
            ],
        ]);

        $this->getJson('/api/v1/support/highlight')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.visible', true)
            ->assertJsonPath('data.leaderboard_synced', true)
            ->assertJsonPath('data.goal.key', 'event-top-patrol')
            ->assertJsonPath('data.goal.collected', 260000)
            ->assertJsonPath('data.goal.percent', 52)
            ->assertJsonCount(3, 'data.top_supporters')
            ->assertJsonPath('data.top_supporters.0.name', 'DonorSatu')
            ->assertJsonPath('data.top_supporters.2.name', 'ucupmeletup')
            ->assertJsonPath('data.total_supporters', 5)
            ->assertJsonPath('data.extra_supporters_count', 2)
            ->assertJsonPath('data.support_url', '/dukung');
    }

    public function test_support_highlight_api_marks_invisible_when_no_goals_or_supporters_exist(): void
    {
        config([
            'support.bagibagi.stream_key' => null,
            'support.goals' => [],
            'support.supporters' => [],
        ]);

        $this->getJson('/api/v1/support/highlight')
            ->assertOk()
            ->assertJsonPath('data.visible', false)
            ->assertJsonPath('data.goal', null)
            ->assertJsonCount(0, 'data.top_supporters');
    }

    public function test_stored_donations_persist_across_monthly_bagibagi_reset_and_aggregate_same_donor(): void
    {
        // Simulasikan 3 donasi dari bulan November 2026 yang sudah tersimpan di database
        SupportDonation::create([
            'goal_key' => 'event-top-patrol',
            'period' => '2026-11',
            'donor_key' => 'ucupmeletup',
            'name' => 'ucupmeletup',
            'amount' => 9500,
            'source' => 'bagibagi',
            'donated_at' => '2026-11-25 07:11:00',
        ]);
        SupportDonation::create([
            'goal_key' => 'event-top-patrol',
            'period' => '2026-11',
            'donor_key' => 'ahmad suramat',
            'name' => 'Ahmad Suramat',
            'amount' => 5000,
            'source' => 'bagibagi',
            'donated_at' => '2026-11-25 11:09:00',
        ]);
        SupportDonation::create([
            'goal_key' => 'event-top-patrol',
            'period' => '2026-11',
            'donor_key' => 'kiki turamat',
            'name' => 'Kiki Turamat',
            'amount' => 2000,
            'source' => 'bagibagi',
            'donated_at' => '2026-11-25 11:17:00',
        ]);

        // Masuk 1 Desember 2026: API BagiBagi reset dan mengembalikan data kosong []
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));

        Http::fakeSequence()
            ->push(['data' => [], 'success' => true, 'message' => 'Success'], 200)
            ->push([
                'data' => [
                    ['userName' => 'ucupmeletup', 'amount' => 10000, 'isVerified' => false, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200);

        config([
            'support.bagibagi.stream_key' => 'monthly_persist_key',
            'support.bagibagi.cache_ttl' => 0,
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Event Top 3', 'target' => 100000, 'collected' => 0, 'status' => 'active'],
            ],
            'support.supporters' => [],
        ]);

        // 1. Meski BagiBagi mengembalikan [], 3 donasi November tetap tampil (total 16.500)
        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('leaderboardSynced', true)
            ->where('goals.0.collected', 16500)
            ->where('goals.0.percent', 16)
            ->has('supporters', 3)
            ->where('supporters.0.name', 'ucupmeletup')
            ->where('supporters.0.amount', 9500)
            ->where('supporters.1.name', 'Ahmad Suramat')
            ->where('supporters.2.name', 'Kiki Turamat'));

        // 2. Saat ucupmeletup donasi lagi 10.000 di bulan Desember, totalnya digabung jadi 19.500 (total event 26.500)
        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('goals.0.collected', 26500)
            ->has('supporters', 3)
            ->where('supporters.0.name', 'ucupmeletup')
            ->where('supporters.0.amount', 19500));
    }

    public function test_support_reset_event_command_archives_donations_and_prevents_same_month_reimport(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));

        Http::fakeSequence()
            ->push([
                'data' => [
                    ['userName' => 'SultanEvent', 'amount' => 100000, 'isVerified' => true, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200)
            // Setelah event direset di bulan sama, BagiBagi masih mengembalikan 100.000 yang lama
            ->push([
                'data' => [
                    ['userName' => 'SultanEvent', 'amount' => 100000, 'isVerified' => true, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200)
            // Lalu SultanEvent berdonasi tambahan 25.000 (total bulanan BagiBagi jadi 125.000)
            ->push([
                'data' => [
                    ['userName' => 'SultanEvent', 'amount' => 125000, 'isVerified' => true, 'isAnonymous' => false],
                ],
                'success' => true,
                'message' => 'Success',
            ], 200);

        config([
            'support.bagibagi.stream_key' => 'reset_event_key',
            'support.bagibagi.cache_ttl' => 0,
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Event Top 3', 'target' => 100000, 'collected' => 0, 'status' => 'active'],
            ],
            'support.supporters' => [],
        ]);

        // Event #1 terisi penuh Rp 100.000
        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('goals.0.collected', 100000)
            ->where('goals.0.percent', 100));

        // Reset event setelah selesai
        $this->artisan('support:reset-event')->assertSuccessful();

        // Sync ulang di bulan sama: 100.000 lama tidak boleh masuk lagi (event #2 mulai dari 0)
        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('goals.0.collected', 0)
            ->has('supporters', 0));

        // Donasi baru 25.000 di bulan sama -> hanya selisih 25.000 yang masuk ke event #2
        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('goals.0.collected', 25000)
            ->has('supporters', 1)
            ->where('supporters.0.name', 'SultanEvent')
            ->where('supporters.0.amount', 25000));
    }

    public function test_november_seeder_and_add_donation_command_populate_database(): void
    {
        config([
            'support.bagibagi.stream_key' => null,
            'support.goals' => [
                ['key' => 'event-top-patrol', 'title' => 'Event Top 3', 'target' => 100000, 'collected' => 0, 'status' => 'active'],
            ],
            'support.supporters' => [],
        ]);

        $this->seed(\Database\Seeders\November2026DonationsSeeder::class);
        $this->artisan('support:add-donation', [
            'name' => 'DonaturTambahan',
            'amount' => 13500,
            '--period' => '2026-12',
            '--date' => '2026-12-01 10:00:00',
        ])->assertSuccessful();

        $this->get('/dukung')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('goals.0.collected', 30000)
            ->where('goals.0.percent', 30)
            ->has('supporters', 4)
            ->where('supporters.0.name', 'DonaturTambahan')
            ->where('supporters.1.name', 'ucupmeletup'));
    }
}
