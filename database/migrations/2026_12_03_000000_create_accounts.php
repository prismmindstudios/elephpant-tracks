<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('google_subject')->nullable()->unique();
            $table->timestamp('email_verified_at');
            $table->timestamps();
        });
        Schema::create('email_links', function (Blueprint $table): void {
            $table->string('token', 64)->primary();
            $table->string('email');
            $table->unsignedBigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_links');
        Schema::dropIfExists('users');
    }
};
