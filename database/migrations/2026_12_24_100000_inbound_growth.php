<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Klienci bez maili „na zimno”: testy stron, prośby o kontakt, polecenia, listy papierowe z kodem QR. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            $t->string('public_token', 20)->nullable()->unique(); // adres strony z wynikiem: /w/{token}
            $t->string('test', 30)->nullable();                   // który test wypełniła firma
            $t->string('campaign', 40)->nullable();               // skąd przyszła (parametr z w linku)
            $t->foreignId('referred_by')->nullable()->constrained('clients')->nullOnDelete();
            $t->string('contact_channel', 10)->nullable();        // email | letter
            $t->timestamp('wants_contact_at')->nullable();
            $t->string('package', 120)->nullable();
        });
        Schema::table('clients', fn (Blueprint $t) => $t->string('referral_code', 12)->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $t) {
            $t->dropConstrainedForeignId('referred_by');
            $t->dropUnique(['public_token']);
            $t->dropColumn(['public_token', 'test', 'campaign', 'contact_channel', 'wants_contact_at', 'package']);
        });
        Schema::table('clients', function (Blueprint $t) {
            $t->dropUnique(['referral_code']);
            $t->dropColumn('referral_code');
        });
    }
};
