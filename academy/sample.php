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
                <a class="back-link" href="<?= h(course_url($course)) ?>"><span aria-hidden="true">&larr;</span> <?= h($course['title']) ?></a>
                <p class="lesson-banner">Free sample lesson. Explore it without creating an account.</p>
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
                        <p class="lesson-next"><a class="arrow-link" href="<?= h(course_url($course)) ?>">Explore the full course <span aria-hidden="true">&rarr;</span></a></p>
                    </article>
<?php render_lesson_aside($lesson); ?>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
