<?php
/*
 * Router for PHP's built-in server in local tests, standing in for the
 * Academy rewrites in the root .htaccess (the built-in server ignores
 * .htaccess). Keep the patterns in step with that file. Never upload.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$routes = [
    '#^/academy\.html$#' => ['academy/home.php', null],
    '#^/academy/sitemap\.xml$#' => ['academy/sitemap.php', null],
    '#^/academy/([a-z0-9]+(?:-[a-z0-9]+)*)-sample\.html$#' => ['academy/sample.php', 'course'],
    '#^/academy/([a-z0-9]+(?:-[a-z0-9]+)*)\.html$#' => ['academy/course.php', 'course'],
];
foreach ($routes as $pattern => [$script, $param]) {
    if (preg_match($pattern, $path, $m)) {
        if ($param) {
            $_GET[$param] = $m[1];
        }
        $_SERVER['SCRIPT_NAME'] = '/' . $script;
        chdir(dirname(__DIR__, 2) . '/' . dirname($script));
        require dirname(__DIR__, 2) . '/' . $script;
        return true;
    }
}
// Library and test folders are blocked on the real server by .htaccess.
if (preg_match('#^/(academy/lib|tests|database|tools)/#', $path)) {
    http_response_code(403);
    return true;
}
// /academy/admin/ is served by academy/admin/index.php.
if (preg_match('#/$#', $path) && is_file(dirname(__DIR__, 2) . $path . 'index.php')) {
    require dirname(__DIR__, 2) . $path . 'index.php';
    return true;
}
return false;
