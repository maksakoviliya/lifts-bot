<?php

declare(strict_types=1);

use App\Models\Lift;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // one row per user and lift: voting again just changes the answer
        Schema::create('lift_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Lift::class)->constrained()->cascadeOnDelete();
            $table->foreignIdFor(User::class)->constrained()->cascadeOnDelete();
            $table->boolean('is_active');
            $table->timestamps();

            $table->unique(['lift_id', 'user_id']);
        });

        Schema::table('lifts', function (Blueprint $table) {
            // when users last switched the status: until it gets old the site can't switch it back
            $table->dateTime('voted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lift_votes');
        Schema::table('lifts', fn (Blueprint $table) => $table->dropColumn('voted_at'));
    }
};
