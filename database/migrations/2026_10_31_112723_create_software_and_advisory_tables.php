<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('software_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('name_key')->unique();
            $table->string('vendor')->nullable();
            $table->json('aliases')->nullable();
            $table->string('source', 20)->default('manual');
            $table->boolean('is_ignored')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();
        });
        Schema::create('software_installations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('software_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('intune_device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('version', 120)->default('');
            $table->string('source', 20)->default('manual');
            $table->timestamp('last_seen_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['software_product_id', 'intune_device_id', 'version'], 'software_installations_device_unique');
        });
        Schema::create('security_advisories', function (Blueprint $table): void {
            $table->id();
            $table->string('wid')->unique();
            $table->uuid('external_id')->nullable();
            $table->string('title', 500);
            $table->string('classification', 20)->nullable();
            $table->unsignedSmallInteger('base_score')->nullable();
            $table->string('status', 20)->nullable();
            $table->boolean('no_patch')->default(false);
            $table->json('cves');
            $table->json('product_names');
            $table->timestamp('published_at')->index();
            $table->string('url', 500);
            $table->timestamps();
        });
        Schema::create('software_advisory_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('software_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_advisory_id')->constrained()->cascadeOnDelete();
            $table->string('matched_product_name');
            $table->unsignedTinyInteger('score');
            $table->string('status', 20)->default('open')->index();
            $table->text('note')->nullable();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->unique(['software_product_id', 'security_advisory_id'], 'software_advisory_matches_unique');
        });
        Schema::table('intune_devices', function (Blueprint $table): void {
            $table->timestamp('software_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('intune_devices', function (Blueprint $table): void {
            $table->dropColumn('software_synced_at');
        });
        Schema::dropIfExists('software_advisory_matches');
        Schema::dropIfExists('security_advisories');
        Schema::dropIfExists('software_installations');
        Schema::dropIfExists('software_products');
    }
};
