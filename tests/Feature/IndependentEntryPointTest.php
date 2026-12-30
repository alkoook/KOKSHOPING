<?php

use App\Support\IndependentInstallationGuard;
use App\Support\InstallationEntryPoint;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

function installationEntryFixture(): array
{
    $root = sys_get_temp_dir().'/kokilo-entry-'.bin2hex(random_bytes(8));
    $applications = [];
    $webRoots = [];

    foreach (['branch1' => 'FIRST', 'branch2' => 'SECOND', 'master' => 'MASTER'] as $identity => $response) {
        $application = $root.'/'.$identity.'/application';
        $webRoot = $root.'/'.$identity.'/public_html';
        foreach ([$application.'/bootstrap', $application.'/vendor', $application.'/storage/app/public', $webRoot] as $directory) {
            File::ensureDirectoryExists($directory);
        }
        file_put_contents($application.'/.kokilo-installation', $identity);
        file_put_contents($application.'/vendor/autoload.php', '<?php namespace Illuminate\Http; class Request { public static function capture(): self { return new self; } }');
        file_put_contents($application.'/bootstrap/app.php', '<?php return new class { public function handleRequest($request): void { echo '.var_export($response, true).'; } };');
        file_put_contents($webRoot.'/index.php', InstallationEntryPoint::render(realpath($application), realpath($webRoot), $identity));
        $applications[$identity] = $application;
        $webRoots[$identity] = $webRoot;
    }

    return [$root, $applications, $webRoots];
}

function executeInstallationEntry(string $file, array $environment = []): array
{
    $process = new Process([PHP_BINARY, $file], null, $environment);
    $process->mustRun();

    return [$process->getOutput(), $process->getErrorOutput()];
}

it('boots the explicitly selected installation and ignores a spoofed HTTP host', function () {
    [$root, , $webRoots] = installationEntryFixture();

    try {
        expect(executeInstallationEntry($webRoots['branch1'].'/index.php', ['HTTP_HOST' => 'branch2.kokilo-sy.com', 'DOCUMENT_ROOT' => $webRoots['branch1']])[0])->toBe('FIRST')
            ->and(executeInstallationEntry($webRoots['branch2'].'/index.php', ['HTTP_HOST' => 'kokilo-sy.com', 'DOCUMENT_ROOT' => $webRoots['branch2']])[0])->toBe('SECOND');
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects a missing application, wrong application path, and incorrect installation identity', function (string $mutation) {
    [$root, $applications, $webRoots] = installationEntryFixture();

    try {
        if ($mutation === 'missing-application') {
            rename($applications['branch2'], $root.'/missing-application');
        } elseif ($mutation === 'wrong-application') {
            $content = file_get_contents($webRoots['branch2'].'/index.php');
            file_put_contents($webRoots['branch2'].'/index.php', str_replace(str_replace('\\', '/', realpath($applications['branch2'])), str_replace('\\', '/', realpath($applications['branch1'])), $content));
        } else {
            file_put_contents($applications['branch2'].'/.kokilo-installation', 'branch1');
        }

        expect(executeInstallationEntry($webRoots['branch2'].'/index.php')[0])->toBe('Application unavailable.');
    } finally {
        File::deleteDirectory($root);
    }
})->with(['missing-application', 'wrong-application', 'wrong-identity']);

it('requires an explicit matching identity for the master entry point', function () {
    [$root, $applications, $webRoots] = installationEntryFixture();

    try {
        expect(executeInstallationEntry($webRoots['master'].'/index.php')[0])->toBe('MASTER');
        unlink($applications['master'].'/.kokilo-installation');
        expect(executeInstallationEntry($webRoots['master'].'/index.php')[0])->toBe('Application unavailable.');
        file_put_contents($applications['master'].'/.kokilo-installation', 'branch1');
        expect(executeInstallationEntry($webRoots['master'].'/index.php')[0])->toBe('Application unavailable.');
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects a repository entry point copied to a separated document root', function () {
    [$root, , $webRoots] = installationEntryFixture();

    try {
        copy(base_path('public/index.php'), $webRoots['branch2'].'/index.php');

        expect(executeInstallationEntry($webRoots['branch2'].'/index.php')[0])->toBe('Application unavailable.');
    } finally {
        File::deleteDirectory($root);
    }
});

it('boots a standard local Laravel public directory', function () {
    [$root, $applications, $webRoots] = installationEntryFixture();

    try {
        $localPublic = $applications['branch1'].'/public';
        File::ensureDirectoryExists($localPublic);
        copy(base_path('public/index.php'), $localPublic.'/index.php');

        expect(executeInstallationEntry($localPublic.'/index.php')[0])->toBe('FIRST');
    } finally {
        File::deleteDirectory($root);
    }
});

it('serves each generated entry point through local HTTP', function (string $identity, string $expected) {
    [$root, , $webRoots] = installationEntryFixture();
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $port = (int) substr(strrchr($address, ':'), 1);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $webRoots[$identity]]);

    try {
        $server->start();
        $body = false;
        for ($attempt = 0; $attempt < 50 && $body === false; $attempt++) {
            usleep(100000);
            $body = @file_get_contents('http://127.0.0.1:'.$port.'/index.php');
        }

        expect($body)->toBe($expected);
    } finally {
        $server->stop();
        File::deleteDirectory($root);
    }
})->with([['branch1', 'FIRST'], ['branch2', 'SECOND'], ['master', 'MASTER']]);

it('detects a linked root before activation even when HTTP canonicalization hides it from PHP', function () {
    [$root, $applications, $webRoots] = installationEntryFixture();
    $alias = $root.'/linked/public_html';
    File::ensureDirectoryExists(dirname($alias));

    if (PHP_OS_FAMILY === 'Windows') {
        $link = new Process(['powershell.exe', '-NoProfile', '-Command', 'New-Item -ItemType Junction -Path '.escapeshellarg($alias).' -Target '.escapeshellarg($webRoots['branch1']).' | Out-Null']);
        $link->mustRun();
    } else {
        symlink($webRoots['branch1'], $alias);
    }

    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $port = (int) substr(strrchr($address, ':'), 1);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $alias]);

    try {
        $server->start();
        $body = false;
        for ($attempt = 0; $attempt < 50 && $body === false; $attempt++) {
            usleep(100000);
            $body = @file_get_contents('http://127.0.0.1:'.$port.'/index.php');
        }

        $targets = [
            'branch1' => ['application' => $applications['branch1'], 'public' => $webRoots['branch1'], 'domain' => 'https://kokilo-sy.com', 'database' => 'first', 'database_user' => 'first'],
            'branch2' => ['application' => $applications['branch2'], 'public' => $alias, 'domain' => 'https://branch2.kokilo-sy.com', 'database' => 'second', 'database_user' => 'second'],
        ];

        expect($body)->toBe('FIRST')
            ->and(IndependentInstallationGuard::inspectPaths($targets, 'branch2'))->toContain('branch2 public path is linked or redirected.');
    } finally {
        $server->stop();
        rmdir($alias);
        File::deleteDirectory($root);
    }
});
