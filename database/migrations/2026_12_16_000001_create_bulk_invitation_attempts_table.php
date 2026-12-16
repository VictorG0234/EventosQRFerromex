<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bulk_invitation_attempts', function (Blueprint $table) {
            $table->foreignId('guest_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('error_code', 30)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_invitation_attempts');
    }
};
