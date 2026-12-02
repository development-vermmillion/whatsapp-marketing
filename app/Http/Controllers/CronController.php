<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Artisan;

/** For hosts where cron can only call a URL. Set CRON_TOKEN in .env, then call /cron/{token} every minute. */
class CronController extends Controller
{
    public function __invoke(string $token)
    {
        $expected = (string) config('whatsapp.cron_token');
        abort_if($expected === '' || ! hash_equals($expected, $token), 404);

        @set_time_limit(0);
        Artisan::call('wa:process-imports');
        Artisan::call('wa:dispatch');

        return response('ok');
    }
}
