<?php
/*
 * The public catalogue: published courses and their free sample lessons,
 * read from Supabase with the publishable key, exactly what any visitor may
 * see. Results are cached in files for a few minutes so pages stay fast;
 * every admin save clears the cache. If Supabase is unreachable, the last
 * good copy is served instead of an error.
 */
declare(strict_types=1);

const CATALOGUE_TTL = 300;

/* Outside public_html by default, beside the settings file. */
function cache_dir(): ?string
{
    $dir = setting('CACHE_DIR') ?: dirname(__DIR__, 3) . '/ostento-academy-cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    return is_writable($dir) ? $dir : null;
}

function cached(string $key, callable $load): mixed
{
    $dir = cache_dir();
    $file = $dir ? $dir . '/catalogue-' . preg_replace('/[^a-z0-9_-]/', '_', $key) . '.json' : null;
    $stale = null;
    if ($file && is_file($file)) {
        $entry = json_decode((string) file_get_contents($file), true);
        if (is_array($entry) && array_key_exists('data', $entry)) {
            if (time() - (int) ($entry['at'] ?? 0) < CATALOGUE_TTL) {
                return $entry['data'];
            }
            $stale = $entry;
        }
    }
    try {
        $data = $load();
    } catch (SupabaseError $error) {
        if ($stale !== null) {
            return $stale['data'];
        }
        throw $error;
    }
    if ($file) {
        // Write then rename, so a reader never sees half a file.
        $temp = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temp, json_encode(['at' => time(), 'data' => $data])) !== false) {
            rename($temp, $file);
        }
    }
    return $data;
}

function clear_catalogue_cache(): void
{
    $dir = cache_dir();
    if ($dir) {
        foreach (glob($dir . '/catalogue-*.json') ?: [] as $file) {
            @unlink($file);
        }
    }
}

/** Published courses in display order. */
function catalogue(): array
{
    $courses = cached('courses', fn () => db('courses?select=*&is_published=eq.true&order=sort_order.asc,title.asc'));
    return is_array($courses) ? $courses : [];
}

function find_course(string $slug): ?array
{
    foreach (catalogue() as $course) {
        if (($course['slug'] ?? '') === $slug) {
            return $course;
        }
    }
    return null;
}

/** The course's published free sample, or null. */
function course_sample(string $slug): ?array
{
    $sample = cached('sample-' . $slug, fn () => db('rpc/sample_lesson', [
        'method' => 'POST',
        'body' => ['p_course_slug' => $slug],
    ]));
    return is_array($sample) ? $sample : null;
}

/**
 * The published lesson list of a course, for its "Course content": titles,
 * modules, order, the free sample and whether there is video. Never lesson
 * text. Null when it cannot be read (for example before the course_outline
 * database update is applied), and the page falls back to the outline topics.
 */
function course_outline(string $slug): ?array
{
    $outline = cached('outline-' . $slug, function () use ($slug) {
        try {
            return db('rpc/course_outline', ['method' => 'POST', 'body' => ['p_course_slug' => $slug]]);
        } catch (SupabaseError) {
            return ['unavailable' => true];
        }
    });
    return is_array($outline) && !isset($outline['unavailable']) ? $outline : null;
}

/** Approved reviews, newest first: [course_id => [review, ...]]. */
function approved_reviews(): array
{
    try {
        $rows = cached('reviews', fn () => db('course_reviews?select=course_id,rating,comment,reviewer_name,created_at&status=eq.approved&order=created_at.desc&limit=500'));
    } catch (SupabaseError) {
        return [];
    }
    $byCourse = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $byCourse[$row['course_id']][] = $row;
    }
    foreach ($byCourse as &$list) {
        usort($list, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
    }
    return $byCourse;
}

/** A course's rating from its approved reviews, or null with none. */
function course_rating(array $reviews): ?array
{
    if (!$reviews) {
        return null;
    }
    $counts = array_fill_keys([5, 4, 3, 2, 1], 0);
    foreach ($reviews as $r) {
        $counts[max(1, min(5, (int) $r['rating']))]++;
    }
    $total = count($reviews);
    $sum = 0;
    foreach ($counts as $stars => $n) {
        $sum += $stars * $n;
    }
    return ['average' => round($sum / $total, 1), 'count' => $total, 'counts' => $counts];
}

/* Original covers were /images/<name>; uploaded ones are uploads/covers/<name>. */
function cover_url(?string $cover): string
{
    $cover = (string) $cover;
    if (preg_match('#^/images/([a-z0-9_-]+\.(?:webp|jpe?g|png))$#', $cover, $m)) {
        return '/assets/images/academy/' . $m[1];
    }
    if (preg_match('#^uploads/covers/[a-z0-9_-]+\.(?:webp|jpe?g|png)$#', $cover)) {
        return '/academy/' . $cover;
    }
    return '/assets/images/academy/digital-skills-hub.webp';
}

function course_url(array $course): string
{
    return '/academy/' . $course['slug'] . '.html';
}

function sample_url(array $course): string
{
    return '/academy/' . $course['slug'] . '-sample.html';
}

function absolute_url(string $path): string
{
    return site_origin() . $path;
}

function course_label(array $course): string
{
    return h(ucfirst(strtolower((string) $course['category']))) . ' &middot; ' . h((string) $course['level']);
}

function course_price(array $course): string
{
    if ($course['price_minor'] === null) {
        return !empty($course['enrollment_open']) ? 'Free' : 'Enrolment opening soon';
    }
    return ($course['currency'] ?? 'ZMW') . ' ' . number_format(((int) $course['price_minor']) / 100, 2);
}

function enquiry_link(string $subject): string
{
    return 'mailto:growth@ostentomedia-agency.com?subject=' . rawurlencode($subject);
}

/* A page that does not exist, in the site's design, with a real 404 status. */
function not_found_page(string $message = 'That page has moved or does not exist.'): never
{
    http_response_code(404);
    academy_page_start(['title' => 'Page not found | Ostento Academy']);
    ?>
    <main id="main" class="standalone-main">
        <section class="section">
            <div class="container">
                <div class="sec-head">
                    <h1 class="sec-title">Page not found</h1>
                    <p><?= h($message) ?></p>
                </div>
                <div class="hero__actions">
                    <a class="btn btn--primary btn--lg" href="/academy.html">See all courses</a>
                    <a class="btn btn--secondary btn--lg" href="/index.html">Go to the home page</a>
                </div>
            </div>
        </section>
    </main>
    <?php
    academy_page_end();
    exit;
}
