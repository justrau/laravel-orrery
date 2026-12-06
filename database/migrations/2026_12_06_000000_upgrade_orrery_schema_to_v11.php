<?php

use Illuminate\Database\Migrations\Migration;
use Justrau\Orrery\Database\Schema\PackageSchema;

/*
 * Schema version 11: orrery_signals.scope_value compares byte for byte on MySQL and MariaDB
 * (PackageSchema::upgrades()). It only names the package connection and calls PackageSchema.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return PackageSchema::migrationConnection();
    }

    public function up(): void
    {
        PackageSchema::upgradeTo(PackageSchema::configuredConnection(), 11);
    }

    public function down(): void {}
};
