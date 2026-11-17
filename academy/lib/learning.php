<?php
/*
 * Learning: what a signed-in student can reach and how a lesson is shown.
 *
 * Every read here uses the student's own token, so row level security in
 * the database decides what comes back: lessons only for courses they can
 * access, and only their own progress, reviews and certificates. Nothing in
 * this file grants or checks access itself; the database does.
 */
declare(strict_types=1);

/** Courses the student can learn now: [course_id => access row]. */
function student_access(array $student): array
{
    $rows = db('rpc/effective_course_access', ['method' => 'POST', 'body' => (object) [], 'token' => $student['token']]);
    $access = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $access[$row['course_id']] = $row;
    }
    return $access;
}

/** Published lessons the student can see, optionally for one course, in order. */
function student_lessons(array $student, ?string $courseId = null): array
{
    $filter = $courseId ? '&course_id=eq.' . rawurlencode($courseId) : '';
    $rows = db('lessons?select=*&is_published=eq.true' . $filter . '&order=position.asc', ['token' => $student['token']]);
    return is_array($rows) ? $rows : [];
}

/** The student's progress: [lesson_id => progress row]. */
function student_progress(array $student): array
{
    $rows = db('lesson_progress?select=*', ['token' => $student['token']]);
    $progress = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $progress[$row['lesson_id']] = $row;
    }
    return $progress;
}

function student_reviews(array $student): array
{
    try {
        $rows = db('course_reviews?select=*&student_id=eq.' . rawurlencode($student['user']['id']), ['token' => $student['token']]);
    } catch (SupabaseError) {
        return [];
    }
    $reviews = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $reviews[$row['course_id']] = $row;
    }
    return $reviews;
}

function student_certificates(array $student): array
{
    $rows = db('certificates?select=*&revoked_at=is.null&order=issued_at.desc', ['token' => $student['token']]);
    return is_array($rows) ? $rows : [];
}

function lesson_url(array $course, array $lesson): string
{
    return '/academy/learn.php?course=' . rawurlencode($course['slug']) . '&lesson=' . rawurlencode($lesson['id']);
}

function lusaka_date(?string $value): string
{
    if (!$value) {
        return '';
    }
    $date = new DateTimeImmutable($value);
    return $date->setTimezone(new DateTimeZone('Africa/Lusaka'))->format('j F Y');
}

/* Lesson text is written in the admin console with blank lines between
   paragraphs, so each paragraph becomes its own <p>. Always escaped. */
function lesson_paragraphs(string $body): string
{
    $html = '';
    foreach (array_filter(array_map('trim', preg_split('/\R\s*\R/', $body))) as $paragraph) {
        $html .= '                            <p>' . nl2br(h($paragraph), false) . "</p>\n";
    }
    return $html;
}

/*
 * The Learn, Practise and Recall tabs, shared by the free sample and the
 * enrolled lesson. $practice is the markup for the checklist area, which
 * differs between the two.
 */
function render_lesson_tabs(array $lesson, string $practice): void
{
    ?>
                        <div class="proof-tabs" role="tablist" aria-label="Lesson activities">
                            <button class="proof-tab" type="button" role="tab" id="tab-learn" aria-controls="panel-learn" aria-selected="true">Learn</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-practise" aria-controls="panel-practise" aria-selected="false" tabindex="-1">Practise</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-recall" aria-controls="panel-recall" aria-selected="false" tabindex="-1">Recall</button>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-learn" role="tabpanel" aria-labelledby="tab-learn" tabindex="0">
                            <h2 class="proof-panel__title">Learn</h2>
<?= lesson_paragraphs((string) $lesson['body']) ?>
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
<?= $practice ?>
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
    <?php
}

/** $before prints first in the sidebar: the course contents, on lesson pages. */
function render_lesson_aside(array $lesson, ?callable $before = null): void
{
    ?>
                    <aside class="lesson-aside">
<?php if ($before) {
        $before();
    } ?>
                        <div class="panel lesson-tips">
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
    <?php
}

/* Without JS the tabs cannot switch, so every activity is shown in turn. */
const LESSON_NOSCRIPT_CSS = '
        .proof-panel[hidden], .lesson-answer[hidden] { display: block !important; }
        .proof-panel + .proof-panel { margin-top: var(--sp-6); }
        .proof-panel__title { display: block; }
        .proof-tabs, [data-toggle-reveal] { display: none; }';
