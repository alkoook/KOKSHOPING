<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Hostinger keeps the application outside the domain's public_html directory.
$applicationPath = is_dir(__DIR__.'/../bootstrap')
    ? dirname(__DIR__)
    : dirname(__DIR__, 3).'/kokilo-app';

if (! is_file($applicationPath.'/bootstrap/app.php')) {
    http_response_code(503);
    exit('Application unavailable.');
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $applicationPath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $applicationPath.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once $applicationPath.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
