<?php

namespace App\Monitoring;

use Symfony\Component\Process\Process;
use Throwable;

class IcmpProbe
{
    public function isReachable(string $ipAddress): bool
    {
        try {
            $process = new Process(['ping', '-n', '-c', '1', '-W', '1', $ipAddress]);
            $process->setTimeout(3);
            $process->run();

            return $process->isSuccessful();
        } catch (Throwable) {
            return false;
        }
    }
}
