<?php

namespace App\Console\Commands;

use App\Services\Seo\TechnicalSeoAuditService;
use Illuminate\Console\Command;

class SeoTechnicalAudit extends Command
{
    protected $signature   = 'seo:technical-audit {--auto : Mark as auto-triggered}';
    protected $description = 'Run a technical SEO audit and store results';

    public function handle(TechnicalSeoAuditService $service): int
    {
        $isAuto = (bool) $this->option('auto');
        $this->info('Running technical SEO audit...');

        $audit = $service->run($isAuto);

        $this->info("Status: {$audit->status}");
        $this->info("Passed: {$audit->checks_passed}, Warned: {$audit->checks_warned}, Failed: {$audit->checks_failed}");

        if ($audit->status === 'failed') {
            $this->error($audit->error_message ?? 'Unknown error');
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
