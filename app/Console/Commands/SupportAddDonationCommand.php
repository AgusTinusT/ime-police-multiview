<?php

namespace App\Console\Commands;

use App\Models\SupportDonation;
use App\Services\BagibagiLeaderboardService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SupportAddDonationCommand extends Command
{
    protected $signature = 'support:add-donation
        {name : Nama donatur}
        {amount : Nominal donasi dalam Rupiah (integer)}
        {--period= : Periode YYYY-MM (default: bulan dari --date atau bulan ini)}
        {--goal= : Key event di config/support.php (default: goal aktif pertama)}
        {--date= : Tanggal/waktu donasi, mis. "2026-11-25 11:17:00"}
        {--verified : Tandai donatur terverifikasi}
        {--anonymous : Tandai donatur anonim}';

    protected $description = 'Simpan atau perbarui donasi ke database lokal agar bertahan lintas bulan hingga event selesai.';

    public function handle(BagibagiLeaderboardService $bagibagi): int
    {
        $name = trim((string) $this->argument('name'));
        $amount = (int) $this->argument('amount');

        if ($name === '' || $amount <= 0) {
            $this->error('Nama tidak boleh kosong dan nominal harus lebih besar dari 0.');

            return self::FAILURE;
        }

        $goalKey = $this->option('goal') ?: $bagibagi->resolveActiveGoalKey();
        $donatedAt = $this->option('date') ? Carbon::parse((string) $this->option('date')) : now();
        $period = $this->option('period') ?: $donatedAt->format('Y-m');
        $isAnonymous = (bool) $this->option('anonymous');
        $isVerified = (bool) $this->option('verified');

        $donorKey = $isAnonymous
            ? 'manual-anon-' . $donatedAt->timestamp . '-' . substr(sha1($name . $amount), 0, 6)
            : mb_strtolower($name);

        $existing = SupportDonation::query()
            ->where('goal_key', $goalKey)
            ->where('period', $period)
            ->where('donor_key', $donorKey)
            ->where('source', 'manual')
            ->whereNull('archived_at')
            ->first();

        if ($existing) {
            $existing->update([
                'name' => $name,
                'amount' => $amount,
                'is_verified' => $isVerified,
                'is_anonymous' => $isAnonymous,
                'donated_at' => $donatedAt,
            ]);
            $this->info("Donasi '{$name}' (Rp " . number_format($amount, 0, ',', '.') . ") pada {$period} diperbarui.");
        } else {
            SupportDonation::create([
                'goal_key' => $goalKey,
                'period' => $period,
                'donor_key' => $donorKey,
                'name' => $name,
                'amount' => $amount,
                'is_verified' => $isVerified,
                'is_anonymous' => $isAnonymous,
                'source' => 'manual',
                'donated_at' => $donatedAt,
            ]);
            $this->info("Donasi '{$name}' (Rp " . number_format($amount, 0, ',', '.') . ") pada {$period} disimpan ke event '{$goalKey}'.");
        }

        $bagibagi->clearCache();

        return self::SUCCESS;
    }
}
