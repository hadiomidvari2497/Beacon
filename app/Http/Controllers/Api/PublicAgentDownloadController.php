<?php

namespace App\Http\Controllers\Api;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lets a Linux server fetch the agent installer and binary without a panel login, so a one-line
 * install works. Only the agent files are served; they contain no secrets. A new machine still
 * has to be approved in the panel before anything it sends is stored.
 */
class PublicAgentDownloadController
{
    private const FILES = [
        'install.sh' => ['agent/linux/install.sh', 'text/plain; charset=utf-8'],
        'uninstall.sh' => ['agent/linux/uninstall.sh', 'text/plain; charset=utf-8'],
        'SHA256SUMS' => ['agent/linux/dist/SHA256SUMS', 'text/plain; charset=utf-8'],
        'beacon-agent-linux-amd64' => ['agent/linux/dist/beacon-agent-linux-amd64', 'application/octet-stream'],
        'beacon-agent-linux-arm64' => ['agent/linux/dist/beacon-agent-linux-arm64', 'application/octet-stream'],
    ];

    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(isset(self::FILES[$file]), 404);
        [$relative, $type] = self::FILES[$file];
        $path = base_path($relative);

        if (! is_file($path) || ! is_readable($path)) {
            throw new NotFoundHttpException;
        }

        return response()->download($path, $file, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
