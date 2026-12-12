<?php

namespace App\Http\Controllers\Api;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AgentDownloadController
{
    public function __invoke(string $file): BinaryFileResponse
    {
        $downloads = [
            'install.sh' => 'agent/linux/install.sh',
            'uninstall.sh' => 'agent/linux/uninstall.sh',
            'beacon-agent-linux-amd64' => 'agent/linux/dist/beacon-agent-linux-amd64',
            'beacon-agent-linux-arm64' => 'agent/linux/dist/beacon-agent-linux-arm64',
            'SHA256SUMS' => 'agent/linux/dist/SHA256SUMS',
            'BeaconAgentSetup.exe' => 'agent/windows/dist/BeaconAgentSetup.exe',
        ];

        if (! isset($downloads[$file])) {
            throw new NotFoundHttpException;
        }

        $path = base_path($downloads[$file]);

        if (! is_file($path) || ! is_readable($path)) {
            throw new NotFoundHttpException;
        }

        if (str_starts_with($file, 'beacon-agent-linux-')) {
            return response()->download($path, $file, [
                'Content-Type' => 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if (str_ends_with($file, '.exe')) {
            return response()->download($path, $file, [
                'Content-Type' => 'application/vnd.microsoft.portable-executable',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->download($path, 'beacon-linux-'.$file, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
