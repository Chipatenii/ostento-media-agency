<?php
/*
 * One course's outline, served at /academy/<slug>.html (see the root .htaccess).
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

$description = $course['summary'] . ' ' . strtok($course['description'], '.') . '.' . ($sample ? ' Try a free sample lesson, no account needed.' : '');
header('Cache-Control: public, max-age=300');
academy_page_start([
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
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="/academy.html#courses"><span aria-hidden="true">&larr;</span> All courses</a>
                <div class="course-layout">
                    <article class="course-detail">
                        <p class="work-card__tag"><?= course_label($course) ?></p>
                        <h1 class="academy-title"><?= h($course['title']) ?></h1>
                        <p class="lede"><?= h($course['description']) ?></p>
                        <ul class="course-features">
                            <li>Phone-friendly lessons</li>
                            <li>Practical exercises</li>
                            <li>Completion certificate</li>
                        </ul>
<?php if ($course['outcomes']): ?>
                        <section class="course-section reveal" aria-labelledby="outcomes-title">
                            <h2 id="outcomes-title">What you&rsquo;ll work towards</h2>
                            <ul class="studio-service__list">
<?php foreach ($course['outcomes'] as $item): ?>
                                <li><?= h($item) ?></li>
<?php endforeach; ?>
                            </ul>
                        </section>
<?php endif; ?>
<?php if ($course['syllabus']): ?>
                        <section class="course-section reveal" aria-labelledby="path-title">
                            <h2 id="path-title">Your learning path</h2>
                            <p class="muted">The planned course outline.<?= empty($course['enrollment_open']) ? ' Full lessons will be available when enrolment opens.' : '' ?></p>
                            <ol class="course-syllabus">
<?php foreach ($course['syllabus'] as $i => $item): ?>
                                <li><span aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></span><?= h($item) ?></li>
<?php endforeach; ?>
                            </ol>
                        </section>
<?php endif; ?>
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
                    <aside class="course-aside" aria-labelledby="enrol-title">
                        <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" decoding="async">
                        <div class="course-aside__body">
                            <span class="work-card__tag">Your next step</span>
                            <h2 id="enrol-title"><?= h(course_price($course)) ?></h2>
<?php if (!empty($course['enrollment_open'])): ?>
                            <p><?= $course['price_minor'] === null ? 'Create a free account and start learning straight away.' : 'Create a free account, then pay securely to start learning.' ?><?= $course['access_days'] ? ' Access lasts ' . (int) $course['access_days'] . ' days.' : '' ?></p>
                            <a class="btn btn--primary btn--lg" href="<?= h('/academy/enroll.php?course=' . rawurlencode($course['slug'])) ?>"><?= $course['price_minor'] === null ? 'Enrol at no cost' : 'Enrol in this course' ?></a>
<?php if ($sample): ?>
                            <a class="btn btn--secondary btn--lg" href="<?= h(sample_url($course)) ?>">Try the free sample</a>
<?php endif; ?>
                            <p class="form-note">Already enrolled? <a href="/academy/dashboard.php">Go to my learning</a>.</p>
<?php else: ?>
                            <p><?= $sample ? 'Look around and try the free sample while we prepare the full course.' : 'Ask us about this course and when it opens.' ?></p>
<?php if ($sample): ?>
                            <a class="btn btn--primary btn--lg" href="<?= h(sample_url($course)) ?>">Try the free sample</a>
<?php endif; ?>
                            <a class="btn btn--secondary btn--lg" href="<?= h(enquiry_link('Ostento Academy: ' . $course['title'])) ?>">Ask about this course</a>
<?php if ($sample): ?>
                            <p class="form-note">No account needed for the sample.</p>
<?php endif; ?>
<?php endif; ?>
                        </div>
                    </aside>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
