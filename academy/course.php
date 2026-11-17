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
$description = $course['summary'] . ' ' . strtok($course['description'], '.') . '.' . ($sample ? ' Try a free sample lesson, no account needed.' : '');
header('Cache-Control: public, max-age=300');
academy_page_start([
    'section' => 'courses',
    'title' => $course['title'] . ' Course | Ostento Academy, Lusaka',
    'description' => $description,
    'canonical' => absolute_url(course_url($course)),
    'image' => absolute_url(cover_url($course['cover'])),
    'jsonld' => [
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
    ],
]);
?>
    <main id="main" class="standalone-main">
        <section class="course-hero">
            <div class="container course-hero__grid">
                <div>
                    <nav class="breadcrumb" aria-label="Breadcrumb">
                        <ol>
                            <li><a href="/academy.html">Academy</a></li>
                            <li><a href="/academy.html#courses">Courses</a></li>
                            <li><span aria-current="page"><?= h($course['title']) ?></span></li>
                        </ol>
                    </nav>
                    <p class="work-card__tag"><?= course_label($course) ?></p>
                    <h1 class="academy-title"><?= h($course['title']) ?></h1>
                    <p class="lede"><?= h($course['summary']) ?></p>
                    <ul class="course-meta course-meta--hero">
                        <li><?= icon('chart') ?> <?= h($course['level']) ?></li>
<?php if ($topics): ?>
                        <li><?= icon('list') ?> <?= h(plural($topics, 'topic')) ?></li>
<?php endif; ?>
                        <li><?= icon('phone') ?> Self-paced, phone-friendly</li>
                        <li><?= icon('award') ?> Certificate</li>
<?php if ($course['access_days']): ?>
                        <li><?= icon('clock') ?> <?= (int) $course['access_days'] ?> days of access</li>
<?php endif; ?>
                    </ul>
                </div>
            </div>
        </section>

        <section class="section academy-page course-page">
            <div class="container">
                <div class="course-layout">
                    <article class="course-detail">
                        <section class="course-section course-section--first" aria-labelledby="about-title">
                            <h2 id="about-title">About this course</h2>
                            <p class="course-description"><?= nl2br(h($course['description']), false) ?></p>
                        </section>
<?php if ($course['outcomes']): ?>
                        <section class="course-section reveal" aria-labelledby="outcomes-title">
                            <h2 id="outcomes-title">What you&rsquo;ll learn</h2>
                            <ul class="outcome-grid">
<?php foreach ($course['outcomes'] as $item): ?>
                                <li><?= icon('check') ?><span><?= h($item) ?></span></li>
<?php endforeach; ?>
                            </ul>
                        </section>
<?php endif; ?>
<?php if ($course['syllabus'] || $sample): ?>
                        <section class="course-section reveal" aria-labelledby="path-title">
                            <div class="course-section__head">
                                <h2 id="path-title">Course content</h2>
                                <p class="muted"><?= h(implode(' · ', array_filter([$topics ? plural($topics, 'topic') : '', $sample ? '1 free lesson' : '']))) ?></p>
                            </div>
                            <ol class="curriculum">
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
                        </section>
<?php endif; ?>
                        <section class="course-section reveal" aria-labelledby="how-title">
                            <h2 id="how-title">How you&rsquo;ll learn</h2>
                            <ul class="how-grid">
<?php foreach (LEARNING_STEPS as [$icon, $title, $text]): ?>
                                <li><span class="how-grid__icon"><?= icon($icon) ?></span><h3><?= h($title) ?></h3><p><?= h($text) ?></p></li>
<?php endforeach; ?>
                            </ul>
                        </section>
<?php if ($course['requirements']): ?>
                        <section class="course-section reveal" aria-labelledby="needs-title">
                            <h2 id="needs-title">What you&rsquo;ll need</h2>
                            <ul class="studio-service__list">
<?php foreach ($course['requirements'] as $item): ?>
                                <li><?= h($item) ?></li>
<?php endforeach; ?>
                            </ul>
                        </section>
<?php endif; ?>
                    </article>

                    <aside class="course-aside" aria-labelledby="enrol-title" data-enrol="<?= h($course['slug']) ?>">
                        <div class="course-aside__media">
                            <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" decoding="async">
<?php if ($sample): ?>
                            <a class="course-aside__play" href="<?= h(sample_url($course)) ?>"><?= icon('play') ?> Preview a free lesson</a>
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
                            <ul class="course-includes">
                                <li><?= icon('list') ?> <?= $topics ? h(plural($topics, 'topic')) . ' in short lessons' : 'Short, focused lessons' ?></li>
                                <li><?= icon('check') ?> Practical exercises and checklists</li>
                                <li><?= icon('chart') ?> Progress saved to your account</li>
                                <li><?= icon('award') ?> Certificate when you finish</li>
<?php if ($course['access_days']): ?>
                                <li><?= icon('clock') ?> <?= (int) $course['access_days'] ?> days of access</li>
<?php endif; ?>
                            </ul>
                            <p class="form-note" data-enrol-guest><?= $open ? 'Already enrolled? <a href="/academy/dashboard.php">Go to my learning</a>.' : ($sample ? 'No account needed for the free lesson.' : '') ?></p>
                        </div>
                    </aside>
                </div>
            </div>
        </section>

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
