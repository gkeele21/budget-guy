<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_transactions', function (Blueprint $table) {
            $table->unsignedTinyInteger('due_day')->nullable()->after('next_date');
        });

        foreach (DB::table('recurring_transactions')->get(['id', 'next_date']) as $row) {
            DB::table('recurring_transactions')
                ->where('id', $row->id)
                ->update(['due_day' => Carbon::parse($row->next_date)->day]);
        }
    }

    public function down(): void
    {
        Schema::table('recurring_transactions', function (Blueprint $table) {
            $table->dropColumn('due_day');
        });
    }
};
