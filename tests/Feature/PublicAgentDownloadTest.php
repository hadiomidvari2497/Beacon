<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicAgentDownloadTest extends TestCase
{
    public function test_the_linux_installer_is_downloadable_without_a_login(): void
    {
        $this->get('/api/agent/download/install.sh')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_the_checksum_list_and_binaries_are_served(): void
    {
        foreach (['SHA256SUMS', 'beacon-agent-linux-amd64', 'beacon-agent-linux-arm64'] as $file) {
            $this->get('/api/agent/download/'.$file)->assertOk();
        }
    }

    public function test_the_checksums_match_the_binaries_that_are_served(): void
    {
        $sums = (string) file_get_contents(base_path('agent/linux/dist/SHA256SUMS'));

        foreach (['beacon-agent-linux-amd64', 'beacon-agent-linux-arm64'] as $file) {
            $this->assertMatchesRegularExpression('/^'.hash_file('sha256', base_path('agent/linux/dist/'.$file)).'\s+'.preg_quote($file, '/').'$/m', $sums);
        }
    }

    public function test_nothing_else_can_be_downloaded(): void
    {
        $this->get('/api/agent/download/.env')->assertNotFound();
        $this->get('/api/agent/download/BeaconAgentSetup.exe')->assertNotFound();
        $this->get('/api/agent/download/composer.json')->assertNotFound();
    }
}
