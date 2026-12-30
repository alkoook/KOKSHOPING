<?php

use App\Support\IndependentInstallationGuard;
use App\Support\InstallationEntryPoint;
use Dotenv\Dotenv;

require __DIR__.'/vendor/autoload.php';

[$script, $action, $identity, $commit, $backupManifest] = array_pad($argv, 5, null);
$targets = IndependentInstallationGuard::productionTargets();

if (! in_array($action, ['check', 'check-active', 'render-entry'], true)
    || ! is_string($identity) || ! isset($targets[$identity])
    || ! is_string($commit) || preg_match('/^[a-f0-9]{40}$/', $commit) !== 1
    || ! is_string($backupManifest) || ! str_starts_with($backupManifest, '/')
    || count($argv) !== 5) {
    fwrite(STDERR, "Usage: php kokilo-deployment.php check|check-active|render-entry branch1|branch2|master COMMIT /absolute/backup/manifest.json\n");
    exit(2);
}

$target = $targets[$identity];
$errors = IndependentInstallationGuard::inspectPaths($targets, $identity);
$application = $target['application'];
$environmentPath = $application.'/.env';

if (! is_file($environmentPath) || is_link($environmentPath)) {
    $errors[] = 'Private environment file is missing or linked.';
} else {
    try {
        $environment = Dotenv::parse((string) file_get_contents($environmentPath));
    } catch (Throwable) {
        $environment = [];
        $errors[] = 'Private environment file cannot be parsed.';
    }

    $errors = array_merge($errors, IndependentInstallationGuard::inspectEnvironment($identity, $target, $environment));

    foreach (['APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_KEY', 'APP_MAINTENANCE_DRIVER', 'KOKILO_INSTALLATION', 'DB_URL', 'DB_SOCKET', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'SESSION_DRIVER', 'SESSION_CONNECTION', 'SESSION_DOMAIN', 'SESSION_COOKIE', 'SESSION_SECURE_COOKIE', 'CACHE_STORE', 'DB_CACHE_CONNECTION', 'DB_CACHE_LOCK_CONNECTION', 'QUEUE_CONNECTION', 'QUEUE_FAILED_DRIVER', 'DB_QUEUE_CONNECTION', 'FILESYSTEM_DISK', 'REDIS_URL', 'AWS_URL', 'ASSET_URL', 'CACHE_STORAGE_PATH', 'VIEW_COMPILED_PATH'] as $name) {
        $override = getenv($name);
        if ($override !== false && $override !== ($environment[$name] ?? '')) {
            $errors[] = $name.' has an unexpected process override.';
        }
    }

    $peerDatabases = [];
    foreach ($targets as $peerIdentity => $peer) {
        if ($peerIdentity === $identity) {
            continue;
        }
        $otherEnvironment = $peer['application'].'/.env';
        $peerDatabase = $peer['database'];
        if (is_file($otherEnvironment)) {
            try {
                $other = Dotenv::parse((string) file_get_contents($otherEnvironment));
                $peerDatabase = $peerDatabase ?: ($other['DB_DATABASE'] ?? '');
                if (($environment['APP_KEY'] ?? '') === ($other['APP_KEY'] ?? null)) {
                    $errors[] = 'Installations use the same APP_KEY.';
                }
                if (($environment['DB_USERNAME'] ?? '') === ($other['DB_USERNAME'] ?? null)) {
                    $errors[] = 'Installations use the same database user.';
                }
                if (($environment['DB_DATABASE'] ?? '') === ($other['DB_DATABASE'] ?? null)) {
                    $errors[] = 'Installations use the same database.';
                }
            } catch (Throwable) {
                $errors[] = 'Other installation environment could not be compared.';
            }
        }
        if ($peerDatabase !== '') {
            $peerDatabases[] = $peerDatabase;
        }
    }

    if ($errors === []) {
        foreach (array_unique($peerDatabases) as $peerDatabase) {
            $errors = array_merge($errors, IndependentInstallationGuard::inspectDatabase($target, $environment, $peerDatabase));
        }
    }
}

$marker = $application.'/.kokilo-installation';
if (($identity !== 'branch1' && ! is_file($marker))
    || (is_file($marker) && trim((string) file_get_contents($marker)) !== $identity)) {
    $errors[] = 'Installation identity marker is missing or incorrect.';
}

$errors = array_merge($errors, IndependentInstallationGuard::inspectBuild($application, $commit));
$errors = array_merge($errors, IndependentInstallationGuard::inspectBackup($target, $backupManifest));

$cachedConfig = $application.'/bootstrap/cache/config.php';
if (is_file($cachedConfig)) {
    $configuration = require $cachedConfig;
    if (! is_array($configuration)) {
        $errors[] = 'Cached Laravel configuration is invalid.';
    } elseif (isset($environment)) {
        $errors = array_merge($errors, IndependentInstallationGuard::inspectCachedConfiguration($identity, $target, $environment, $configuration));
    }
}

if ($action === 'check-active') {
    if (! is_file($target['installed_marker'])
        || trim((string) file_get_contents($target['installed_marker'])) !== $commit) {
        $errors[] = 'Installed commit marker does not match the release.';
    }

    $entryPath = $target['public'].'/index.php';
    $expectedEntry = InstallationEntryPoint::render($application, $target['public'], $identity);
    if (! is_file($entryPath) || is_link($entryPath) || file_get_contents($entryPath) !== $expectedEntry) {
        $errors[] = 'Published entry point does not match the selected installation.';
    }

    $publicManifest = $target['public'].'/build/manifest.json';
    $applicationManifest = $application.'/public/build/manifest.json';
    if (! is_file($publicManifest) || ! is_file($applicationManifest)
        || hash_file('sha256', $publicManifest) !== hash_file('sha256', $applicationManifest)) {
        $errors[] = 'Published Vite manifest does not match the release.';
    }

    $publicStorage = $target['public'].'/storage';
    if (! is_link($publicStorage)
        || realpath($publicStorage) !== realpath($application.'/storage/app/public')) {
        $errors[] = 'Published storage link is missing or incorrect.';
    }
}

if ($errors !== []) {
    foreach (array_unique($errors) as $error) {
        fwrite(STDERR, $error."\n");
    }
    exit(1);
}

if ($action === 'render-entry') {
    echo InstallationEntryPoint::render($application, $target['public'], $identity);
} else {
    echo "Installation preflight passed for {$identity}.\n";
}
