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
            'beacon-agent.sh' => 'agent/linux/beacon-agent.sh',
            'uninstall.sh' => 'agent/linux/uninstall.sh',
            'BeaconAgentSetup.exe' => 'agent/windows/dist/BeaconAgentSetup.exe',
        ];

        if (! isset($downloads[$file])) {
            throw new NotFoundHttpException;
        }

        $path = base_path($downloads[$file]);

        if (! is_file($path) || ! is_readable($path)) {
            throw new NotFoundHttpException;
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
