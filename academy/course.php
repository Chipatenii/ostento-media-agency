<?php
/*
 * One course's page, served at /academy/<slug>.html (see the root .htaccess).
 * Cached and the same for everyone: a student's own progress is filled in by
 * assets/js/academy-ui.js (the [data-enrol] panels).
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$slug = is_string($_GET['course'] ?? null) ? $_GET['course'] : '';
try {
    $course = preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? find_course($slug) : null;
    $sample = $course ? course_sample($slug) : null;
} catch (SupabaseError) {
    $course = null;
    $sample = null;
}
if ($course === null) {
    not_found_page('We could not find that course. It may have been renamed or is not open yet.');
}

$open = !empty($course['enrollment_open']);
$free = $course['price_minor'] === null;
$topics = topic_count($course);
$enrolUrl = '/academy/enroll.php?course=' . rawurlencode($course['slug']);

// The real lesson list once the course has lessons beyond its free sample;
// until then, the planned topics.
$outline = course_outline($course['slug']) ?? [];
$useOutline = (bool) array_filter($outline, fn ($l) => empty($l['is_sample']));
$modules = [];
foreach ($useOutline ? $outline : [] as $lesson) {
    $modules[$lesson['module_title']][] = $lesson;
}
$lessonCount = count($outline);
$videoCount = count(array_filter($outline, fn ($l) => !empty($l['has_video'])));

$reviews = approved_reviews()[$course['id']] ?? [];
$rating = course_rating($reviews);
$others = [];
try {
    foreach (catalogue() as $c) {
        if ($c['id'] !== $course['id']) {
            $others[] = $c;
        }
    }
} catch (SupabaseError) {
}

$description = $course['summary'] . ' ' . strtok($course['description'], '.') . '.' . ($sample ? ' Try a free sample lesson, no account needed.' : '');
header('Cache-Control: public, max-age=300');
$jsonld = [
    '@context' => 'https://schema.org',
    '@type' => 'Course',
    '@id' => absolute_url(course_url($course)) . '#course',
    'name' => $course['title'],
    'description' => $course['description'],
    'url' => absolute_url(course_url($course)),
    'image' => absolute_url(cover_url($course['cover'])),
    'educationalLevel' => $course['level'],
    'inLanguage' => 'en',
    'teaches' => $course['outcomes'],
    'provider' => ['@id' => absolute_url('/#organization')],
];
if ($rating) {
    $jsonld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $rating['average'], 'ratingCount' => $rating['count'], 'bestRating' => 5];
}
academy_page_start([
    'section' => 'courses',
    'title' => $course['title'] . ' Course | Ostento Academy, Lusaka',
    'description' => $description,
    'canonical' => absolute_url(course_url($course)),
    'image' => absolute_url(cover_url($course['cover'])),
    'jsonld' => $jsonld,
]);
?>
    <main id="main" class="standalone-main">
        <section class="section course-page">
            <div class="container course-layout">
                <header class="course-head">
                    <nav class="breadcrumb breadcrumb--dark" aria-label="Breadcrumb">
                        <ol>
                            <li><a href="/academy.html">Academy</a></li>
                            <li><a href="/academy.html#courses"><?= h(ucfirst(strtolower((string) $course['category']))) ?></a></li>
                            <li><span aria-current="page"><?= h($course['title']) ?></span></li>
                        </ol>
                    </nav>
                    <h1 class="academy-title"><?= h($course['title']) ?></h1>
                    <p class="lede"><?= h($course['summary']) ?></p>
<?php if ($rating): ?>
                    <p class="course-head__rating"><?= rating_line($rating, true) ?> <a href="#reviews-title">Read the reviews</a></p>
<?php endif; ?>
                    <p class="course-head__by">Created by <a href="#instructor-title">Ostento Academy</a></p>
                    <ul class="course-head__meta">
                        <li><?= icon('chart') ?> <?= h($course['level']) ?></li>
                        <li><?= icon('list') ?> <?= h($useOutline ? plural($lessonCount, 'lesson') : plural(max(1, $topics), 'topic')) ?></li>
                        <li><?= icon('phone') ?> Self-paced, phone-friendly</li>
                        <li><?= icon('spark') ?> English</li>
                    </ul>
                </header>

                <aside class="course-aside" aria-labelledby="enrol-title" data-enrol="<?= h($course['slug']) ?>">
                    <div class="course-aside__media">
                        <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" decoding="async">
<?php if ($sample): ?>
                        <a class="course-aside__play" href="<?= h(sample_url($course)) ?>"><span class="course-aside__playicon"><?= icon('play') ?></span> Preview a free lesson</a>
<?php endif; ?>
                    </div>
                    <div class="course-aside__body">
                        <div data-enrol-member hidden>
                            <span class="work-card__tag">You&rsquo;re enrolled</span>
                            <h2 class="course-aside__price">Your progress</h2>
                            <div data-enrol-bar></div>
                            <p data-enrol-summary></p>
                            <a class="btn btn--primary btn--lg" href="/academy/dashboard.php" data-enrol-continue>Continue learning</a>
                        </div>
                        <div data-enrol-guest>
                            <h2 class="course-aside__price" id="enrol-title"><?= h(course_price($course)) ?></h2>
<?php if ($open): ?>
                            <p><?= $free ? 'Create a free account and start learning straight away.' : 'Create a free account, then pay securely to start learning.' ?></p>
                            <a class="btn btn--primary btn--lg" href="<?= h($enrolUrl) ?>"><?= $free ? 'Enrol for free' : 'Enrol in this course' ?></a>
<?php if ($sample): ?>
                            <a class="btn btn--secondary btn--lg" href="<?= h(sample_url($course)) ?>">Try the free lesson</a>
<?php endif; ?>
<?php else: ?>
                            <p><?= $sample ? 'Try the free lesson while we prepare the full course.' : 'Ask us about this course and when it opens.' ?></p>
<?php if ($sample): ?>
                            <a class="btn btn--primary btn--lg" href="<?= h(sample_url($course)) ?>">Try the free lesson</a>
<?php endif; ?>
                            <a class="btn btn--secondary btn--lg" href="<?= h(enquiry_link('Ostento Academy: ' . $course['title'])) ?>">Ask about this course</a>
<?php endif; ?>
                        </div>
                        <h3 class="course-includes__title">This course includes</h3>
                        <ul class="course-includes">
                            <li><?= icon('list') ?> <?= $useOutline ? h(plural($lessonCount, 'short lesson')) : ($topics ? h(plural($topics, 'topic')) . ' in short lessons' : 'Short, focused lessons') ?></li>
<?php if ($videoCount): ?>
                            <li><?= icon('play') ?> <?= h(plural($videoCount, 'video lesson')) ?></li>
<?php endif; ?>
                            <li><?= icon('check') ?> Practical exercises and checklists</li>
                            <li><?= icon('chart') ?> Progress saved to your account</li>
                            <li><?= icon('phone') ?> Access on your phone or computer</li>
                            <li><?= icon('award') ?> Certificate of completion</li>
<?php if ($course['access_days']): ?>
                            <li><?= icon('clock') ?> <?= (int) $course['access_days'] ?> days of access</li>
<?php endif; ?>
                        </ul>
                        <p class="form-note" data-enrol-guest><?= $open ? 'Already enrolled? <a href="/academy/dashboard.php">Go to my learning</a>.' : ($sample ? 'No account needed for the free lesson.' : '') ?></p>
                    </div>
                </aside>

                <div class="course-detail">
<?php if ($course['outcomes']): ?>
                    <section class="learn-box" aria-labelledby="outcomes-title">
                        <h2 id="outcomes-title">What you&rsquo;ll learn</h2>
                        <ul class="outcome-grid">
<?php foreach ($course['outcomes'] as $item): ?>
                            <li><?= icon('check') ?><span><?= h($item) ?></span></li>
<?php endforeach; ?>
                        </ul>
                    </section>
<?php endif; ?>

                    <section class="course-section" aria-labelledby="path-title">
                        <h2 id="path-title">Course content</h2>
<?php if ($useOutline): ?>
                        <div class="content-summary">
                            <p><?= h(implode(' · ', array_filter([plural(count($modules), 'section'), plural($lessonCount, 'lesson'), $videoCount ? plural($videoCount, 'video') : '', $sample ? '1 free preview' : '']))) ?></p>
                            <button class="btn-text" type="button" data-expand-all hidden>Expand all sections</button>
                        </div>
                        <div class="content-sections">
<?php $n = 0; foreach ($modules as $module => $items): $n++; ?>
                            <details class="content-section"<?= $n === 1 ? ' open' : '' ?>>
                                <summary><span class="content-section__title"><?= h($module) ?></span><span class="content-section__count"><?= h(plural(count($items), 'lesson')) ?></span></summary>
                                <ol class="curriculum">
<?php foreach ($items as $item): ?>
                                    <li class="curriculum__item<?= !empty($item['is_sample']) ? ' curriculum__item--free' : '' ?>">
                                        <span class="curriculum__icon"><?= icon(!empty($item['has_video']) ? 'play' : 'book') ?></span>
                                        <span class="curriculum__text"><?= h($item['title']) ?></span>
<?php if (!empty($item['is_sample']) && $sample): ?>
                                        <a class="curriculum__action" href="<?= h(sample_url($course)) ?>">Preview<span class="visually-hidden">: <?= h($item['title']) ?></span></a>
<?php else: ?>
                                        <span class="curriculum__lock" title="Open once you enrol"><?= icon('lock') ?><span class="visually-hidden">Open once you enrol</span></span>
<?php endif; ?>
                                    </li>
<?php endforeach; ?>
                                </ol>
                            </details>
<?php endforeach; ?>
                        </div>
<?php elseif ($course['syllabus'] || $sample): ?>
                        <div class="content-summary">
                            <p><?= h(implode(' · ', array_filter([$topics ? plural($topics, 'topic') : '', $sample ? '1 free preview' : '']))) ?></p>
                        </div>
                        <ol class="curriculum curriculum--boxed">
<?php if ($sample): ?>
                            <li class="curriculum__item curriculum__item--free">
                                <span class="curriculum__icon"><?= icon('play') ?></span>
                                <span class="curriculum__text"><span class="curriculum__label">Free lesson</span><?= h($sample['title']) ?></span>
                                <a class="curriculum__action" href="<?= h(sample_url($course)) ?>">Preview<span class="visually-hidden">: <?= h($sample['title']) ?></span></a>
                            </li>
<?php endif; ?>
<?php foreach ($course['syllabus'] as $i => $item): ?>
                            <li class="curriculum__item">
                                <span class="curriculum__icon curriculum__icon--number"><?= sprintf('%02d', $i + 1) ?></span>
                                <span class="curriculum__text"><?= h($item) ?></span>
                                <span class="curriculum__lock" title="Open once you enrol"><?= icon('lock') ?><span class="visually-hidden">Open once you enrol</span></span>
                            </li>
<?php endforeach; ?>
                        </ol>
<?php if (!$open): ?>
                        <p class="form-note">This is the planned outline. Full lessons open when enrolment does.</p>
<?php endif; ?>
<?php endif; ?>
                    </section>

<?php if ($course['requirements']): ?>
                    <section class="course-section" aria-labelledby="needs-title">
                        <h2 id="needs-title">Requirements</h2>
                        <ul class="studio-service__list">
<?php foreach ($course['requirements'] as $item): ?>
                            <li><?= h($item) ?></li>
<?php endforeach; ?>
                        </ul>
                    </section>
<?php endif; ?>

                    <section class="course-section" aria-labelledby="about-title">
                        <h2 id="about-title">Description</h2>
                        <p class="course-description"><?= nl2br(h($course['description']), false) ?></p>
                    </section>

                    <section class="course-section" aria-labelledby="how-title">
                        <h2 id="how-title">How you&rsquo;ll learn</h2>
                        <ul class="how-grid">
<?php foreach (LEARNING_STEPS as [$icon, $title, $text]): ?>
                            <li><span class="how-grid__icon"><?= icon($icon) ?></span><h3><?= h($title) ?></h3><p><?= h($text) ?></p></li>
<?php endforeach; ?>
                        </ul>
                    </section>

                    <section class="course-section" aria-labelledby="instructor-title">
                        <h2 id="instructor-title">Instructor</h2>
                        <div class="instructor">
                            <img src="/assets/images/ostento-favicon-180.png" alt="" width="180" height="180" loading="lazy">
                            <div>
                                <h3>Ostento Academy</h3>
                                <p class="instructor__role">By the Ostento Media Agency team, Lusaka</p>
                                <p>Ostento designs, builds and markets for real clients every day. The Academy teaches the same practical skills in short lessons, with exercises that turn each idea into something you can show.</p>
                            </div>
                        </div>
                    </section>

<?php if ($rating): ?>
                    <section class="course-section" aria-labelledby="reviews-title">
                        <h2 id="reviews-title">Student feedback</h2>
                        <div class="feedback">
                            <div class="feedback__score">
                                <strong><?= h(number_format($rating['average'], 1)) ?></strong>
                                <?= stars($rating['average']) ?>
                                <span><?= h(plural($rating['count'], 'rating')) ?></span>
                            </div>
                            <ul class="feedback__bars">
<?php foreach ($rating['counts'] as $starsN => $n): $pct = (int) round($n / $rating['count'] * 100); ?>
                                <li><span class="feedback__bar"><span style="width: <?= $pct ?>%"></span></span><?= stars((float) $starsN) ?><span><?= $pct ?>%</span></li>
<?php endforeach; ?>
                            </ul>
                        </div>
                        <ul class="review-list">
<?php foreach (array_slice($reviews, 0, 6) as $review): ?>
                            <li>
                                <span class="review-list__avatar" aria-hidden="true"><?= h(strtoupper(substr((string) $review['reviewer_name'], 0, 1))) ?></span>
                                <div>
                                    <p class="review-list__name"><?= h($review['reviewer_name']) ?></p>
                                    <p class="review-list__meta"><?= stars((float) $review['rating']) ?> <span><?= h(lusaka_date($review['created_at'])) ?></span></p>
                                    <p><?= h($review['comment']) ?></p>
                                </div>
                            </li>
<?php endforeach; ?>
                        </ul>
                    </section>
<?php endif; ?>
                </div>
            </div>
        </section>

<?php if ($others): ?>
        <section class="section home-section home-section--tint" aria-labelledby="more-title">
            <div class="container">
                <div class="home-head">
                    <h2 class="sec-title" id="more-title">More courses from Ostento Academy</h2>
                </div>
                <div class="course-grid">
<?php
    $allReviews = approved_reviews();
    foreach ($others as $c) {
        try {
            $hasSample = (bool) course_sample($c['slug']);
        } catch (SupabaseError) {
            $hasSample = false;
        }
        render_course_card($c, $hasSample, course_rating($allReviews[$c['id']] ?? []));
    }
?>
                </div>
            </div>
        </section>
<?php endif; ?>

        <div class="course-mobilebar" data-enrol="<?= h($course['slug']) ?>">
            <div data-enrol-guest>
                <strong><?= h(course_price($course)) ?></strong>
<?php if ($open): ?>
                <a class="btn btn--primary" href="<?= h($enrolUrl) ?>"><?= $free ? 'Enrol for free' : 'Enrol now' ?></a>
<?php elseif ($sample): ?>
                <a class="btn btn--primary" href="<?= h(sample_url($course)) ?>">Try the free lesson</a>
<?php else: ?>
                <a class="btn btn--primary" href="<?= h(enquiry_link('Ostento Academy: ' . $course['title'])) ?>">Ask about it</a>
<?php endif; ?>
            </div>
            <div data-enrol-member hidden>
                <span data-enrol-summary></span>
                <a class="btn btn--primary" href="/academy/dashboard.php" data-enrol-continue>Continue learning</a>
            </div>
        </div>
    </main>
<?php
academy_page_end();
