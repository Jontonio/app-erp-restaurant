<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_user', function (Blueprint $table) {
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('user_id');

            $table->primary(['local_id', 'user_id']);
            $table->foreign(['empresa_id', 'local_id'])->references(['empresa_id', 'id'])->on('locales')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'user_id'])->references(['empresa_id', 'id'])->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_user');
    }
};
