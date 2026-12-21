<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Automatyzacje: raport z prac tworzony sam na koniec miesiąca, status kontroli wysyłany z panelu. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('work_report_mode', 10)->default('off'); // off | draft (utwórz szkic) | send (utwórz i wyślij klientowi)
        });
        Schema::table('care_tasks', function (Blueprint $table) {
            $table->timestamp('status_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('care_tasks', fn (Blueprint $table) => $table->dropColumn('status_sent_at'));
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('work_report_mode'));
    }
};
