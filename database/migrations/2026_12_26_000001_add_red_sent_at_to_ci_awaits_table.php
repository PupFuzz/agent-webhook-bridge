<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ci_awaits', function (Blueprint $table) {
            // When the ONE `ci_red` for this wait was staged. Set in the transaction that stages it,
            // only where it was still null, as `overdue_sent_at` is; the row is kept.
            $table->timestamp('red_sent_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ci_awaits', function (Blueprint $table) {
            $table->dropColumn('red_sent_at');
        });
    }
};
