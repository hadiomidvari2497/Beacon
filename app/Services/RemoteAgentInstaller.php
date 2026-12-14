<?php

namespace App\Services;

use Illuminate\Support\Str;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use RuntimeException;

class RemoteAgentInstaller
{
    public function testConnection(array $credentials): string
    {
        $ssh = $this->connect($credentials);

        try {
            return $this->fingerprint($ssh);
        } finally {
            $ssh->disconnect();
        }
    }

    public function install(array $credentials, string $expectedFingerprint, int $deviceId, string $token): array
    {
        $ssh = $this->connect($credentials);
        $sftp = null;
        $remoteDir = '/tmp/beacon-agent-'.Str::lower(Str::random(16));

        try {
            $this->assertFingerprint($ssh, $expectedFingerprint);
            $ssh->setTimeout(180);

            $uid = trim((string) $ssh->exec('id -u'));
            if ($uid !== '0') {
                $sudo = trim((string) $ssh->exec('sudo -n id -u 2>/dev/null'));
                if ($sudo !== '0') {
                    throw new RuntimeException('SSH connected, but the account is not root and passwordless sudo is unavailable.');
                }
                $privilege = 'sudo -n ';
            } else {
                $privilege = '';
            }

            $sftp = new SFTP($credentials['host'], (int) $credentials['port'], 10);
            $this->login($sftp, $credentials);
            $this->assertFingerprint($sftp, $expectedFingerprint);

            if (! $sftp->mkdir($remoteDir, 0700)) {
                throw new RuntimeException('Could not create a temporary directory on the remote host.');
            }

            $files = [
                'install.sh' => base_path('agent/linux/install.sh'),
            ];

            foreach ($files as $name => $localPath) {
                $contents = @file_get_contents($localPath);
                if ($contents === false || ! $sftp->put($remoteDir.'/'.$name, $contents, SFTP::SOURCE_STRING)) {
                    throw new RuntimeException('Could not transfer '.$name.' to the remote host.');
                }
                $sftp->chmod(0700, $remoteDir.'/'.$name);
            }

            if (! $sftp->put($remoteDir.'/agent-token', $token, SFTP::SOURCE_STRING)) {
                throw new RuntimeException('Could not transfer the one-time agent token.');
            }
            $sftp->chmod(0600, $remoteDir.'/agent-token');

            $command = $privilege.'bash '.escapeshellarg($remoteDir.'/install.sh')
               .' --url '.escapeshellarg(rtrim((string) config('app.url'), '/'))
               .' --device-id '.escapeshellarg((string) $deviceId)
               .' --token-file '.escapeshellarg($remoteDir.'/agent-token')
               .$this->tlsOptions()
               .'; rc=$?; echo "__BEACON_EXIT:$rc"';

            $output = (string) $ssh->exec($command);
            if (! preg_match('/__BEACON_EXIT:(\d+)\s*$/', trim($output), $matches)) {
                throw new RuntimeException('The remote installer did not return a completion status. Output: '.$this->safeOutput($output));
            }
            if ((int) $matches[1] !== 0) {
                throw new RuntimeException('Remote installation failed. Output: '.$this->safeOutput($output));
            }

            return [
                'status' => 'installed',
                'output' => $this->safeOutput($output),
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->exec('rm -rf '.escapeshellarg($remoteDir));
                $ssh->disconnect();
            }
            if ($sftp instanceof SFTP) {
                $sftp->disconnect();
            }
        }
    }

    /** Extra install.sh options for servers whose HTTPS certificate is self-signed. */
    private function tlsOptions(): string
    {
        $options = '';
        $pin = config('beacon.agent.tls_pin');
        if (is_string($pin) && preg_match('/^(sha256:)?[0-9a-f:]{64,95}$/i', $pin)) {
            $options .= ' --pin '.escapeshellarg($pin);
        }
        if (config('beacon.agent.insecure_download')) {
            $options .= ' --insecure';
        }

        return $options;
    }

    private function connect(array $credentials): SSH2
    {
        $ssh = new SSH2($credentials['host'], (int) $credentials['port'], 10);
        $this->login($ssh, $credentials);

        return $ssh;
    }

    private function login(SSH2 $connection, array $credentials): void
    {
        if ($credentials['auth_type'] === 'password') {
            $authenticated = $connection->login($credentials['username'], $credentials['password']);
        } else {
            $key = PublicKeyLoader::load($credentials['private_key'], $credentials['passphrase'] ?? '');
            $authenticated = $connection->login($credentials['username'], $key);
        }

        if (! $authenticated) {
            throw new RuntimeException('SSH authentication failed. Check the username and credentials.');
        }
    }

    private function fingerprint(SSH2 $connection): string
    {
        $key = $connection->getServerPublicHostKey();
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Could not retrieve the SSH host key.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $key, true)), '=');
    }

    private function assertFingerprint(SSH2 $connection, string $expected): void
    {
        if (! hash_equals($expected, $this->fingerprint($connection))) {
            throw new RuntimeException('SSH host key changed. Verify the server identity before retrying.');
        }
    }

    private function safeOutput(string $output): string
    {
        return mb_substr(trim($output), 0, 4000);
    }
}
