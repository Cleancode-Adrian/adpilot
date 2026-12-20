<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Automat leadów: źródło firm dla pary „branża + miasto” – Google (places) albo CEIDG (kod PKD, opcjonalnie tylko nowe firmy). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_campaigns', function (Blueprint $table) {
            $table->string('source', 20)->default('places');
            $table->string('pkd', 120)->nullable();
            $table->unsignedSmallInteger('months')->nullable(); // CEIDG: firmy założone w ostatnich N miesiącach
            $table->dropUnique(['industry', 'city']);
            $table->unique(['source', 'industry', 'city']);
        });
    }

    public function down(): void
    {
        Schema::table('lead_campaigns', function (Blueprint $table) {
            $table->dropUnique(['source', 'industry', 'city']);
            $table->unique(['industry', 'city']);
            $table->dropColumn(['source', 'pkd', 'months']);
        });
    }
};
