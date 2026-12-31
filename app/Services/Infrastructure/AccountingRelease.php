<?php

namespace App\Services\Infrastructure;

use RuntimeException;
use Symfony\Component\Process\Process;

final class AccountingRelease
{
    private const MANIFEST = 'scripts/accounting-build-manifest.py';

    private const SOURCES = ['artisan', 'composer.json', 'composer.lock', 'public/index.php',
        'database/migrations', 'database/schema', 'database/seeders', 'app', 'config', 'routes',
        'bootstrap/app.php', 'bootstrap/providers.php', self::MANIFEST];

    public function run(string $command, callable $output): void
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
            // Fresh processes load newly cached configuration and reset tenant connections.
            $artisan = function (string ...$args) use ($php, $output): void {
                $output("[accounting] $args[0]\n");
                $process = new Process([$php, 'artisan', ...$args, '--no-interaction']);
                $process->setTimeout(null);
                if ($process->run(fn ($type, $line) => $output($line)) !== 0) {
                    throw new RuntimeException("$args[0] failed. Review the release before retrying.");
                }
            };
            if ($command !== 'accounting:deploy-migrate') {
                $this->validateRelease($command, $shared, $name, $sha, $artisan);

                return;
            }
            foreach ([$receipt, "$shared/.accounting-verified-$name"] as $file) {
                if (file_exists($file) || is_link($file)) {
                    throw new RuntimeException('Release already migrated.');
                }
            }

            $builds = $this->approve($shared, $sha);
            foreach (['config:cache', 'route:cache', 'view:cache'] as $command) {
                $artisan($command);
            }
            $check = fn (string ...$flags) => $this->health($artisan, $sha, $builds, ...$flags);
            $check('--preflight');
            $artisan('migrate', '--database=central', '--force', '--isolated=1');
            $check('--central-only');
            $artisan('tenants:migrate', '--database=tenant', '--force');
            $check();

            $identity = "$name\n$sha\n$builds\n";
            $this->writeReceipt($receipt, $identity);
        } finally {
            fclose($lock);
        }
    }

    private function validateRelease(string $command, string $shared, string $name, string $sha, callable $artisan): void
    {
        $verified = "$shared/.accounting-verified-$name";
        $verify = $command === 'accounting:deploy-verify';
        if ($verify && (is_link($verified) || file_exists($verified))) {
            if (is_link($verified) || ! is_file($verified) || ! @unlink($verified)) {
                throw new RuntimeException('Cannot invalidate the previous verification receipt.');
            }
        }
        $builds = $this->fingerprint($sha);
        $identity = "$name\n$sha\n$builds\n";
        $this->requireReceipt("$shared/.accounting-migrated-$name", $identity, 'Run database migrations');
        if ($verify) {
            $artisan('event:cache');
            $this->health($artisan, $sha, $builds);
            $this->writeReceipt($verified, $identity);

            return;
        }
        $this->requireReceipt($verified, $identity, 'Optimize Laravel');
        if ($command === 'accounting:deploy-candidate') {
            return;
        }
        if ($command !== 'accounting:deploy-workers') {
            throw new RuntimeException('Unknown release step.');
        }
        $this->requireActive();
        $artisan('accounting:db-health');
        if ($this->fingerprint($sha) !== $builds) {
            throw new RuntimeException('Release changed during worker checks.');
        }
        $this->requireActive();
        $artisan('queue:restart');
    }

    private function requireActive(): void
    {
        clearstatcache(true);
        $current = getenv('CURRENT_DIR');
        if (! $current || realpath($current) !== getcwd()) {
            throw new RuntimeException('The active release does not match. Queue restart blocked.');
        }
    }

    private function requireReceipt(string $path, string $identity, string $step): void
    {
        if (is_link($path) || ! is_file($path)) {
            throw new RuntimeException("Missing receipt for $step. Check that the step succeeded for this release.");
        }
        if (file_get_contents($path) !== $identity) {
            throw new RuntimeException("$step did not approve this commit and both builds.");
        }
    }

    private function writeReceipt(string $receipt, string $identity): void
    {
        $stream = @fopen($receipt, 'x');
        if (! $stream || fwrite($stream, $identity) !== strlen($identity) || ! fclose($stream)) {
            throw new RuntimeException('Unable to write the release receipt. Review completed steps before retrying.');
        }
    }

    private function health(callable $artisan, string $sha, string $builds, string ...$flags): void
    {
        $artisan('accounting:release-check', ...[...$flags,
            '--api-origin=https://accounting-api.royalpalmrealestate.com.np',
            '--origin=https://accounting.royalpalmrealestate.com.np',
            '--origin=https://tenant.royalpalmrealestate.com.np']);
        $artisan('accounting:db-health');
        if ($this->fingerprint($sha) !== $builds) {
            throw new RuntimeException('Release changed during checks.');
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
        if (! is_dir('.git') || is_link('.git')) {
            throw new RuntimeException('Candidate Git checkout is missing.');
        }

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
