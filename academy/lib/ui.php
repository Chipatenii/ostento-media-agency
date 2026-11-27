<?php
/*
 * Shared Academy interface pieces: the Academy bar under the site header,
 * course cards, course progress and the course contents list. Everything
 * here is escaped with h(); course text always comes from the database.
 *
 * Public pages are cached, so they never print who is signed in. The bar's
 * account slot and any "continue learning" state on them are filled in by
 * assets/js/academy-ui.js from api/me.php. Private pages pass the student
 * to academy_page_start() and the bar is rendered signed in straight away.
 */
declare(strict_types=1);

/** Small inline icons, decorative only (aria-hidden). */
function icon(string $name): string
{
    $paths = [
        'book' => '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 0 6.5 23H20v-5"/>',
        'play' => '<circle cx="12" cy="12" r="9"/><path d="m10 8.5 5 3.5-5 3.5z"/>',
        'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'phone' => '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/>',
        'award' => '<circle cx="12" cy="9" r="6"/><path d="m8.5 14 -1.5 8 5-3 5 3-1.5-8"/>',
        'list' => '<path d="M9 6h11M9 12h11M9 18h11"/><path d="M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'spark' => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'pen' => '<path d="M12 19l7-7 3 3-7 7z"/><path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18z"/><path d="M2 2l7.6 7.6"/><circle cx="11" cy="11" r="2"/>',
        'code' => '<path d="m16 18 6-6-6-6M8 6l-6 6 6 6"/>',
        'megaphone' => '<path d="M3 11v2a1 1 0 0 0 1 1h3l6 4V6L7 10H4a1 1 0 0 0-1 1z"/><path d="M16.5 8.5a5 5 0 0 1 0 7M19.5 5.5a9 9 0 0 1 0 13"/>',
        'back' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? '') . '</svg>';
}

/** An icon for a course category, chosen from its name; a book for anything new. */
function category_icon(string $category): string
{
    return match (true) {
        (bool) preg_match('/design|art|creat|brand|photo|video/i', $category) => 'pen',
        (bool) preg_match('/build|web|code|develop|tech|software|data/i', $category) => 'code',
        (bool) preg_match('/grow|market|business|sales|social|ads/i', $category) => 'megaphone',
        default => 'book',
    };
}

function first_name(array $student): string
{
    return explode(' ', trim((string) ($student['profile']['full_name'] ?? '')))[0] ?: 'Student';
}

function initials(array $student): string
{
    $parts = preg_split('/\s+/', trim((string) ($student['profile']['full_name'] ?? ''))) ?: [];
    $letters = '';
    foreach ([reset($parts), count($parts) > 1 ? end($parts) : ''] as $part) {
        $first = function_exists('mb_substr') ? mb_substr((string) $part, 0, 1) : substr((string) $part, 0, 1);
        $letters .= function_exists('mb_strtoupper') ? mb_strtoupper($first) : strtoupper($first);
    }
    return $letters !== '' ? $letters : 'S';
}

/** "8 topics", from the course outline. */
function topic_count(array $course): int
{
    return count($course['syllabus'] ?? []);
}

function plural(int $n, string $one, ?string $many = null): string
{
    return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}

/**
 * A student's place in one course.
 * @param array $lessons the course's published lessons, in order
 * @param array $progress [lesson_id => progress row]
 * @return array{done:int,total:int,percent:int,next:?array,complete:bool,started:bool,lessons:int}
 */
function course_progress(array $lessons, array $progress): array
{
    $required = array_values(array_filter($lessons, fn ($l) => !empty($l['is_required'])));
    $done = count(array_filter($required, fn ($l) => !empty($progress[$l['id']]['completed_at'])));
    $next = null;
    foreach ($lessons as $l) {
        if (empty($progress[$l['id']]['completed_at'])) {
            $next = $l;
            break;
        }
    }
    $started = (bool) array_filter($lessons, fn ($l) => isset($progress[$l['id']]));
    return [
        'done' => $done,
        'total' => count($required),
        'percent' => $required ? (int) round($done / count($required) * 100) : 0,
        'next' => $next ?? ($lessons[0] ?? null),
        'complete' => $required && $done === count($required),
        'started' => $started,
        'lessons' => count($lessons),
    ];
}

function progress_bar(int $percent, string $label): string
{
    $percent = max(0, min(100, $percent));
    return '<div class="progress" role="progressbar" aria-label="' . h($label) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $percent . '"><span style="width: ' . $percent . '%"></span></div>';
}

/** The Academy's own navigation, under the site header on every Academy page. */
function academy_bar(array $page): void
{
    $section = $page['section'] ?? '';
    $student = $page['student'] ?? null;
    $links = [
        'courses' => ['/academy.html#courses', 'Courses'],
        'pricing' => ['/academy/pricing.php', 'Pricing'],
        'learning' => ['/academy/dashboard.php', 'My learning'],
    ];
    ?>
    <nav class="academy-bar" aria-label="Ostento Academy">
        <div class="container academy-bar__inner">
            <a class="academy-bar__brand" href="/academy.html"><span class="academy-bar__mark" aria-hidden="true"><?= icon('spark') ?></span><span>Ostento <strong>Academy</strong></span></a>
            <ul class="academy-bar__links">
<?php foreach ($links as $key => [$href, $label]): ?>
                <li><a href="<?= h($href) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= h($label) ?></a></li>
<?php endforeach; ?>
            </ul>
<?php if ($student): ?>
            <div class="academy-bar__account" data-academy-account data-state="signed-in">
<?php if (($student['profile']['role'] ?? '') === 'admin'): ?>
                <a class="academy-bar__admin" href="/academy/admin/"<?= $section === 'admin' ? ' aria-current="page"' : '' ?>>Admin console</a>
<?php endif; ?>
                <a class="academy-avatar" href="/academy/account.php"<?= $section === 'account' ? ' aria-current="page"' : '' ?>><span class="academy-avatar__initials" aria-hidden="true"><?= h(initials($student)) ?></span><span class="academy-avatar__name"><span class="visually-hidden">Your account: </span><?= h(first_name($student)) ?></span></a>
            </div>
<?php else: ?>
            <div class="academy-bar__account" data-academy-account data-state="unknown">
                <a class="btn btn--primary btn--sm" href="/academy/account.php">Sign in</a>
            </div>
<?php endif; ?>
        </div>
    </nav>
<?php if (!$student): ?>
    <script src="/assets/js/academy-ui.js?v=20261127-shells" defer></script>
<?php endif; ?>
    <?php
}

/** Five stars filled to the average. Read out as "Rated 4.6 out of 5". */
function stars(float $average): string
{
    $percent = max(0, min(100, $average / 5 * 100));
    return '<span class="stars" role="img" aria-label="Rated ' . h(number_format($average, 1)) . ' out of 5">'
        . '<span class="stars__fill" style="width: ' . round($percent, 1) . '%"></span></span>';
}

/** "4.6 ★★★★★ (12)", or nothing for a course without approved reviews. */
function rating_line(?array $rating, bool $long = false): string
{
    if (!$rating) {
        return '';
    }
    $count = $long ? plural($rating['count'], 'rating') : '(' . $rating['count'] . ')';
    return '<span class="rating-line"><strong>' . h(number_format($rating['average'], 1)) . '</strong>' . stars($rating['average'])
        . '<span class="rating-line__count">' . h($count) . '</span></span>';
}

/** One course in a grid. $sample says whether it has a free lesson; $rating comes from course_rating(). */
function render_course_card(array $course, bool $sample, ?array $rating = null): void
{
    $topics = topic_count($course);
    $search = strtolower($course['title'] . ' ' . $course['category'] . ' ' . $course['summary'] . ' ' . implode(' ', $course['syllabus'] ?? []));
    ?>
                    <article class="course-card reveal" data-course-card="<?= h($course['slug']) ?>" data-category="<?= h(strtolower((string) $course['category'])) ?>" data-search="<?= h($search) ?>">
                        <div class="course-card__media">
                            <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" loading="lazy" decoding="async">
<?php if ($sample): ?>
                            <span class="course-card__badge"><?= icon('play') ?> Free lesson</span>
<?php endif; ?>
                        </div>
                        <div class="course-card__body">
                            <h3><a class="course-card__link" href="<?= h(course_url($course)) ?>"><?= h($course['title']) ?></a></h3>
                            <p class="course-card__byline">Ostento Academy</p>
                            <?= rating_line($rating) ?>
                            <p class="course-card__summary"><?= h($course['summary']) ?></p>
                            <p class="course-card__facts"><?= h(implode(' · ', array_filter([$topics ? plural($topics, 'topic') : '', (string) $course['level'], 'Certificate']))) ?></p>
                            <div class="course-card__progress" data-course-progress hidden></div>
                            <div class="course-card__foot">
                                <span class="course-card__price" data-course-status><?= h(course_price($course)) ?></span>
                                <span class="course-card__tag"><?= h(ucfirst(strtolower((string) $course['category']))) ?></span>
                            </div>
                        </div>
                    </article>
    <?php
}

/**
 * The course contents list beside a lesson. $current is the lesson on screen;
 * $progress marks completed lessons. Lessons are grouped by module title.
 */
function render_course_contents(array $course, array $lessons, array $progress, ?string $current): void
{
    $state = course_progress($lessons, $progress);
    ?>
                        <nav class="panel course-contents" aria-labelledby="contents-title">
                            <div class="course-contents__head">
                                <h2 id="contents-title">Course content</h2>
                                <p><?= $state['total'] ? h($state['done'] . ' of ' . $state['total'] . ' required lessons complete') : h(plural(count($lessons), 'lesson')) ?></p>
                                <?= progress_bar($state['percent'], $course['title'] . ' progress') ?>
                            </div>
<?php
    $module = null;
    foreach ($lessons as $i => $l):
        if ($l['module_title'] !== $module):
            if ($module !== null): ?>
                            </ol>
<?php       endif;
            $module = $l['module_title']; ?>
                            <h3 class="course-contents__module"><?= h($module) ?></h3>
                            <ol class="course-contents__list">
<?php   endif;
        $done = !empty($progress[$l['id']]['completed_at']);
        $isCurrent = $l['id'] === $current; ?>
                                <li class="<?= $done ? 'is-done' : '' ?><?= $isCurrent ? ' is-current' : '' ?>">
                                    <a href="<?= h(lesson_url($course, $l)) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                                        <span class="course-contents__status"><?= $done ? icon('check') : '<span>' . ($i + 1) . '</span>' ?></span>
                                        <span class="course-contents__title"><?= h($l['title']) ?><span class="visually-hidden"><?= $done ? ' (complete)' : '' ?></span></span>
                                    </a>
                                </li>
<?php endforeach; ?>
<?php if ($module !== null): ?>
                            </ol>
<?php endif; ?>
                        </nav>
    <?php
}

/** Learn, Practise, Recall: what every lesson asks of a student. */
const LEARNING_STEPS = [
    ['book', 'Learn', 'A short, focused lesson you can read on your phone, with video where it helps.'],
    ['check', 'Practise', 'A small exercise and a checklist, so you make something with the idea straight away.'],
    ['spark', 'Recall', 'Explain it in your own words, then compare. It is how new skills stick.'],
    ['award', 'Earn it', 'Your progress saves as you go. Finish the course and your certificate is ready to print.'],
];
