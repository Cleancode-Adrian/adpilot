<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Automat leadów: lista „branża + miasto”, z której system sam dobiera firmy. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('industry', 120);
            $table->string('city', 120);
            $table->boolean('active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedInteger('found')->default(0);
            $table->unsignedInteger('added')->default(0);
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['industry', 'city']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->boolean('sent_auto')->default(false); // wiadomość wysłał automat
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('sent_auto'));
        Schema::dropIfExists('lead_campaigns');
    }
};
