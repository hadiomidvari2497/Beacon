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
        ];

        if (! isset($downloads[$file])) {
            throw new NotFoundHttpException();
        }

        $path = base_path($downloads[$file]);

        if (! is_file($path) || ! is_readable($path)) {
            throw new NotFoundHttpException();
        }

        return response()->download($path, 'beacon-ubuntu-'.$file, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
