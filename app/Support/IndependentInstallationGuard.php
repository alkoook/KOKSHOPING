<?php

namespace App\Support;

final class IndependentInstallationGuard
{
    /**
     * @return array<string, array{application: string, public: string, domain: string, database: string, database_user: string, backup: string, artifact: string, installed_marker: string, lock: string}>
     */
    public static function productionTargets(): array
    {
        $home = '/home/u767871946';

        return [
            'branch1' => [
                'application' => $home.'/kokilo-app',
                'public' => $home.'/domains/kokilo-sy.com/public_html',
                'domain' => 'https://kokilo-sy.com',
                'database' => 'u767871946_kokilo',
                'database_user' => '',
                'backup' => $home.'/kokilo-backups',
                'artifact' => $home.'/kokilo-release-artifacts/branch1',
                'installed_marker' => $home.'/kokilo-app/storage/app/.kokilo-installed-commit',
                'lock' => $home.'/kokilo-app/storage/app/.kokilo-deployment.lock',
            ],
            'branch2' => [
                'application' => $home.'/kokilo-branch2',
                'public' => $home.'/domains/branch2.kokilo-sy.com/public_html',
                'domain' => 'https://branch2.kokilo-sy.com',
                'database' => 'u767871946_kokilo_branch2',
                'database_user' => 'u767871946_kokilo_v2',
                'backup' => $home.'/kokilo-branch2-backups',
                'artifact' => $home.'/kokilo-release-artifacts/branch2',
                'installed_marker' => $home.'/kokilo-branch2/storage/app/.kokilo-installed-commit',
                'lock' => $home.'/kokilo-branch2/storage/app/.kokilo-deployment.lock',
            ],
            'master' => [
                'application' => $home.'/kokilo-master',
                'public' => $home.'/domains/master.kokilo-sy.com/public_html',
                'domain' => 'https://master.kokilo-sy.com',
                'database' => getenv('KOKILO_MASTER_DATABASE') ?: '',
                'database_user' => getenv('KOKILO_MASTER_DATABASE_USER') ?: '',
                'backup' => $home.'/kokilo-master-backups',
                'artifact' => $home.'/kokilo-release-artifacts/master',
                'installed_marker' => $home.'/kokilo-master/storage/app/.kokilo-installed-commit',
                'lock' => $home.'/kokilo-master/storage/app/.kokilo-deployment.lock',
            ],
        ];
    }

    /**
     * @param  array<string, array{application: string, public: string, domain: string, database: string, database_user: string}>  $targets
     * @return list<string>
     */
    public static function inspectPaths(array $targets, string $selected): array
    {
        if (! isset($targets[$selected]) || ! in_array($selected, ['branch1', 'branch2', 'master'], true)) {
            return ['Unknown deployment target.'];
        }

        $errors = [];
        $canonical = [];

        foreach ($targets as $identity => $target) {
            foreach (['application', 'public'] as $kind) {
                $configured = self::normalize($target[$kind]);
                $existing = realpath($configured);

                if ($existing === false) {
                    if ($identity === $selected) {
                        $errors[] = $identity.' '.$kind.' directory is missing.';
                    }

                    continue;
                }

                $resolved = self::normalize($existing);
                $canonical[$identity][$kind] = $resolved;
                if ($resolved !== $configured || is_link($configured)) {
                    $errors[] = $identity.' '.$kind.' path is linked or redirected.';
                }
            }
        }

        foreach (['application' => 'Application directories overlap.', 'public' => 'Public document roots overlap.'] as $kind => $message) {
            $paths = array_column($canonical, $kind);
            foreach ($paths as $index => $path) {
                foreach (array_slice($paths, $index + 1) as $other) {
                    if ($path === $other || str_starts_with($path, $other.'/') || str_starts_with($other, $path.'/')) {
                        $errors[] = $message;
                    }
                }
            }
        }
        foreach (array_column($canonical, 'application') as $applicationPath) {
            foreach (array_column($canonical, 'public') as $publicPath) {
                if ($applicationPath === $publicPath || str_starts_with($applicationPath, $publicPath.'/') || str_starts_with($publicPath, $applicationPath.'/')) {
                    $errors[] = 'Application and public directories overlap.';
                }
            }
        }

        $application = self::normalize($targets[$selected]['application']);
        $public = self::normalize($targets[$selected]['public']);
        $storage = $application.'/storage';
        $publicStorage = $public.'/storage';

        foreach (['bootstrap', 'vendor', 'public/build', 'storage/framework', 'storage/logs', 'storage/app/private'] as $directory) {
            $path = $application.'/'.$directory;
            if (realpath($path) === false || self::normalize((string) realpath($path)) !== $path) {
                $errors[] = $directory.' directory is missing or redirected.';
            }
        }

        if (realpath($storage) === false || self::normalize((string) realpath($storage)) !== $storage || is_link($storage)) {
            $errors[] = 'Application storage path is missing or redirected.';
        }

        if (realpath($storage.'/app/public') === false
            || self::normalize((string) realpath($storage.'/app/public')) !== $storage.'/app/public') {
            $errors[] = 'Public upload storage is missing or redirected.';
        }

        if (file_exists($publicStorage) || is_link($publicStorage)) {
            if (! is_link($publicStorage) || self::normalize((string) realpath($publicStorage)) !== $storage.'/app/public') {
                $errors[] = 'Public storage link points outside this installation.';
            }
        }

        return $errors;
    }

    /**
     * @param  array{database: string, database_user: string}  $target
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public static function inspectDatabase(array $target, array $environment, string $otherDatabase): array
    {
        if (! in_array($environment['DB_URL'] ?? '', ['', 'null'], true)) {
            return ['DB_URL must be empty before database verification.'];
        }

        if (! in_array($environment['DB_SOCKET'] ?? '', ['', 'null'], true)) {
            return ['DB_SOCKET must be empty before database verification.'];
        }

        try {
            $connection = new \PDO(
                sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    $environment['DB_HOST'] ?? '',
                    $environment['DB_PORT'] ?? '3306',
                    $environment['DB_DATABASE'] ?? ''
                ),
                $environment['DB_USERNAME'] ?? '',
                $environment['DB_PASSWORD'] ?? '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
            $identity = $connection->query('SELECT DATABASE(), CURRENT_USER()')->fetch(\PDO::FETCH_NUM);
        } catch (\PDOException) {
            return ['Database connection or identity verification failed.'];
        }

        if (($identity[0] ?? null) !== $target['database']
            || explode('@', (string) ($identity[1] ?? ''), 2)[0] !== ($environment['DB_USERNAME'] ?? '')) {
            return ['Database connection resolved to the wrong identity.'];
        }

        if ($target['database_user'] !== '' && ($environment['DB_USERNAME'] ?? '') !== $target['database_user']) {
            return ['Database user does not match the target.'];
        }

        if (preg_match('/^[A-Za-z0-9_]+$/', $otherDatabase) !== 1) {
            return ['Other database identity is invalid.'];
        }

        try {
            $connection->query('SHOW TABLES FROM `'.$otherDatabase.'`')->fetchAll();

            return ['Database user can access the other installation.'];
        } catch (\PDOException $exception) {
            if (! in_array((int) ($exception->errorInfo[1] ?? 0), [1044, 1142], true)) {
                return ['Cross-database permission verification was inconclusive.'];
            }
        }

        return [];
    }

    /** @return list<string> */
    public static function inspectBuild(string $applicationPath, string $commit): array
    {
        $build = $applicationPath.'/public/build';
        $marker = $build.'/.kokilo-commit';
        $manifestPath = $build.'/manifest.json';

        if (preg_match('/^[a-f0-9]{40}$/', $commit) !== 1
            || ! is_file($marker)
            || trim((string) file_get_contents($marker)) !== $commit
            || ! is_file($manifestPath)) {
            return ['Release commit or Vite build identity is missing or incorrect.'];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest) || $manifest === []) {
            return ['Vite manifest is invalid.'];
        }

        foreach ($manifest as $entry) {
            if (! is_array($entry)) {
                return ['Vite manifest entry is invalid.'];
            }

            $files = array_merge(
                isset($entry['file']) ? [$entry['file']] : [],
                $entry['css'] ?? [],
                $entry['assets'] ?? []
            );

            foreach ($files as $file) {
                if (! is_string($file) || str_contains($file, '..') || str_starts_with($file, '/')
                    || ! is_file($build.'/'.$file)) {
                    return ['Vite manifest references an unavailable or unsafe asset.'];
                }
            }
        }

        return [];
    }

    /**
     * @param  array{backup: string, database: string}  $target
     * @return list<string>
     */
    public static function inspectBackup(array $target, string $manifestPath): array
    {
        $backupDirectory = realpath($target['backup']);
        $manifestDirectory = realpath(dirname($manifestPath));

        if ($backupDirectory === false || self::normalize($backupDirectory) !== self::normalize($target['backup'])
            || $manifestDirectory === false
            || ! (self::normalize($manifestDirectory) === self::normalize($backupDirectory)
                || str_starts_with(self::normalize($manifestDirectory), self::normalize($backupDirectory).'/'))
            || self::normalize($manifestDirectory) !== self::normalize(dirname($manifestPath))
            || ! is_file($manifestPath)
            || is_link($manifestPath)) {
            return ['Backup manifest is missing or outside this installation.'];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $createdAt = is_array($manifest) && is_string($manifest['created_at'] ?? null) ? strtotime($manifest['created_at']) : false;
        $restoredAt = is_array($manifest) && is_string($manifest['restore_verified_at'] ?? null) ? strtotime($manifest['restore_verified_at']) : false;
        if (! is_array($manifest) || ($manifest['database'] ?? null) !== $target['database']
            || $createdAt === false || $createdAt < time() - 86400 || $createdAt > time()
            || $restoredAt === false || $restoredAt < $createdAt || $restoredAt > time()
            || ! is_string($manifest['installed_commit'] ?? null)
            || preg_match('/^[a-f0-9]{40}$/', $manifest['installed_commit']) !== 1
            || ! is_string($manifest['build_manifest_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/', $manifest['build_manifest_sha256']) !== 1
            || ! isset($manifest['files']) || ! is_array($manifest['files'])) {
            return ['Backup identity or restoration evidence is missing.'];
        }

        foreach (['database', 'storage', 'environment'] as $kind) {
            $item = $manifest['files'][$kind] ?? null;
            if (! is_array($item) || ! isset($item['name'], $item['sha256'])
                || ! is_string($item['name']) || basename($item['name']) !== $item['name']
                || ! is_string($item['sha256']) || preg_match('/^[a-f0-9]{64}$/', $item['sha256']) !== 1) {
                return ['Backup file metadata is invalid.'];
            }

            $file = $manifestDirectory.DIRECTORY_SEPARATOR.$item['name'];
            if (! is_file($file) || is_link($file) || hash_file('sha256', $file) !== $item['sha256']) {
                return ['Backup file integrity verification failed.'];
            }
        }

        return [];
    }

    /**
     * @param  array{application: string, public: string, domain: string, database: string, database_user: string}  $target
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public static function inspectEnvironment(string $identity, array $target, array $environment): array
    {
        $errors = [];
        $expected = [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $target['domain'],
            'DB_HOST' => 'localhost',
            'DB_DATABASE' => $target['database'],
            'DB_CONNECTION' => 'mysql',
            'SESSION_DRIVER' => 'database',
            'CACHE_STORE' => 'database',
            'QUEUE_CONNECTION' => 'database',
            'QUEUE_FAILED_DRIVER' => 'database-uuids',
            'FILESYSTEM_DISK' => 'local',
        ];

        if (in_array($identity, ['branch2', 'master'], true)) {
            $expected['KOKILO_INSTALLATION'] = $identity;
            $expected['DB_USERNAME'] = $target['database_user'];
            $expected['SESSION_COOKIE'] = 'kokilo_'.$identity.'_session';
            if ($identity === 'master' && (preg_match('/^[A-Za-z0-9_]+$/', $target['database']) !== 1
                || preg_match('/^[A-Za-z0-9_]+$/', $target['database_user']) !== 1
                || in_array($target['database'], ['u767871946_kokilo', 'u767871946_kokilo_branch2'], true)
                || $target['database_user'] === 'u767871946_kokilo_v2')) {
                $errors[] = 'Master database target is missing or overlaps a branch.';
            }
        } elseif (isset($environment['KOKILO_INSTALLATION'])) {
            $expected['KOKILO_INSTALLATION'] = 'branch1';
        }

        foreach ($expected as $name => $value) {
            if (($environment[$name] ?? null) !== $value) {
                $errors[] = $name.' does not match the selected installation.';
            }
        }

        foreach (['DB_URL', 'DB_SOCKET', 'SESSION_CONNECTION', 'DB_CACHE_CONNECTION', 'DB_CACHE_LOCK_CONNECTION', 'DB_QUEUE_CONNECTION', 'REDIS_URL', 'AWS_URL', 'ASSET_URL', 'CACHE_STORAGE_PATH', 'VIEW_COMPILED_PATH'] as $name) {
            if (! in_array($environment[$name] ?? '', ['', 'null'], true)) {
                $errors[] = $name.' must not redirect this installation.';
            }
        }

        if (! in_array($environment['SESSION_DOMAIN'] ?? '', ['', 'null'], true)) {
            $errors[] = 'SESSION_DOMAIN must be host-only.';
        }

        if (($environment['SESSION_SECURE_COOKIE'] ?? null) !== 'true') {
            $errors[] = 'SESSION_SECURE_COOKIE must be true.';
        }

        if (($environment['APP_MAINTENANCE_DRIVER'] ?? 'file') !== 'file') {
            $errors[] = 'Maintenance state must use this installation filesystem.';
        }

        $key = $environment['APP_KEY'] ?? '';
        if (! str_starts_with($key, 'base64:') || strlen((string) base64_decode(substr($key, 7), true)) !== 32) {
            $errors[] = 'APP_KEY is missing.';
        }

        if ($identity === 'branch1' && ($environment['DB_USERNAME'] ?? '') === 'u767871946_kokilo_v2') {
            $errors[] = 'Branch 1 cannot use the Branch 2 database user.';
        }

        return $errors;
    }

    /**
     * @param  array{application: string, domain: string, database: string}  $target
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>  $configuration
     * @return list<string>
     */
    public static function inspectCachedConfiguration(string $identity, array $target, array $environment, array $configuration): array
    {
        $application = $target['application'];
        $database = $configuration['database']['connections']['mysql'] ?? [];
        $expected = [
            'installation' => $configuration['kokshoping']['installation'] ?? 'branch1',
            'url' => $configuration['app']['url'] ?? null,
            'key' => $configuration['app']['key'] ?? null,
            'connection' => $configuration['database']['default'] ?? null,
            'database' => $database['database'] ?? null,
            'username' => $database['username'] ?? null,
            'password' => $database['password'] ?? null,
            'host' => $database['host'] ?? null,
            'session_driver' => $configuration['session']['driver'] ?? null,
            'session_cookie' => $configuration['session']['cookie'] ?? null,
            'cache_store' => $configuration['cache']['default'] ?? null,
            'queue_connection' => $configuration['queue']['default'] ?? null,
            'filesystem' => $configuration['filesystems']['default'] ?? null,
            'storage_private' => $configuration['filesystems']['disks']['local']['root'] ?? null,
            'storage_public' => $configuration['filesystems']['disks']['public']['root'] ?? null,
            'session_files' => $configuration['session']['files'] ?? null,
            'log_file' => $configuration['logging']['channels']['single']['path'] ?? null,
        ];
        $required = [
            'installation' => $identity,
            'url' => $target['domain'],
            'key' => $environment['APP_KEY'] ?? null,
            'connection' => 'mysql',
            'database' => $target['database'],
            'username' => $environment['DB_USERNAME'] ?? null,
            'password' => $environment['DB_PASSWORD'] ?? null,
            'host' => $environment['DB_HOST'] ?? null,
            'session_driver' => 'database',
            'session_cookie' => $environment['SESSION_COOKIE'] ?? 'kokilo-session',
            'cache_store' => 'database',
            'queue_connection' => 'database',
            'filesystem' => 'local',
            'storage_private' => $application.'/storage/app/private',
            'storage_public' => $application.'/storage/app/public',
            'session_files' => $application.'/storage/framework/sessions',
            'log_file' => $application.'/storage/logs/laravel.log',
        ];

        $errors = [];
        foreach ($required as $name => $value) {
            if ($expected[$name] !== $value) {
                $errors[] = 'Cached configuration '.$name.' does not match this installation.';
            }
        }

        if (! in_array($database['url'] ?? null, [null, ''], true)
            || ! in_array($database['unix_socket'] ?? null, [null, ''], true)
            || ($configuration['session']['domain'] ?? null) !== null
            || ($configuration['session']['secure'] ?? null) !== true
            || ($configuration['session']['connection'] ?? null) !== null
            || ($configuration['cache']['stores']['database']['connection'] ?? null) !== null
            || ($configuration['cache']['stores']['database']['lock_connection'] ?? null) !== null
            || ($configuration['queue']['connections']['database']['connection'] ?? null) !== null
            || ($configuration['queue']['failed']['database'] ?? null) !== 'mysql') {
            $errors[] = 'Cached database, session, cache or queue configuration redirects shared state.';
        }

        return $errors;
    }

    private static function normalize(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
