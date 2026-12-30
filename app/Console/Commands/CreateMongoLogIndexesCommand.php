<?php

namespace App\Console\Commands;

use App\Models\MongoLogEvent;
use Illuminate\Console\Command;

class CreateMongoLogIndexesCommand extends Command
{
    protected $signature = 'beacon:logs-indexes';

    protected $description = 'Create the indexes required by MongoDB log storage';

    public function handle(): int
    {
        $indexes = [
            [['received_at' => -1, '_id' => -1], ['name' => 'received_at_id_desc']],
            [['device_id' => 1, 'received_at' => -1], ['name' => 'device_received_at']],
            [['severity' => 1, 'received_at' => -1], ['name' => 'severity_received_at']],
            [['hostname' => 1, 'received_at' => -1], ['name' => 'hostname_received_at']],
            [['source_ip' => 1, 'received_at' => -1], ['name' => 'source_ip_received_at']],
            [['activity' => 1, 'received_at' => -1], ['name' => 'activity_received_at']],
            [['actor' => 1, 'received_at' => -1], ['name' => 'actor_received_at']],
            [['peer_ip' => 1, 'received_at' => -1], ['name' => 'peer_ip_received_at']],
            [['vendor_data.srcip' => 1, 'received_at' => -1], ['name' => 'vendor_srcip_received_at']],
            [['vendor_data.dstip' => 1, 'received_at' => -1], ['name' => 'vendor_dstip_received_at']],
            [['vendor_data.srcport' => 1, 'received_at' => -1], ['name' => 'vendor_srcport_received_at']],
            [['vendor_data.dstport' => 1, 'received_at' => -1], ['name' => 'vendor_dstport_received_at']],
            [['vendor_data.action' => 1, 'received_at' => -1], ['name' => 'vendor_action_received_at']],
            [['vendor_data.policyid' => 1, 'received_at' => -1], ['name' => 'vendor_policyid_received_at']],
        ];

        $result = MongoLogEvent::raw(function ($collection) use ($indexes): array {
            $created = [];

            foreach ($indexes as [$keys, $options]) {
                $created[] = $collection->createIndex($keys, $options);
            }

            return $created;
        });

        $this->info('MongoDB log indexes are ready.');
        $this->line('Created or confirmed: '.count($indexes));

        return self::SUCCESS;
    }
}
