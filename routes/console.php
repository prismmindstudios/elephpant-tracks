<?php

use App\TrailStorage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('trails:prune', function (TrailStorage $trails): void {
    $removed = $trails->prune();
    DB::table('email_links')->where('expires_at', '<=', time())->delete();
    $this->info("Removed $removed expired guest trails.");
})->purpose('Remove expired guest trails and email activation tokens');

Schedule::command('trails:prune')->hourly()->withoutOverlapping();
