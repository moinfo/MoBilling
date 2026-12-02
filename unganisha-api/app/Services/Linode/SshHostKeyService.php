<?php

namespace App\Services\Linode;

use Illuminate\Support\Facades\Process;

/**
 * Live SSH host key fingerprints for a server's own IP — lets a client verify
 * they're not being man-in-the-middled on first connect, without us ever
 * storing or touching their login credentials.
 */
class SshHostKeyService
{
    /** @return array<array{type: string, fingerprint: string}> */
    public static function fingerprints(string $ip): array
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Invalid IP address.');
        }

        $scan = Process::timeout(10)->run(['ssh-keyscan', '-T', '5', $ip]);
        if (trim($scan->output()) === '') {
            throw new \RuntimeException("Could not read {$ip}'s SSH host keys — the server may be offline, still booting, or not running SSH.");
        }

        $keygen = Process::timeout(10)->input($scan->output())->run(['ssh-keygen', '-lf', '-', '-E', 'sha256']);
        if (!$keygen->successful()) {
            throw new \RuntimeException('Could not compute SSH fingerprints.');
        }

        $keys = [];
        foreach (explode("\n", trim($keygen->output())) as $line) {
            if (preg_match('/^\d+\s+(SHA256:\S+)\s+\S+\s+\(([A-Za-z0-9-]+)\)$/', trim($line), $m)) {
                $keys[$m[2]] = ['type' => $m[2], 'fingerprint' => $m[1]];
            }
        }

        return array_values($keys);
    }
}
