<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zadania stałe w rytmie tygodniowym (np. kontrola sklepu 3× w tygodniu), w n-ty dzień tygodnia miesiąca
 * i w ostatni dzień roboczy – oraz checklista przy zadaniu (każdy punkt: OK / UWAGA / BŁĄD + komentarz).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_templates', function (Blueprint $table) {
            $table->json('weekdays')->nullable();           // dni tygodnia 1 (pon) – 7 (nd) dla „co tydzień” / „n-ty dzień tygodnia”
            $table->unsignedTinyInteger('nth')->nullable(); // który w miesiącu (np. 2. poniedziałek)
            $table->date('starts_on')->nullable();          // od kiedy obowiązuje
            $table->string('kind', 20)->nullable();         // full|quick|updates|summary – rodzaj kontroli (do statusu i podsumowania)
            $table->json('checklist')->nullable();
        });
        Schema::table('care_tasks', function (Blueprint $table) {
            $table->string('slot', 10)->default('');        // termin z harmonogramu (RRRR-MM-DD) – kilka zadań z jednego szablonu w miesiącu
            $table->string('kind', 20)->nullable();
            $table->json('checklist')->nullable();
            $table->unique(['care_template_id', 'period', 'slot'], 'care_tasks_template_period_slot_unique');
        });
        Schema::table('care_tasks', function (Blueprint $table) {
            $table->dropUnique(['care_template_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::table('care_tasks', function (Blueprint $table) {
            $table->dropUnique('care_tasks_template_period_slot_unique');
            $table->dropColumn(['slot', 'kind', 'checklist']);
        });
        Schema::table('care_templates', function (Blueprint $table) {
            $table->dropColumn(['weekdays', 'nth', 'starts_on', 'kind', 'checklist']);
        });
    }
};
