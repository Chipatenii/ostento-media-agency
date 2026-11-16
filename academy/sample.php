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

/* Lesson text is written in the admin console with blank lines between
   paragraphs, so each paragraph becomes its own <p>. */
$paragraphs = array_filter(array_map('trim', preg_split('/\R\s*\R/', (string) $lesson['body'])));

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
    // Without JS the tabs cannot switch, so every activity is shown in turn.
    'noscript_css' => '
        .proof-panel[hidden], .lesson-answer[hidden] { display: block !important; }
        .proof-panel + .proof-panel { margin-top: var(--sp-6); }
        .proof-panel__title { display: block; }
        .proof-tabs, [data-toggle-reveal] { display: none; }',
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
                        <div class="proof-tabs" role="tablist" aria-label="Lesson activities">
                            <button class="proof-tab" type="button" role="tab" id="tab-learn" aria-controls="panel-learn" aria-selected="true">Learn</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-practise" aria-controls="panel-practise" aria-selected="false" tabindex="-1">Practise</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-recall" aria-controls="panel-recall" aria-selected="false" tabindex="-1">Recall</button>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-learn" role="tabpanel" aria-labelledby="tab-learn" tabindex="0">
                            <h2 class="proof-panel__title">Learn</h2>
<?php foreach ($paragraphs as $paragraph): ?>
                            <p><?= nl2br(h($paragraph), false) ?></p>
<?php endforeach; ?>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-practise" role="tabpanel" aria-labelledby="tab-practise" tabindex="0" hidden>
                            <h2>Put the idea to work.</h2>
<?php if ($lesson['practice']): ?>
                            <ol class="lesson-practice">
<?php foreach ($lesson['practice'] as $item): ?>
                                <li><?= h($item) ?></li>
<?php endforeach; ?>
                            </ol>
<?php endif; ?>
<?php if ($lesson['checklist']): ?>
                            <fieldset class="lesson-checks">
                                <legend>Check your work</legend>
<?php foreach ($lesson['checklist'] as $item): ?>
                                <label><input type="checkbox"><span><?= h($item) ?></span></label>
<?php endforeach; ?>
                            </fieldset>
<?php endif; ?>
                            <p class="form-note">This is a free sample. Your ticks are for practice and are not saved.</p>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-recall" role="tabpanel" aria-labelledby="tab-recall" tabindex="0" hidden>
                            <h2><?= h($lesson['recall_question']) ?></h2>
                            <p class="muted">Try answering without looking at the lesson. Your answer stays on this page and is not sent anywhere.</p>
                            <div class="field">
                                <label for="recall">Your answer</label>
                                <textarea id="recall" placeholder="Explain the idea in your own words"></textarea>
                            </div>
                            <button class="btn btn--secondary" type="button" aria-expanded="false" aria-controls="recall-answer" data-toggle-reveal="Hide the explanation">Compare with an explanation</button>
                            <div class="lesson-answer" id="recall-answer" hidden>
                                <p><?= h($lesson['recall_answer']) ?></p>
                            </div>
                        </div>
                        <p class="lesson-next"><a class="arrow-link" href="<?= h(course_url($course)) ?>">Explore the full course <span aria-hidden="true">&rarr;</span></a></p>
                    </article>
                    <aside class="lesson-aside">
                        <div class="panel">
                            <h2>Give this idea a little space.</h2>
                            <ol>
                                <li>Read once with your attention on the main idea.</li>
                                <li>Try the exercise before looking for more examples.</li>
                                <li>Use Recall to explain it in your own words.</li>
                                <li>Tomorrow, revisit your work and improve one thing.</li>
                            </ol>
                        </div>
<?php if (trim((string) $lesson['tools']) !== ''): ?>
                        <div class="panel">
                            <h2>What you&rsquo;ll need</h2>
                            <p><?= h($lesson['tools']) ?></p>
                        </div>
<?php endif; ?>
                    </aside>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
