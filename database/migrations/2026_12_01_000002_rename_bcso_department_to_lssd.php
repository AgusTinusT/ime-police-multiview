<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agencies')) {
            $hasLssd = DB::table('agencies')->where('agency_code', 'LSSD')->exists();
            if (! $hasLssd) {
                DB::table('agencies')
                    ->where('agency_code', 'BCSO')
                    ->update([
                        'agency_code' => 'LSSD',
                        'agency_name' => 'Los Santos Sheriff Department',
                    ]);
            }
        }

        if (Schema::hasTable('officers')) {
            DB::table('officers')
                ->where('department', 'BCSO')
                ->update(['department' => 'LSSD']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('agencies')) {
            $hasBcso = DB::table('agencies')->where('agency_code', 'BCSO')->exists();
            if (! $hasBcso) {
                DB::table('agencies')
                    ->where('agency_code', 'LSSD')
                    ->update([
                        'agency_code' => 'BCSO',
                        'agency_name' => 'Blaine County Sheriff Office',
                    ]);
            }
        }

        if (Schema::hasTable('officers')) {
            DB::table('officers')
                ->where('department', 'LSSD')
                ->update(['department' => 'BCSO']);
        }
    }
};
