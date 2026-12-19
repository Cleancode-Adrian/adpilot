<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pozyskiwanie klientów: firmy znalezione w Google (albo dodane ręcznie), ich audyt, ocena i pierwsza wiadomość. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('industry', 120)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('address')->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('website_url', 500)->nullable();
            $table->string('source', 20)->default('manual'); // places|manual
            $table->string('place_id', 190)->nullable()->unique(); // identyfikator firmy w Google
            $table->string('maps_url', 500)->nullable();
            $table->float('rating')->nullable();
            $table->unsignedInteger('reviews')->nullable();
            $table->string('status', 20)->default('new'); // new|contacted|replied|won|lost
            $table->unsignedTinyInteger('score')->nullable(); // 0–100: im wyżej, tym więcej do poprawy (lepszy lead)
            $table->json('hooks')->nullable(); // konkretne powody kontaktu
            $table->foreignId('web_audit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('message_subject')->nullable();
            $table->text('message_body')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('followup_at')->nullable();
            $table->timestamp('report_viewed_at')->nullable();
            $table->unsignedInteger('report_views')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
