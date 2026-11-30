<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Past-paper catalogue (docs/LIBRARY_RIGHTS_CHECK.md): index and link only. Each row is one file on a publisher's own
 * site, described by grade, subject, year, sitting, paper number, kind and language. No file is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('past_papers', function (Blueprint $table) {
            $table->id();
            $table->string('publisher', 20)->index();
            $table->string('curriculum', 20)->default('za-caps');
            $table->unsignedTinyInteger('grade');
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->string('subject_label', 160);
            $table->string('variant', 120)->nullable();
            $table->unsignedSmallInteger('year');
            $table->string('session', 30);
            $table->unsignedTinyInteger('paper_number')->nullable();
            $table->string('kind', 20);
            $table->char('paper_key', 40)->index(); // one paper: its question paper, memo and extras share this key
            $table->string('languages', 60)->nullable(); // ",af,en," so a LIKE on ",en," is exact on every driver
            $table->string('title');
            $table->text('source_url');
            $table->char('source_url_hash', 64)->unique();
            $table->text('source_page_url')->nullable();
            $table->string('link_status', 20)->default('unchecked');
            $table->timestamp('link_checked_at')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['grade', 'subject_label', 'year']);
            $table->index(['year', 'session']);
            $table->index(['is_active', 'grade']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('past_papers');
    }
};
