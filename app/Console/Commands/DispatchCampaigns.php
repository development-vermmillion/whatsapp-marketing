<?php

namespace App\Console\Commands;

use App\Services\CampaignDispatcher;
use Illuminate\Console\Command;

class DispatchCampaigns extends Command
{
    protected $signature = 'wa:dispatch';

    protected $description = 'Send the next batch of every running WhatsApp campaign';

    public function handle(CampaignDispatcher $dispatcher): int
    {
        $dispatcher->run();

        return self::SUCCESS;
    }
}
