<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('production:seed-demo')]
#[Description('Command description')]
class SeedProductionDemo extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        //
    }
}
