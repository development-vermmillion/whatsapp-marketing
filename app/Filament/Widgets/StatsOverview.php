<?php

namespace App\Filament\Widgets;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $sentToday = CampaignRecipient::where('sent_at', '>=', now()->startOfDay())->count();
        $sent30 = CampaignRecipient::where('sent_at', '>=', now()->subDays(30))->count();
        $delivered30 = CampaignRecipient::where('sent_at', '>=', now()->subDays(30))->whereNotNull('delivered_at')->count();
        $read30 = CampaignRecipient::where('sent_at', '>=', now()->subDays(30))->whereNotNull('read_at')->count();

        return [
            Stat::make('Running campaigns', Campaign::where('status', 'running')->count()),
            Stat::make('Sent today', number_format($sentToday)),
            Stat::make('Delivered (30 days)', $sent30 ? round($delivered30 / $sent30 * 100, 1).'%' : '—')
                ->description(number_format($delivered30).' of '.number_format($sent30)),
            Stat::make('Read (30 days)', $sent30 ? round($read30 / $sent30 * 100, 1).'%' : '—')
                ->description(number_format($read30).' of '.number_format($sent30)),
            Stat::make('Subscribed contacts', number_format(Contact::where('status', 'subscribed')->count())),
            Stat::make('Opted out', number_format(Contact::where('status', 'opted_out')->count())),
        ];
    }
}
