<?php

namespace App\Console\Commands;

use App\Models\MongoLogEvent;
use Illuminate\Console\Command;
use MongoDB\Model\IndexModel;

class CreateMongoLogIndexesCommand extends Command
{
    protected $signature = 'beacon:logs-indexes';

    protected $description = 'Create the indexes required by MongoDB log storage';

    public function handle(): int
    {
        $indexes = [
            new IndexModel(['received_at' => -1, '_id' => -1], ['name' => 'received_at_id_desc']),
            new IndexModel(['device_id' => 1, 'received_at' => -1], ['name' => 'device_received_at']),
            new IndexModel(['severity' => 1, 'received_at' => -1], ['name' => 'severity_received_at']),
            new IndexModel(['hostname' => 1, 'received_at' => -1], ['name' => 'hostname_received_at']),
            new IndexModel(['source_ip' => 1, 'received_at' => -1], ['name' => 'source_ip_received_at']),
            new IndexModel(['activity' => 1, 'received_at' => -1], ['name' => 'activity_received_at']),
            new IndexModel(['actor' => 1, 'received_at' => -1], ['name' => 'actor_received_at']),
            new IndexModel(['peer_ip' => 1, 'received_at' => -1], ['name' => 'peer_ip_received_at']),
            new IndexModel(['vendor_data.srcip' => 1, 'received_at' => -1], ['name' => 'vendor_srcip_received_at']),
            new IndexModel(['vendor_data.dstip' => 1, 'received_at' => -1], ['name' => 'vendor_dstip_received_at']),
            new IndexModel(['vendor_data.srcport' => 1, 'received_at' => -1], ['name' => 'vendor_srcport_received_at']),
            new IndexModel(['vendor_data.dstport' => 1, 'received_at' => -1], ['name' => 'vendor_dstport_received_at']),
            new IndexModel(['vendor_data.action' => 1, 'received_at' => -1], ['name' => 'vendor_action_received_at']),
            new IndexModel(['vendor_data.policyid' => 1, 'received_at' => -1], ['name' => 'vendor_policyid_received_at']),
        ];

        $result = MongoLogEvent::raw(fn ($collection) => $collection->createIndexes($indexes));

        $this->info('MongoDB log indexes are ready.');
        $this->line('Created or confirmed: '.count($indexes));

        return self::SUCCESS;
    }
}
