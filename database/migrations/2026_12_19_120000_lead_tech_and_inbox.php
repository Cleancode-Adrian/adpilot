<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Leady: technologia strony (segmenty), odpowiedzi ze skrzynki nadawcy, rezygnacje. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('tech', 20)->nullable()->index(); // grupa: wordpress, woocommerce, prestashop, laravel, custom, saas, other, none
            $table->string('platform', 60)->nullable();      // dokładna nazwa wykryta w audycie
            $table->timestamp('replied_at')->nullable();
            $table->text('reply_excerpt')->nullable();
            $table->boolean('opted_out')->default(false);     // firma poprosiła o brak kontaktu
        });
        // Tylko wiadomości dopasowane do leadów (odpowiedź, rezygnacja, zwrotka) – reszta skrzynki nie jest zapisywana
        Schema::create('lead_inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->string('message_id', 250)->unique();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12);
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_inbox_messages');
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['tech']);
            $table->dropColumn(['tech', 'platform', 'replied_at', 'reply_excerpt', 'opted_out']);
        });
    }
};
