<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class() extends Migration {
    public function up(): void
    {
        DB::schema()->create('traffic_pool', static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->bigInteger('cycle')->default(0);
            $table->integer('members')->default(0);
        });
        DB::table('traffic_pool')->insert(['id' => 1]);

        DB::schema()->create('traffic_grants', static function (Blueprint $table): void {
            $table->bigInteger('cycle');
            $table->bigInteger('user_id');
            $table->bigInteger('bytes');
            $table->integer('active');
            $table->bigInteger('granted_at');
            $table->primary(['cycle', 'user_id']);
        });
    }
};
