<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Monitoring\IcmpProbe;
use Illuminate\Console\Command;

class ProbeDevicesCommand extends Command
{
    protected $signature = 'beacon:devices-probe';

    protected $description = 'Check reachability of devices configured for ICMP monitoring';

    public function handle(IcmpProbe $probe): int
    {
        $checked = 0;
        $online = 0;

        Device::query()
            ->where('availability_method', 'icmp')
            ->whereNull('disabled_at')
            ->whereNotNull('ip_address')
            ->chunkById(50, function ($devices) use ($probe, &$checked, &$online): void {
                foreach ($devices as $device) {
                    $reachable = $probe->isReachable($device->ip_address);
                    $now = now();

                    $device->forceFill([
                        'last_probe_at' => $now,
                        'last_probe_success_at' => $reachable
                            ? $now
                            : $device->last_probe_success_at,
                    ])->save();

                    $checked++;
                    $online += $reachable ? 1 : 0;
                }
            });

        $this->info("Checked {$checked} ICMP device(s); {$online} reachable.");

        return self::SUCCESS;
    }
}
