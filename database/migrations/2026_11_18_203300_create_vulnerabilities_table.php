<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vulnerabilities', function (Blueprint $table): void {
            $table->id();
            $table->string('cve_id', 30)->unique();
            $table->text('description')->nullable();
            $table->string('nvd_status', 40)->nullable();
            $table->decimal('cvss_score', 3, 1)->nullable()->index();
            $table->string('cvss_severity', 10)->nullable();
            $table->string('cvss_version', 5)->nullable();
            $table->string('cvss_vector', 255)->nullable();
            $table->json('cwes');
            $table->json('affected');
            $table->boolean('kev')->default(false)->index();
            $table->date('kev_added_on')->nullable();
            $table->date('kev_due_on')->nullable();
            $table->boolean('kev_ransomware')->default(false);
            $table->string('kev_name', 500)->nullable();
            $table->text('kev_action')->nullable();
            $table->decimal('epss', 5, 4)->nullable();
            $table->decimal('epss_percentile', 5, 4)->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamp('nvd_modified_at')->nullable()->index();
            $table->timestamp('circl_checked_at')->nullable();
            $table->timestamp('enriched_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vulnerabilities');
    }
};
