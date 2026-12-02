<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends Controller
{
    public function campaign(Campaign $campaign): StreamedResponse
    {
        $filename = 'campaign-'.$campaign->id.'-report.csv';

        return response()->streamDownload(function () use ($campaign) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['phone', 'name', 'status', 'attempts', 'sent_at', 'delivered_at', 'read_at', 'error_code', 'error_message']);

            CampaignRecipient::withoutGlobalScopes()
                ->where('campaign_id', $campaign->id)
                ->leftJoin('contacts', 'contacts.id', '=', 'campaign_recipients.contact_id')
                ->select('campaign_recipients.*', 'contacts.name as contact_name')
                ->orderBy('campaign_recipients.id')
                ->chunk(1000, function ($rows) use ($out) {
                    foreach ($rows as $r) {
                        fputcsv($out, [
                            $r->phone, $r->contact_name, $r->status, $r->attempts,
                            $r->sent_at, $r->delivered_at, $r->read_at, $r->error_code, $r->error_message,
                        ]);
                    }
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function sample(): StreamedResponse
    {
        return response()->streamDownload(function () {
            echo "name,phone,city,coupon\n";
            echo "Asha Verma,9876543210,Delhi,WELCOME10\n";
            echo "Rahul Singh,919812345678,Mumbai,WELCOME10\n";
        }, 'sample-contacts.csv', ['Content-Type' => 'text/csv']);
    }
}
