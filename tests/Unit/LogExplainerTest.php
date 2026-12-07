<?php

namespace Tests\\Unit;

use App\\Logs\\LogExplainer;
use PHPUnit\\Framework\\TestCase;

class LogExplainerTest extends TestCase
{
    public function test_it_explains_cisco_interface_down_events(): void
    {
        $result = (new LogExplainer)->explain('%LINK-3-UPDOWN: Interface Gi0/1, changed state to down', 'IOS', 3);

        $this->assertTrue($result['matched']);
        $this->assertSame('network', $result['category']);
        $this->assertStringContainsString('Gi0/1', $result['meaning']);
        $this->assertStringContainsString('قطع', $result['summary']);
    }

    public function test_it_explains_failed_ssh_logins_without_changing_the_message(): void
    {
        $message = 'Failed password for invalid user admin from 192.0.2.10 port 54321';
        $result = (new LogExplainer)->explain($message, 'sshd', 4);

        $this->assertTrue($result['matched']);
        $this->assertSame('security', $result['category']);
        $this->assertStringContainsString('admin', $result['meaning']);
        $this->assertStringContainsString('192.0.2.10', $result['meaning']);
        $this->assertSame($message, $message);
    }

    public function test_unknown_messages_get_a_cautious_severity_based_explanation(): void
    {
        $result = (new LogExplainer)->explain('vendor-specific event 123', 'vendor-app', 3);

        $this->assertFalse($result['matched']);
        $this->assertSame('unknown', $result['category']);
        $this->assertStringContainsString('شناخته نشده', $result['meaning']);
        $this->assertNotNull($result['action']);
    }

    public function test_it_explains_disk_full_errors(): void
    {
        $result = (new LogExplainer)->explain('write failed: No space left on device', 'kernel', 3);

        $this->assertTrue($result['matched']);
        $this->assertSame('storage', $result['category']);
        $this->assertStringContainsString('پر', $result['summary']);
    }
}
