<?php
/*
 * The Academy's sitemap, served at /academy/sitemap.xml and listed in
 * robots.txt beside the main sitemap.xml. Built from the database, so a
 * course published in the admin console is listed without any other step.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

try {
    $courses = catalogue();
} catch (SupabaseError) {
    $courses = [];
}
$urls = [['/academy.html', '0.6']];
foreach ($courses as $course) {
    $urls[] = [course_url($course), '0.6'];
    try {
        if (course_sample($course['slug'])) {
            $urls[] = [sample_url($course), '0.5'];
        }
    } catch (SupabaseError) {
    }
}

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($urls as [$path, $priority]) {
    printf("    <url><loc>%s</loc><changefreq>monthly</changefreq><priority>%s</priority></url>\n",
        htmlspecialchars(absolute_url($path), ENT_XML1), $priority);
}
echo "</urlset>\n";
