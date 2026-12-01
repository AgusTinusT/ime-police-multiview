<?php

namespace Tests\Feature\Officer;

use App\Models\ActiveStream;
use App\Models\Officer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HiatusStatusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 1. Officer tanpa last_duty_at tapi created_at 1 hari lalu -> is_hiatus = false.
     */
    public function test_new_officer_without_duty_is_not_hiatus(): void
    {
        $officer = Officer::create([
            'officer_name' => 'Ofc. Rookie',
            'streamer_name' => 'Rookie',
            'handle' => '@rookie',
            'channel_id' => 'UC_ROOKIE',
            'department' => 'LSPD',
            'rank' => 'Cadet',
            'callsign' => '1-R-01',
            'is_active' => true,
            'last_duty_at' => null,
            'created_at' => now()->subDay(),
        ]);

        $this->assertFalse($officer->is_hiatus);
    }

    /**
     * 2. Officer last_duty_at 20 hari lalu & tidak live -> is_hiatus = true.
     */
    public function test_officer_not_on_duty_for_20_days_is_hiatus(): void
    {
        $officer = Officer::create([
            'officer_name' => 'Ofc. Inactive',
            'streamer_name' => 'Inactive',
            'handle' => '@inactive',
            'channel_id' => 'UC_INACTIVE',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '1-A-10',
            'is_active' => true,
            'last_duty_at' => now()->subDays(20),
        ]);

        $this->assertTrue($officer->is_hiatus);
    }

    /**
     * 3. Officer last_duty_at 20 hari lalu tapi sedang live -> is_hiatus = false.
     */
    public function test_officer_not_on_duty_for_20_days_but_live_is_not_hiatus(): void
    {
        $officer = Officer::create([
            'officer_name' => 'Ofc. Returning',
            'streamer_name' => 'Returning',
            'handle' => '@returning',
            'channel_id' => 'UC_RETURNING',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '1-A-11',
            'is_active' => true,
            'last_duty_at' => now()->subDays(20),
        ]);

        ActiveStream::create([
            'officer_id' => $officer->id,
            'channel_id' => $officer->channel_id,
            'video_id' => 'VID_RETURNING_01',
            'title' => 'SASP 10-8 Live Shift',
            'status' => 'LIVE',
        ]);

        $officer->load('activeStream');
        $this->assertFalse($officer->is_hiatus);
    }

    /**
     * 4. Officer last_duty_at 3 hari lalu -> is_hiatus = false.
     */
    public function test_officer_recent_duty_is_not_hiatus(): void
    {
        $officer = Officer::create([
            'officer_name' => 'Ofc. Active',
            'streamer_name' => 'Active',
            'handle' => '@active',
            'channel_id' => 'UC_ACTIVE',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '1-A-12',
            'is_active' => true,
            'last_duty_at' => now()->subDays(3),
        ]);

        $this->assertFalse($officer->is_hiatus);
    }

    /**
     * 5. GET / (Dashboard) -> monthlyLeaderboard.all_top tidak memuat officer hiatus; GET /ranking -> tetap memuat, dengan is_hiatus=true.
     */
    public function test_dashboard_filters_out_hiatus_and_ranking_keeps_hiatus(): void
    {
        // Ranking bulan ini hanya menghitung menit dinas bila last_duty_at di bulan berjalan.
        // Kunci waktu di akhir bulan supaya "25 hari lalu" tetap di bulan yang sama, apa pun tanggal test dijalankan.
        $this->travelTo(now()->endOfMonth()->setTime(12, 0));

        $activeOfficer = Officer::create([
            'officer_name' => 'Ofc. Active Guy',
            'streamer_name' => 'Active Guy',
            'handle' => '@activeguy',
            'channel_id' => 'UC_ACTIVE_GUY',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '1-A-01',
            'is_active' => true,
            'monthly_duty_minutes' => 600,
            'last_duty_at' => now()->subDays(2),
        ]);

        $hiatusOfficer = Officer::create([
            'officer_name' => 'Ofc. Hiatus Veteran',
            'streamer_name' => 'Hiatus Veteran',
            'handle' => '@hiatusvet',
            'channel_id' => 'UC_HIATUS_VET',
            'department' => 'LSPD',
            'rank' => 'Sergeant',
            'callsign' => '1-A-02',
            'is_active' => true,
            'monthly_duty_minutes' => 1200,
            'last_duty_at' => now()->subDays(25),
        ]);

        // Dashboard check
        $dashboardResponse = $this->get('/');
        $dashboardResponse->assertOk();
        $dashboardResponse->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('monthlyLeaderboard.all_top', function ($allTop) use ($activeOfficer, $hiatusOfficer) {
                $ids = collect($allTop)->pluck('id')->all();
                return in_array($activeOfficer->id, $ids) && !in_array($hiatusOfficer->id, $ids);
            })
        );

        // Ranking check
        $rankingResponse = $this->get('/ranking');
        $rankingResponse->assertOk();
        $rankingResponse->assertInertia(fn (Assert $page) => $page
            ->component('Ranking')
            ->where('ranking.duty_month', function ($dutyMonth) use ($hiatusOfficer) {
                $officerItem = collect($dutyMonth)->firstWhere('id', $hiatusOfficer->id);
                return $officerItem && $officerItem['is_hiatus'] === true;
            })
        );
    }

    /**
     * 6. Ubah config(['police.hiatus_days' => 7]) -> test ulang #2 dengan last_duty_at 10 hari lalu -> true.
     */
    public function test_configurable_hiatus_days_threshold(): void
    {
        config(['police.hiatus_days' => 7]);

        $officer = Officer::create([
            'officer_name' => 'Ofc. SevenDays',
            'streamer_name' => 'SevenDays',
            'handle' => '@sevendays',
            'channel_id' => 'UC_SEVENDAYS',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '1-A-20',
            'is_active' => true,
            'last_duty_at' => now()->subDays(10),
        ]);

        $this->assertTrue($officer->is_hiatus);
    }

    /**
     * 7. Reset bulanan (officer:reset-monthly) tidak boleh menghapus last_duty_at
     * sehingga officer lama yang baru live (mis. 11 jam lalu) tidak tiba-tiba dianggap hiatus.
     */
    public function test_monthly_reset_preserves_last_duty_at_and_does_not_mark_recent_officer_as_hiatus(): void
    {
        $lastDuty = now()->subHours(11);

        $recentOfficer = Officer::create([
            'officer_name' => 'Ofc. Ucup Meletup',
            'streamer_name' => 'Ucup Meletup',
            'handle' => '@ucupmeletup',
            'channel_id' => 'UC_UCUP_MELETUP',
            'department' => 'LSPD',
            'rank' => 'Senior Officer',
            'callsign' => '72312',
            'is_active' => true,
            'monthly_duty_minutes' => 420,
            'last_duty_at' => $lastDuty,
            'created_at' => now()->subDays(60),
        ]);

        $inactiveOfficer = Officer::create([
            'officer_name' => 'Ofc. Long Inactive',
            'streamer_name' => 'Long Inactive',
            'handle' => '@longinactive',
            'channel_id' => 'UC_LONG_INACTIVE',
            'department' => 'BCSO',
            'rank' => 'Deputy',
            'callsign' => '72399',
            'is_active' => true,
            'monthly_duty_minutes' => 0,
            'last_duty_at' => now()->subDays(20),
            'created_at' => now()->subDays(60),
        ]);

        $this->artisan('officer:reset-monthly')->assertSuccessful();

        $recentOfficer->refresh();
        $inactiveOfficer->refresh();

        $this->assertEquals(0, $recentOfficer->monthly_duty_minutes);
        $this->assertEquals(420, $recentOfficer->previous_monthly_duty_minutes);
        $this->assertNotNull($recentOfficer->last_duty_at);
        $this->assertEquals($lastDuty->timestamp, $recentOfficer->last_duty_at->timestamp);
        $this->assertFalse($recentOfficer->is_hiatus);

        $this->assertTrue($inactiveOfficer->is_hiatus);
    }

    /**
     * 8. Officer yang terdeteksi live lewat WebSub webhook juga memperbarui last_duty_at,
     * sehingga tidak dianggap hiatus begitu stream berakhir.
     */
    public function test_websub_webhook_updates_last_duty_at_and_clears_hiatus(): void
    {
        $officer = Officer::create([
            'officer_name' => 'Ofc. WebSub Patrol',
            'streamer_name' => 'WebSub Patrol',
            'handle' => '@websubpatrol',
            'channel_id' => 'UC1234567890123456789012',
            'department' => 'LSPD',
            'rank' => 'Officer',
            'callsign' => '72355',
            'is_active' => true,
            'last_duty_at' => now()->subDays(20),
        ]);

        $this->assertTrue($officer->is_hiatus);

        $scraper = \Mockery::mock(\App\Services\YouTubeScraperService::class);
        $scraper->shouldReceive('getBatchStreamsTelemetry')
            ->with(['WebSubLive1'])
            ->andReturn([
                'WebSubLive1' => [
                    'video_id' => 'WebSubLive1',
                    'status' => 'LIVE',
                    'viewers_count' => 42,
                    'title' => 'Patroli LSPD #imepolice',
                    'started_at' => now()->subMinute()->utc()->toIso8601String(),
                ],
            ]);
        $scraper->shouldReceive('scrapeVideoDetails')
            ->with('WebSubLive1')
            ->andReturn([
                'title' => 'Patroli LSPD #imepolice',
                'description' => 'Live patroli #imepolice',
                'started_at' => now()->subMinute()->utc()->toIso8601String(),
            ]);
        $scraper->shouldReceive('isPolicePatrolStream')->andReturn(true);

        (new \App\Jobs\VerifyAndProcessLiveWebhookJob($officer->id, 'WebSubLive1', 'Patroli LSPD #imepolice'))
            ->handle($scraper, app(\App\Services\LiveNotificationTriggerService::class));

        // Simulasikan stream sudah selesai (ENDED)
        ActiveStream::where('officer_id', $officer->id)->update(['status' => 'ENDED']);

        $officer->refresh();
        $this->assertNotNull($officer->last_duty_at);
        $this->assertTrue($officer->last_duty_at->isToday());
        $this->assertFalse($officer->is_hiatus);
    }
}

