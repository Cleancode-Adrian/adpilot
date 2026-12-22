<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Raport z audytu jako załącznik PDF. Szkice sprzed zmiany mają w treści link, więc zostają bez załącznika. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->boolean('attach_report')->default(false)->after('message_body'));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('attach_report'));
    }
};
