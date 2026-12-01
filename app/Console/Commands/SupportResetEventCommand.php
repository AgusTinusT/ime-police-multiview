<?php

namespace App\Console\Commands;

use App\Models\SupportDonation;
use App\Services\BagibagiLeaderboardService;
use Illuminate\Console\Command;

class SupportResetEventCommand extends Command
{
    protected $signature = 'support:reset-event
        {goal_key? : Key event di config/support.php (default: goal aktif pertama)}
        {--delete : Hapus permanen baris donasi alih-alih mengarsipkan}';

    protected $description = 'Arsipkan atau hapus donasi tersimpan setelah event dukungan mencapai target dan selesai.';

    public function handle(BagibagiLeaderboardService $bagibagi): int
    {
        $goalKey = $this->argument('goal_key') ?: $bagibagi->resolveActiveGoalKey();
        $query = SupportDonation::activeForGoal($goalKey);
        $count = $query->count();

        if ($count === 0) {
            $this->info("Tidak ada donasi aktif untuk event '{$goalKey}'.");

            return self::SUCCESS;
        }

        if ($this->option('delete')) {
            $query->delete();
            $action = 'dihapus permanen';
        } else {
            $query->update(['archived_at' => now()]);
            $action = 'diarsipkan';
        }

        $bagibagi->clearCache();

        $this->info("{$count} catatan donasi untuk event '{$goalKey}' berhasil {$action}.");

        return self::SUCCESS;
    }
}
