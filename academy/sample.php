<?php
/*
 * A course's free sample lesson, served at /academy/<slug>-sample.html (see
 * the root .htaccess). Nothing the visitor ticks or types is sent anywhere.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$slug = is_string($_GET['course'] ?? null) ? $_GET['course'] : '';
try {
    $course = preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? find_course($slug) : null;
    $lesson = $course ? course_sample($slug) : null;
} catch (SupabaseError) {
    $course = null;
    $lesson = null;
}
if ($course === null || $lesson === null) {
    not_found_page('This course does not have a free sample lesson right now.');
}

header('Cache-Control: public, max-age=300');
academy_page_start([
    'section' => 'courses',
    'title' => 'Free ' . $course['title'] . ' Lesson: ' . $lesson['title'] . ' | Ostento Academy',
    'description' => 'Free sample lesson from the Ostento Academy ' . $course['title'] . ' course. ' . $lesson['outcome'] . ' No account needed.',
    'canonical' => absolute_url(sample_url($course)),
    'image' => absolute_url(cover_url($course['cover'])),
    'jsonld' => [
        '@context' => 'https://schema.org',
        '@type' => 'LearningResource',
        'name' => $lesson['title'],
        'description' => $lesson['outcome'],
        'url' => absolute_url(sample_url($course)),
        'learningResourceType' => 'Sample lesson',
        'isAccessibleForFree' => true,
        'inLanguage' => 'en',
        'isPartOf' => ['@id' => absolute_url(course_url($course)) . '#course'],
        'provider' => ['@id' => absolute_url('/#organization')],
    ],
    'noscript_css' => LESSON_NOSCRIPT_CSS,
]);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <nav class="breadcrumb" aria-label="Breadcrumb">
                    <ol>
                        <li><a href="/academy.html#courses">Courses</a></li>
                        <li><a href="<?= h(course_url($course)) ?>"><?= h($course['title']) ?></a></li>
                        <li><span aria-current="page">Free lesson</span></li>
                    </ol>
                </nav>
                <p class="lesson-banner"><?= icon('play') ?> Free sample lesson. Explore it without creating an account.</p>
                <div class="lesson-layout">
                    <article class="lesson-detail">
                        <p class="work-card__tag"><?= h($lesson['module_title']) ?></p>
                        <h1 class="academy-title"><?= h($lesson['title']) ?></h1>
                        <p class="lede"><?= h($lesson['outcome']) ?></p>
<?php
// Practice ticks on the sample stay in the browser: no form, nothing sent.
$checks = '';
if ($lesson['checklist']) {
    $checks .= '<fieldset class="lesson-checks"><legend>Check your work</legend>';
    foreach ($lesson['checklist'] as $item) {
        $checks .= '<label><input type="checkbox"><span>' . h($item) . '</span></label>';
    }
    $checks .= '</fieldset>';
}
$checks .= '<p class="form-note">This is a free sample. Your ticks are for practice and are not saved.</p>';
render_lesson_tabs($lesson, $checks);
?>
                        <nav class="lesson-pager" aria-label="Lessons">
                            <span></span>
                            <a class="lesson-pager__link lesson-pager__link--next" href="<?= h(course_url($course)) ?>"><span>Enjoyed it? <?= icon('arrow') ?></span><strong>Explore the full course</strong></a>
                        </nav>
                    </article>
<?php render_lesson_aside($lesson, function () use ($course, $lesson) { ?>
                        <nav class="panel course-contents" aria-labelledby="contents-title">
                            <div class="course-contents__head">
                                <h2 id="contents-title">Course content</h2>
                                <p><?= h($course['title']) ?></p>
                            </div>
                            <ol class="course-contents__list">
                                <li class="is-current">
                                    <a href="<?= h(sample_url($course)) ?>" aria-current="page">
                                        <span class="course-contents__status"><?= icon('play') ?></span>
                                        <span class="course-contents__title"><?= h($lesson['title']) ?> <span class="badge badge--live">Free</span></span>
                                    </a>
                                </li>
<?php foreach ($course['syllabus'] as $i => $item): ?>
                                <li class="is-locked">
                                    <span class="course-contents__row">
                                        <span class="course-contents__status"><?= icon('lock') ?></span>
                                        <span class="course-contents__title"><?= h($item) ?><span class="visually-hidden"> (open once you enrol)</span></span>
                                    </span>
                                </li>
<?php endforeach; ?>
                            </ol>
                            <a class="btn btn--primary course-contents__cta" href="<?= h(course_url($course)) ?>"><?= !empty($course['enrollment_open']) ? 'Unlock the full course' : 'See the full course' ?></a>
                        </nav>
<?php }); ?>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
