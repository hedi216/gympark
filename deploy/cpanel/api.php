<?php

// Public entry point of the API. The application itself stays outside every web root, in "gympark-api".
// Looked up next to the web root, then one level higher (web root nested in public_html).
foreach ([dirname(__DIR__), dirname(__DIR__, 2)] as $parent) {
    if (is_file("$parent/gympark-api/vendor/autoload.php")) {
        $base = "$parent/gympark-api";
        break;
    }
}
if (! isset($base)) {
    http_response_code(503);
    exit;
}

define('LARAVEL_START', microtime(true));
if (is_file($maintenance = "$base/storage/framework/maintenance.php")) {
    require $maintenance;
}
require "$base/vendor/autoload.php";
$app = require_once "$base/bootstrap/app.php";
$app->handleRequest(Illuminate\Http\Request::capture());
