<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            if (!Schema::hasColumn('registrations', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('registrations', 'checked_in_at')) {
                $table->timestamp('checked_in_at')->nullable()->after('verified_at');
            }
            if (!Schema::hasColumn('registrations', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('checked_in_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['verified_at', 'checked_in_at', 'cancelled_at']);
        });
    }
};