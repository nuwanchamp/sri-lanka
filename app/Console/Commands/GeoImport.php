<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('geo:import')]
#[Description('Import geographic data using Laravel seeders')]
class GeoImport extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->call('migrate:fresh', [
            '--seed' => true,
        ]);
    }
}
