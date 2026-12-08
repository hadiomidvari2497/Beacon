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
            'beacon-agent.ps1' => 'agent/windows/beacon-agent.ps1',
            'install-windows.ps1' => 'agent/windows/install-windows.ps1',
            'uninstall-windows.ps1' => 'agent/windows/uninstall-windows.ps1',
        ];

        if (! isset($downloads[$file])) {
            throw new NotFoundHttpException;
        }

        $path = base_path($downloads[$file]);

        if (! is_file($path) || ! is_readable($path)) {
            throw new NotFoundHttpException;
        }

        $prefix = str_ends_with($file, '.ps1') ? 'beacon-windows-' : 'beacon-linux-';

        return response()->download($path, $prefix.$file, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
