<?php

namespace App\Console\Commands;

use App\Models\ContactImport;
use App\Services\ContactImporter;
use Illuminate\Console\Command;

class ProcessImports extends Command
{
    protected $signature = 'wa:process-imports';

    protected $description = 'Continue pending CSV contact imports in chunks';

    public function handle(ContactImporter $importer): int
    {
        $deadline = microtime(true) + 45;

        ContactImport::withoutGlobalScopes()->whereIn('status', ['pending', 'processing'])->orderBy('id')->get()
            ->each(function (ContactImport $imp) use ($importer, $deadline) {
                $left = (int) ($deadline - microtime(true));
                if ($left > 3) {
                    $importer->process($imp, $left);
                }
            });

        return self::SUCCESS;
    }
}
