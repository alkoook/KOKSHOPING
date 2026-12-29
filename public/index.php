<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Hostinger's separated public_html roots use a generated installation entry point.
$applicationPath = basename(__DIR__) === 'public' ? realpath(__DIR__.'/..') : false;

if ($applicationPath === false || ! is_file($applicationPath.'/bootstrap/app.php')) {
    http_response_code(503);
    exit('Application unavailable.');
}

if (file_exists($maintenance = $applicationPath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $applicationPath.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $applicationPath.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
