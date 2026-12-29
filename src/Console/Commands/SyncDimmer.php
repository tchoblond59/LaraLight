<?php

namespace Tchoblond59\LaraLight\Console\Commands;

use Illuminate\Console\Command;
use Tchoblond59\LaraLight\DimmerSync;

final class SyncDimmer extends Command
{
    protected $signature = 'laralight:sync';
    protected $description = 'Retry unconfirmed dimmer settings';

    public function handle(DimmerSync $sync): void
    {
        $sync->sendDue();
    }
}
