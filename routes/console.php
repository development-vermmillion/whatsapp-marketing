<?php

use Illuminate\Support\Facades\Schedule;

// One cron entry on the server drives everything:
//   * * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1
Schedule::command('wa:process-imports')->everyMinute()->withoutOverlapping(5);
Schedule::command('wa:dispatch')->everyMinute()->withoutOverlapping(5);
