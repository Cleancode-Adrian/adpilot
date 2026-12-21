<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formularz „darmowy audyt” (zgoda na kontakt przy leadzie), strona klienta pod jednym linkiem,
 * kontrola wyglądu stron (zrzuty), kalendarz zadań do subskrypcji.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('contact_name', 120)->nullable();
            $table->timestamp('consent_at')->nullable();   // zgoda na kontakt z formularza na stronie
            $table->string('consent_ip', 45)->nullable();
            $table->text('consent_text')->nullable();      // dokładna treść zgody, którą zaznaczono
            $table->timestamp('report_sent_at')->nullable(); // raport wysłany osobie, która o niego poprosiła
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->string('portal_token', 48)->nullable()->unique();
            $table->json('visual_urls')->nullable(); // dodatkowe podstrony do kontroli wyglądu (strona główna zawsze)
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('calendar_token', 48)->nullable()->unique();
        });
        Schema::create('visual_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('status', 10)->default('new'); // new (jest wzór) | ok | changed | error
            $table->float('diff')->nullable();            // odsetek zmienionego obrazu (0–100)
            $table->timestamp('baseline_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->index(['client_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visual_checks');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['calendar_token']);
            $table->dropColumn('calendar_token');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['portal_token']);
            $table->dropColumn(['portal_token', 'visual_urls']);
        });
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['contact_name', 'consent_at', 'consent_ip', 'consent_text', 'report_sent_at']));
    }
};
