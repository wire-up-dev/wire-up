<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_views', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('path', 500);
            $table->unsignedInteger('views')->default(0);
            $table->unique(['day', 'path']);
        });

        Schema::create('element_stats', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->string('path', 500);
            $table->string('name', 64);
            $table->unsignedInteger('impressions')->default(0);
            $table->unsignedInteger('hovers')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->unique(['day', 'path', 'name']);
        });
    }
};
