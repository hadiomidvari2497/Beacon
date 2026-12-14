<?php

namespace App\Console\Commands;

use App\Alerting\AlertEngine;
use Illuminate\Console\Command;

class EvaluateAlertsCommand extends Command
{
    protected $signature = 'beacon:alerts-evaluate';

    protected $description = 'Evaluate alert rules and send notifications';

    public function handle(AlertEngine $engine): int
    {
        $result = $engine->run();
        $this->info(sprintf('Alerts fired: %d, resolved: %d', $result['fired'], $result['resolved']));

        return self::SUCCESS;
    }
}
