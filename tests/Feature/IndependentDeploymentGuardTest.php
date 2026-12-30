<?php

use App\Support\IndependentInstallationGuard;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

function independentDeploymentFixture(): array
{
    $root = sys_get_temp_dir().'/kokilo-deployment-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($root);
    $root = str_replace('\\', '/', realpath($root));
    $targets = [];

    foreach (['branch1', 'branch2', 'master'] as $identity) {
        $application = $root.'/'.$identity.'/application';
        $public = $root.'/'.$identity.'/public_html';
        File::ensureDirectoryExists($application.'/storage/app/public');
        foreach (['bootstrap', 'vendor', 'public/build', 'storage/framework', 'storage/logs', 'storage/app/private'] as $directory) {
            File::ensureDirectoryExists($application.'/'.$directory);
        }
        File::ensureDirectoryExists($public);
        $targets[$identity] = [
            'application' => str_replace('\\', '/', realpath($application)),
            'public' => str_replace('\\', '/', realpath($public)),
            'domain' => 'https://'.$identity.'.kokilo-sy.com',
            'database' => 'test_'.$identity,
            'database_user' => 'user_'.$identity,
        ];
    }

    return [$root, $targets];
}

function independentDeploymentLink(string $link, string $target): void
{
    if (PHP_OS_FAMILY === 'Windows') {
        (new Process(['powershell.exe', '-NoProfile', '-Command', 'New-Item -ItemType Junction -Path '.escapeshellarg($link).' -Target '.escapeshellarg($target).' | Out-Null']))->mustRun();
    } else {
        symlink($target, $link);
    }
}

it('accepts distinct canonical application and public paths', function () {
    [$root, $targets] = independentDeploymentFixture();

    try {
        expect(IndependentInstallationGuard::inspectPaths($targets, 'branch1'))->toBe([])
            ->and(IndependentInstallationGuard::inspectPaths($targets, 'branch2'))->toBe([])
            ->and(IndependentInstallationGuard::inspectPaths($targets, 'master'))->toBe([]);
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects a linked application path in either direction', function (string $identity) {
    [$root, $targets] = independentDeploymentFixture();
    $link = $root.'/'.$identity.'/linked-application';

    try {
        independentDeploymentLink($link, $targets[$identity]['application']);
        $targets[$identity]['application'] = $link;

        expect(IndependentInstallationGuard::inspectPaths($targets, $identity))->toContain($identity.' application path is linked or redirected.');
    } finally {
        rmdir($link);
        File::deleteDirectory($root);
    }
})->with(['branch1', 'branch2', 'master']);

it('rejects master application or public paths that overlap a branch', function (string $kind) {
    [$root, $targets] = independentDeploymentFixture();
    $targets['master'][$kind] = $targets['branch1'][$kind];

    try {
        expect(IndependentInstallationGuard::inspectPaths($targets, 'master'))->toContain(
            $kind === 'application' ? 'Application directories overlap.' : 'Public document roots overlap.'
        );
    } finally {
        File::deleteDirectory($root);
    }
})->with(['application', 'public']);

it('rejects master public roots that overlap any application directory', function () {
    [$root, $targets] = independentDeploymentFixture();
    $targets['master']['public'] = $targets['branch2']['application'];

    try {
        expect(IndependentInstallationGuard::inspectPaths($targets, 'master'))->toContain('Application and public directories overlap.');
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects a public storage link to the other installation', function () {
    [$root, $targets] = independentDeploymentFixture();
    $link = $targets['branch2']['public'].'/storage';

    try {
        independentDeploymentLink($link, $targets['branch1']['application'].'/storage/app/public');

        expect(IndependentInstallationGuard::inspectPaths($targets, 'branch2'))->toContain('Public storage link points outside this installation.');
    } finally {
        rmdir($link);
        File::deleteDirectory($root);
    }
});

it('validates the target environment and rejects identity or shared-state redirects', function (string $name, string $value, string $expectedError) {
    $target = [
        'application' => '/tmp/branch2', 'public' => '/tmp/branch2-public',
        'domain' => 'https://branch2.kokilo-sy.com', 'database' => 'u767871946_kokilo_branch2',
        'database_user' => 'u767871946_kokilo_v2',
    ];
    $environment = [
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => $target['domain'],
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'KOKILO_INSTALLATION' => 'branch2',
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => 'localhost', 'DB_DATABASE' => $target['database'],
        'DB_USERNAME' => $target['database_user'], 'SESSION_DRIVER' => 'database',
        'SESSION_COOKIE' => 'kokilo_branch2_session', 'SESSION_DOMAIN' => 'null',
        'SESSION_SECURE_COOKIE' => 'true', 'CACHE_STORE' => 'database',
        'QUEUE_CONNECTION' => 'database', 'QUEUE_FAILED_DRIVER' => 'database-uuids',
        'FILESYSTEM_DISK' => 'local',
    ];

    expect(IndependentInstallationGuard::inspectEnvironment('branch2', $target, $environment))->toBe([]);
    $environment[$name] = $value;
    expect(IndependentInstallationGuard::inspectEnvironment('branch2', $target, $environment))->toContain($expectedError);
})->with([
    ['DB_DATABASE', 'u767871946_kokilo', 'DB_DATABASE does not match the selected installation.'],
    ['DB_USERNAME', 'wrong_user', 'DB_USERNAME does not match the selected installation.'],
    ['KOKILO_INSTALLATION', 'branch1', 'KOKILO_INSTALLATION does not match the selected installation.'],
    ['DB_URL', 'mysql://other', 'DB_URL must not redirect this installation.'],
    ['DB_SOCKET', '/tmp/other.sock', 'DB_SOCKET must not redirect this installation.'],
    ['SESSION_DOMAIN', '.kokilo-sy.com', 'SESSION_DOMAIN must be host-only.'],
    ['SESSION_COOKIE', 'kokilo_branch1_session', 'SESSION_COOKIE does not match the selected installation.'],
    ['DB_QUEUE_CONNECTION', 'other', 'DB_QUEUE_CONNECTION must not redirect this installation.'],
    ['SESSION_SECURE_COOKIE', 'false', 'SESSION_SECURE_COOKIE must be true.'],
]);

it('requires a separate explicitly configured master database and host-only session', function () {
    $target = [
        'application' => '/tmp/master', 'public' => '/tmp/master-public',
        'domain' => 'https://master.kokilo-sy.com', 'database' => 'independent_master',
        'database_user' => 'independent_master_user',
    ];
    $environment = [
        'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => $target['domain'],
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'KOKILO_INSTALLATION' => 'master',
        'DB_CONNECTION' => 'mysql', 'DB_HOST' => 'localhost', 'DB_DATABASE' => $target['database'],
        'DB_USERNAME' => $target['database_user'], 'SESSION_DRIVER' => 'database',
        'SESSION_COOKIE' => 'kokilo_master_session', 'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'true',
        'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database', 'QUEUE_FAILED_DRIVER' => 'database-uuids',
        'FILESYSTEM_DISK' => 'local',
    ];
    expect(IndependentInstallationGuard::inspectEnvironment('master', $target, $environment))->toBe([]);
    $environment['SESSION_COOKIE'] = 'kokilo_branch2_session';
    expect(IndependentInstallationGuard::inspectEnvironment('master', $target, $environment))->toContain('SESSION_COOKIE does not match the selected installation.');
    $environment['SESSION_COOKIE'] = 'kokilo_master_session';
    $target['database'] = 'u767871946_kokilo';
    expect(IndependentInstallationGuard::inspectEnvironment('master', $target, $environment))->toContain('Master database target is missing or overlaps a branch.');
});

it('rejects cached configuration copied from the other installation', function () {
    $application = '/home/u767871946/kokilo-branch2';
    $target = ['application' => $application, 'domain' => 'https://branch2.kokilo-sy.com', 'database' => 'u767871946_kokilo_branch2'];
    $environment = [
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'DB_USERNAME' => 'u767871946_kokilo_v2',
        'DB_PASSWORD' => 'fixture-only',
        'DB_HOST' => 'localhost',
        'SESSION_COOKIE' => 'kokilo_branch2_session',
    ];
    $configuration = [
        'app' => ['url' => $target['domain'], 'key' => $environment['APP_KEY']],
        'kokshoping' => ['installation' => 'branch2'],
        'database' => ['default' => 'mysql', 'connections' => ['mysql' => [
            'url' => null, 'host' => 'localhost', 'database' => $target['database'],
            'username' => $environment['DB_USERNAME'], 'password' => $environment['DB_PASSWORD'],
        ]]],
        'session' => ['driver' => 'database', 'cookie' => $environment['SESSION_COOKIE'], 'domain' => null,
            'secure' => true, 'connection' => null, 'files' => $application.'/storage/framework/sessions'],
        'cache' => ['default' => 'database', 'stores' => ['database' => ['connection' => null, 'lock_connection' => null]]],
        'queue' => ['default' => 'database', 'connections' => ['database' => ['connection' => null]],
            'failed' => ['database' => 'mysql']],
        'filesystems' => ['default' => 'local', 'disks' => [
            'local' => ['root' => $application.'/storage/app/private'],
            'public' => ['root' => $application.'/storage/app/public'],
        ]],
        'logging' => ['channels' => ['single' => ['path' => $application.'/storage/logs/laravel.log']]],
    ];

    expect(IndependentInstallationGuard::inspectCachedConfiguration('branch2', $target, $environment, $configuration))->toBe([]);
    $configuration['database']['connections']['mysql']['unix_socket'] = '/tmp/other.sock';
    expect(IndependentInstallationGuard::inspectCachedConfiguration('branch2', $target, $environment, $configuration))
        ->toContain('Cached database, session, cache or queue configuration redirects shared state.');
    $configuration['database']['connections']['mysql']['unix_socket'] = '';
    $configuration['filesystems']['disks']['public']['root'] = '/home/u767871946/kokilo-app/storage/app/public';
    expect(IndependentInstallationGuard::inspectCachedConfiguration('branch2', $target, $environment, $configuration))
        ->toContain('Cached configuration storage_public does not match this installation.');
});

it('rejects missing and mismatched Vite artifacts', function () {
    [$root, $targets] = independentDeploymentFixture();
    $application = $targets['branch2']['application'];
    $build = $application.'/public/build';
    $commit = str_repeat('a', 40);

    try {
        expect(IndependentInstallationGuard::inspectBuild($application, $commit))->not->toBe([]);
        File::ensureDirectoryExists($build.'/assets');
        file_put_contents($build.'/.kokilo-commit', $commit);
        file_put_contents($build.'/assets/app.js', 'test asset');
        file_put_contents($build.'/manifest.json', json_encode(['resources/js/app.js' => ['file' => 'assets/app.js']]));
        expect(IndependentInstallationGuard::inspectBuild($application, $commit))->toBe([]);
        unlink($build.'/assets/app.js');
        expect(IndependentInstallationGuard::inspectBuild($application, $commit))->toContain('Vite manifest references an unavailable or unsafe asset.');
    } finally {
        File::deleteDirectory($root);
    }
});

it('checks backup identity and file hashes without treating file existence as recoverability', function () {
    [$root, $targets] = independentDeploymentFixture();
    $backupRoot = $root.'/backup';
    $backup = $backupRoot.'/snapshot';
    File::ensureDirectoryExists($backup);
    $target = ['backup' => str_replace('\\', '/', realpath($backupRoot)), 'database' => $targets['branch2']['database']];
    $files = [];

    try {
        foreach (['database' => 'db.sql', 'storage' => 'storage.tar', 'environment' => 'environment.enc'] as $kind => $name) {
            file_put_contents($backup.'/'.$name, $kind.' fixture');
            $files[$kind] = ['name' => $name, 'sha256' => hash_file('sha256', $backup.'/'.$name)];
        }
        $manifest = $backup.'/manifest.json';
        file_put_contents($manifest, json_encode([
            'database' => $target['database'], 'created_at' => date(DATE_ATOM), 'restore_verified_at' => date(DATE_ATOM),
            'installed_commit' => str_repeat('a', 40), 'build_manifest_sha256' => str_repeat('b', 64), 'files' => $files,
        ]));

        expect(IndependentInstallationGuard::inspectBackup($target, $manifest))->toBe([]);
        file_put_contents($backup.'/db.sql', 'changed fixture');
        expect(IndependentInstallationGuard::inspectBackup($target, $manifest))->toContain('Backup file integrity verification failed.');
    } finally {
        File::deleteDirectory($root);
    }
});

it('verifies the effective MariaDB identity and rejects cross-database access', function () {
    if (config('database.default') !== 'mysql') {
        test()->markTestSkipped('This boundary requires an isolated MariaDB test database.');
    }

    $connection = config('database.connections.mysql');
    $environment = [
        'DB_URL' => (string) ($connection['url'] ?? ''),
        'DB_HOST' => (string) $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => (string) $connection['database'],
        'DB_USERNAME' => (string) $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $target = ['database' => $environment['DB_DATABASE'], 'database_user' => $environment['DB_USERNAME']];

    expect(IndependentInstallationGuard::inspectDatabase($target, $environment, 'mysql'))->toBe([]);
    $environment['DB_SOCKET'] = '/tmp/other.sock';
    expect(IndependentInstallationGuard::inspectDatabase($target, $environment, 'mysql'))
        ->toContain('DB_SOCKET must be empty before database verification.');
    unset($environment['DB_SOCKET']);
    $target['database'] = 'another_installation';
    expect(IndependentInstallationGuard::inspectDatabase($target, $environment, 'mysql'))
        ->toContain('Database connection resolved to the wrong identity.');
});
