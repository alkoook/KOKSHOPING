<?php

namespace App\Support;

use InvalidArgumentException;

final class InstallationEntryPoint
{
    public static function render(string $applicationPath, string $publicPath, string $identity): string
    {
        $applicationPath = str_replace('\\', '/', $applicationPath);
        $publicPath = str_replace('\\', '/', $publicPath);

        if (! in_array($identity, ['branch1', 'branch2', 'master'], true)
            || preg_match('~^(?:/|[A-Za-z]:/)~', $applicationPath) !== 1
            || preg_match('~^(?:/|[A-Za-z]:/)~', $publicPath) !== 1) {
            throw new InvalidArgumentException('Invalid installation entry point configuration.');
        }

        $application = var_export($applicationPath, true);
        $public = var_export($publicPath, true);
        $marker = var_export($identity, true);

        return <<<PHP
<?php

use Illuminate\\Foundation\\Application;
use Illuminate\\Http\\Request;

define('LARAVEL_START', microtime(true));

\$expectedPublicPath = {$public};
\$expectedApplicationPath = {$application};
\$expectedIdentity = {$marker};
define('KOKILO_EXPECTED_INSTALLATION', \$expectedIdentity);
\$servedDocumentRoot = \$_SERVER['DOCUMENT_ROOT'] ?? null;

if (str_replace('\\\\', '/', __DIR__) !== \$expectedPublicPath
    || (PHP_SAPI !== 'cli' && \$servedDocumentRoot !== null && str_replace('\\\\', '/', rtrim(\$servedDocumentRoot, '/\\\\')) !== \$expectedPublicPath)
    || str_replace('\\\\', '/', (string) realpath(\$expectedApplicationPath)) !== \$expectedApplicationPath
    || ! is_file(\$expectedApplicationPath.'/bootstrap/app.php')
    || (\$expectedIdentity !== 'branch1' && ! is_file(\$expectedApplicationPath.'/.kokilo-installation'))
    || (is_file(\$expectedApplicationPath.'/.kokilo-installation')
        && trim((string) file_get_contents(\$expectedApplicationPath.'/.kokilo-installation')) !== \$expectedIdentity)) {
    http_response_code(503);
    exit('Application unavailable.');
}

if (file_exists(\$maintenance = \$expectedApplicationPath.'/storage/framework/maintenance.php')) {
    require \$maintenance;
}

require \$expectedApplicationPath.'/vendor/autoload.php';

/** @var Application \$app */
\$app = require_once \$expectedApplicationPath.'/bootstrap/app.php';

\$app->handleRequest(Request::capture());

PHP;
    }
}
