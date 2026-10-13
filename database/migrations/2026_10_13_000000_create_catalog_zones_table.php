<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog zones (RFC 9432) whose member zones are imported as domains
 * through periodic zone transfers.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('catalog_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 253)->unique();
            $table->foreignId('tld_id')->constrained()->restrictOnDelete();
            $table->string('primary_host');
            $table->unsignedSmallInteger('primary_port')->default(53);
            $table->string('tsig_name', 253)->nullable();
            $table->string('tsig_algorithm', 64)->nullable();
            $table->text('tsig_secret')->nullable();
            $table->foreignId('registrant_id')->constrained('contacts')->restrictOnDelete();
            $table->foreignId('registrar_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('refresh_interval')->default(3600);
            $table->boolean('enabled')->default(true);
            $table->unsignedBigInteger('last_serial')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->foreignId('catalog_zone_id')->nullable()->after('registrar_id')
                ->constrained()->nullOnDelete();
            $table->string('catalog_member_id', 63)->nullable()->after('catalog_zone_id');
            $table->timestamp('catalog_removed_at')->nullable()->after('catalog_member_id');
            $table->unsignedBigInteger('zone_serial')->nullable()->after('catalog_removed_at');
            $table->timestamp('zone_synced_at')->nullable()->after('zone_serial');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalog_zone_id');
            $table->dropColumn(['catalog_member_id', 'catalog_removed_at', 'zone_serial', 'zone_synced_at']);
        });

        Schema::dropIfExists('catalog_zones');
    }
};
