<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Rozliczenia: pozycja rozliczana ostatniego dnia miesiąca (termin zawsze wypada na koniec miesiąca). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_items', function (Blueprint $table) {
            $table->boolean('end_of_month')->default(false);
        });
        // Abonamenty miesięczne są rozliczane ostatniego dnia miesiąca – termin przechodzi na koniec swojego miesiąca
        foreach (DB::table('billing_items')->where('type', 'subscription')->where('period', 'monthly')->get(['id', 'next_date']) as $item) {
            DB::table('billing_items')->where('id', $item->id)->update([
                'end_of_month' => true,
                'next_date' => $item->next_date ? date('Y-m-t', strtotime((string) $item->next_date)) : null,
                'reminded_for' => null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('billing_items', fn (Blueprint $table) => $table->dropColumn('end_of_month'));
    }
};
