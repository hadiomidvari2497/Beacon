<?php

namespace App\Http\Controllers\Api;

use App\Models\Device;
use App\Services\RemoteAgentInstaller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class RemoteAgentInstallationController
{
    public function test(Request $request, Device $device, RemoteAgentInstaller $installer): JsonResponse
    {
        $credentials = $this->validatedCredentials($request);

        try {
            return response()->json([
                'status' => 'host_key_retrieved',
                'host_key_fingerprint' => $installer->testConnection($credentials),
                'message' => 'Host key retrieved. Verify it before installation; credentials are sent only after it matches.',
            ]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function install(Request $request, Device $device, RemoteAgentInstaller $installer): JsonResponse
    {
        $credentials = $this->validatedCredentials($request);
        $data = $request->validate([
            'host_key_fingerprint' => ['required', 'string', 'max:128'],
            'agent_token' => ['required', 'string', 'min:32', 'max:255'],
        ]);

        try {
            $result = $installer->install(
                $credentials,
                $data['host_key_fingerprint'],
                $device->id,
                $data['agent_token'],
            );

            return response()->json([
                'data' => $result,
                'message' => 'Beacon Agent was installed successfully.',
            ]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    private function validatedCredentials(Request $request): array
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9:.\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['required', 'string', 'max:128'],
            'auth_type' => ['required', 'in:password,private_key'],
            'password' => ['required_if:auth_type,password', 'nullable', 'string', 'max:4096'],
            'private_key' => ['required_if:auth_type,private_key', 'nullable', 'string', 'max:30000'],
            'passphrase' => ['nullable', 'string', 'max:4096'],
        ]);

        $host = $data['host'];
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($addresses as $address) {
            if (str_starts_with($address, '127.')
                || str_starts_with($address, '169.254.')
                || str_starts_with($address, '0.')
                || str_starts_with($address, '224.')
                || $address === '255.255.255.255'
                || $address === '::1'
                || str_starts_with(strtolower($address), 'fe80:')
                || str_starts_with(strtolower($address), 'ff')) {
                throw ValidationException::withMessages([
                    'host' => 'Loopback, link-local, and multicast destinations are not allowed.',
                ]);
            }
        }

        if (strtolower($host) === 'localhost' || str_ends_with(strtolower($host), '.localhost')) {
            throw ValidationException::withMessages([
                'host' => 'Localhost is not a valid remote installation target.',
            ]);
        }

        return $data;
    }
}
