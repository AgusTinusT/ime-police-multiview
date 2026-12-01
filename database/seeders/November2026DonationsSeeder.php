<?php

namespace Database\Seeders;

use App\Models\SupportDonation;
use App\Services\BagibagiLeaderboardService;
use Illuminate\Database\Seeder;

class November2026DonationsSeeder extends Seeder
{
    public function run(): void
    {
        $goalKey = app(BagibagiLeaderboardService::class)->resolveActiveGoalKey();

        $entries = [
            [
                'name' => 'ucupmeletup',
                'amount' => 9500,
                'donated_at' => '2026-11-25 07:11:00',
            ],
            [
                'name' => 'Ahmad Suramat',
                'amount' => 5000,
                'donated_at' => '2026-11-25 11:09:00',
            ],
            [
                'name' => 'Kiki Turamat',
                'amount' => 2000,
                'donated_at' => '2026-11-25 11:17:00',
            ],
        ];

        foreach ($entries as $entry) {
            $donorKey = mb_strtolower($entry['name']);

            SupportDonation::updateOrCreate(
                [
                    'goal_key' => $goalKey,
                    'period' => '2026-11',
                    'donor_key' => $donorKey,
                    'source' => 'bagibagi',
                ],
                [
                    'name' => $entry['name'],
                    'amount' => $entry['amount'],
                    'is_verified' => false,
                    'is_anonymous' => false,
                    'donated_at' => $entry['donated_at'],
                    'archived_at' => null,
                ],
            );
        }

        app(BagibagiLeaderboardService::class)->clearCache();
    }
}
