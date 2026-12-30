<?php

namespace App\Services\Infrastructure;

use RuntimeException;
use Symfony\Component\Process\Process;

final class ReleaseMigration
{
    private const MANIFEST = 'scripts/accounting-build-manifest.py';

    private const SOURCES = ['artisan', 'composer.json', 'composer.lock', 'public/index.php',
        'database/migrations', 'database/schema', 'database/seeders', 'app', 'config', 'routes',
        'bootstrap/app.php', 'bootstrap/providers.php', self::MANIFEST];

    public function run(callable $output): void
    {
        $release = getenv('RELEASE_DIR');
        $shared = getenv('SHARED_DIR');
        $name = getenv('RELEASE_NAME');
        $php = getenv('DEPLOY_PHP');
        if (! $release || realpath($release) !== getcwd() || ! $shared || ! is_dir($shared)
            || ! $php || ! $name || ! preg_match('/^[A-Za-z0-9._-]+$/D', $name)) {
            throw new RuntimeException('Invalid release directory, shared directory, release name or PHP executable.');
        }

        $path = "$shared/.accounting-migration.lock";
        $lock = is_link($path) ? false : @fopen($path, 'a');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another Accounting release step is running or the lock is unavailable.');
        }

        try {
            $sha = $this->revision();
            $expected = (string) getenv('DEPLOY_SHA');
            if ($expected !== '' && $sha !== $expected) {
                throw new RuntimeException('Unexpected release commit.');
            }
            $receipt = "$shared/.accounting-migrated-$name";
            foreach ([$receipt, "$shared/.accounting-verified-$name"] as $file) {
                if (file_exists($file) || is_link($file)) {
                    throw new RuntimeException('Release already migrated.');
                }
            }

            $builds = $this->approve($shared, $sha);
            // Fresh processes load newly cached configuration and reset tenant connections.
            $artisan = function (string ...$args) use ($php, $output): void {
                $output("[accounting] $args[0]\n");
                $process = new Process([$php, 'artisan', ...$args, '--no-interaction']);
                $process->setTimeout(null);
                if ($process->run(fn ($type, $line) => $output($line)) !== 0) {
                    throw new RuntimeException("$args[0] failed. Review the release before issuing a new approval.");
                }
            };
            foreach (['config:cache', 'route:cache', 'view:cache'] as $command) {
                $artisan($command);
            }
            $check = function (string ...$flags) use ($artisan, $sha, $builds): void {
                $artisan('accounting:release-check', ...[...$flags,
                    '--api-origin=https://accounting-api.royalpalmrealestate.com.np',
                    '--origin=https://accounting.royalpalmrealestate.com.np',
                    '--origin=https://tenant.royalpalmrealestate.com.np']);
                $artisan('accounting:db-health');
                if ($this->fingerprint($sha) !== $builds) {
                    throw new RuntimeException('Release changed during checks.');
                }
            };
            $check('--preflight');
            $artisan('migrate', '--database=central', '--force', '--isolated=1');
            $check('--central-only');
            $artisan('tenants:migrate', '--database=tenant', '--force');
            $check();

            $identity = "$name\n$sha\n$builds\n";
            $stream = @fopen($receipt, 'x');
            if (! $stream || fwrite($stream, $identity) !== strlen($identity) || ! fclose($stream)) {
                throw new RuntimeException('Unable to write the migration receipt. Review the completed migrations.');
            }
        } finally {
            fclose($lock);
        }
    }

    private function approve(string $shared, string $sha): string
    {
        $gate = "$shared/accounting-approved-$sha";
        if (! is_file($gate) || is_link($gate)) {
            throw new RuntimeException("No valid approval found for commit $sha. Ask the release operator to confirm maintenance and a successful backup restore test, then issue a one-time approval before retrying.");
        }
        $attempt = "$shared/.accounting-attempt.".bin2hex(random_bytes(12));
        $claimed = "$attempt/approval";
        if (! @mkdir($attempt, 0700) || ! @rename($gate, $claimed) || is_link($claimed) || ! is_file($claimed)) {
            throw new RuntimeException('Invalid approval. Ask the release operator to issue a new one-time approval.');
        }
        $builds = $this->fingerprint($sha);
        $stamp = filemtime($claimed);
        $now = time();
        if (! $stamp || $stamp > $now || $now - $stamp > 3600) {
            throw new RuntimeException('The approval timestamp is outside the one-hour window. Check the server clock and renew approval before retrying.');
        }
        if (file_get_contents($claimed) !== $builds."\n") {
            throw new RuntimeException('The portal or tenant build differs from the approved version. Verify both builds and issue a new approval before retrying.');
        }

        return $builds;
    }

    private function fingerprint(string $sha): string
    {
        $this->read(['git', 'diff', '--quiet', $sha, '--', ...self::SOURCES]);
        if ($this->read(['git', 'ls-files', '--others', '--', ...self::SOURCES]) !== '') {
            throw new RuntimeException('Untracked release sources in candidate release.');
        }
        $this->read(['git', 'ls-files', '--error-unmatch', '--', self::MANIFEST]);
        $builds = $this->read(['python3', self::MANIFEST]);
        if ($builds === '' || $sha !== $this->revision()) {
            throw new RuntimeException('Missing build fingerprints or unexpected release commit.');
        }

        return $builds;
    }

    private function revision(): string
    {
        return $this->read(['git', 'rev-parse', '--verify', 'HEAD']);
    }

    private function read(array $args): string
    {
        $process = new Process($args);
        $process->setTimeout(null);
        if ($process->run() !== 0) {
            throw new RuntimeException("Release verification failed at $args[0] $args[1]. Check approved sources and both build directories.");
        }

        return rtrim($process->getOutput(), "\n");
    }
}
