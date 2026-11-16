<?php
/* Add a lesson to a course, or edit one. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$courseId = valid_uuid($_GET['course'] ?? null);
$id = valid_uuid($_GET['id'] ?? null);
if (!$courseId) {
    redirect_to('./');
}
$error = null;

try {
    $course = admin_read('courses?select=id,title&id=eq.' . $courseId, $admin)[0] ?? null;
    $existing = admin_read('lessons?select=*&course_id=eq.' . $courseId . '&order=position.asc', $admin);
} catch (SupabaseError $e) {
    [$course, $existing, $error] = [null, [], admin_error($e)];
}
if (!$course && !$error) {
    not_found_page('That course does not exist.');
}
$lesson = null;
foreach ($existing as $row) {
    if ($row['id'] === $id) {
        $lesson = $row;
    }
}
if ($id && !$lesson && !$error) {
    not_found_page('That lesson does not exist.');
}
$nextPosition = $existing ? max(array_column($existing, 'position')) + 1 : 1;
$lesson ??= ['id' => null, 'title' => '', 'module_title' => '', 'position' => $nextPosition, 'body' => '', 'outcome' => '',
    'practice' => [], 'checklist' => [], 'recall_question' => '', 'recall_answer' => '', 'tools' => '', 'is_required' => true,
    'is_published' => false];

if (admin_posted($admin)) {
    $lesson = array_merge($lesson, [
        'title' => post_text('title'), 'module_title' => post_text('module_title') ?: 'Lessons',
        'position' => max(1, (int) post_text('position')), 'body' => post_text('body'), 'outcome' => post_text('outcome'),
        'practice' => post_lines('practice'), 'checklist' => post_lines('checklist'),
        'recall_question' => post_text('recall_question'), 'recall_answer' => post_text('recall_answer'),
        'tools' => post_text('tools'), 'is_required' => post_flag('is_required'),
    ]);
    try {
        foreach (['title' => 'a title', 'body' => 'the lesson text', 'outcome' => 'what the student will be able to do',
                     'recall_question' => 'a recall question', 'recall_answer' => 'an answer to compare with'] as $field => $label) {
            if ($lesson[$field] === '') {
                throw new InputError('Add ' . $label . '.');
            }
        }
        $lessonId = $lesson['id'];
        if (!$lessonId) {
            $lessonId = rpc('create_lesson', [
                'p_course_id' => $courseId, 'p_title' => $lesson['title'], 'p_module_title' => $lesson['module_title'],
                'p_position' => $lesson['position'], 'p_body' => $lesson['body'], 'p_outcome' => $lesson['outcome'],
                'p_practice' => $lesson['practice'], 'p_checklist' => $lesson['checklist'],
                'p_recall_question' => $lesson['recall_question'], 'p_recall_answer' => $lesson['recall_answer'],
                'p_tools' => $lesson['tools'],
            ], $admin)['id'];
        }
        // Also sets "required", which create_lesson does not take.
        rpc('update_lesson', [
            'p_lesson_id' => $lessonId, 'p_title' => $lesson['title'], 'p_module_title' => $lesson['module_title'],
            'p_position' => $lesson['position'], 'p_body' => $lesson['body'], 'p_outcome' => $lesson['outcome'],
            'p_practice' => $lesson['practice'], 'p_checklist' => $lesson['checklist'],
            'p_recall_question' => $lesson['recall_question'], 'p_recall_answer' => $lesson['recall_answer'],
            'p_tools' => $lesson['tools'], 'p_is_required' => $lesson['is_required'],
        ], $admin);
        clear_catalogue_cache();
        redirect_to('lessons.php?course=' . rawurlencode($courseId) . '&saved=1');
    } catch (InputError | SupabaseError $e) {
        $error = admin_error($e);
        if (str_contains($error, 'lessons_course_id_position_key') || str_contains($error, 'duplicate key')) {
            $error = 'Another lesson in this course already has that position.';
        }
    }
}

$isNew = !$lesson['id'];
admin_page_start($isNew ? 'Add a lesson' : $lesson['title'], 'courses');
?>
                <a class="back-link" href="lessons.php?course=<?= h($courseId) ?>"><span aria-hidden="true">&larr;</span> Lessons: <?= h($course['title'] ?? '') ?></a>
                <h1 class="academy-title"><?= $isNew ? 'Add a lesson' : h($lesson['title']) ?></h1>
<?php if ($isNew): ?>
                <p class="muted">The lesson starts hidden. Publish it from the lessons list when it is ready.</p>
<?php endif; ?>
<?php admin_notice(null, $error); ?>
                <form class="admin-form" method="post">
                    <?= csrf_field($admin) ?>
                    <fieldset>
                        <legend>Lesson</legend>
                        <div class="form-grid">
                            <div class="field">
                                <label for="title">Title</label>
                                <input id="title" name="title" required minlength="2" maxlength="160" value="<?= h($lesson['title']) ?>">
                            </div>
                            <div class="field">
                                <label for="module_title">Module</label>
                                <input id="module_title" name="module_title" maxlength="120" value="<?= h($lesson['module_title']) ?>" placeholder="For example: Typography and colour">
                            </div>
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="position">Position in the course</label>
                                <input id="position" name="position" type="number" min="1" max="999" required value="<?= (int) $lesson['position'] ?>">
                            </div>
                            <div class="field">
                                <label for="outcome">By the end, the student can&hellip;</label>
                                <input id="outcome" name="outcome" required maxlength="240" value="<?= h($lesson['outcome']) ?>">
                            </div>
                        </div>
                        <div class="field">
                            <label for="body">Lesson text</label>
                            <textarea id="body" name="body" required rows="12" aria-describedby="body-note"><?= h($lesson['body']) ?></textarea>
                            <span class="form-note" id="body-note">Leave a blank line between paragraphs.</span>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Practise</legend>
                        <div class="field">
                            <label for="practice">Practice steps</label>
                            <textarea id="practice" name="practice" rows="4" aria-describedby="practice-note"><?= h(implode("\n", $lesson['practice'])) ?></textarea>
                            <span class="form-note" id="practice-note">One step per line.</span>
                        </div>
                        <div class="field">
                            <label for="checklist">Checklist</label>
                            <textarea id="checklist" name="checklist" rows="4" aria-describedby="checklist-note"><?= h(implode("\n", $lesson['checklist'])) ?></textarea>
                            <span class="form-note" id="checklist-note">One item per line. Students tick every item before they can complete the lesson.</span>
                        </div>
                        <div class="field">
                            <label for="tools">What students will need</label>
                            <input id="tools" name="tools" maxlength="240" value="<?= h($lesson['tools']) ?>" placeholder="For example: Paper and a pen, or any drawing app.">
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Recall</legend>
                        <div class="field">
                            <label for="recall_question">Question</label>
                            <input id="recall_question" name="recall_question" required maxlength="300" value="<?= h($lesson['recall_question']) ?>">
                        </div>
                        <div class="field">
                            <label for="recall_answer">An answer to compare with</label>
                            <textarea id="recall_answer" name="recall_answer" required rows="3"><?= h($lesson['recall_answer']) ?></textarea>
                        </div>
                    </fieldset>
                    <label class="admin-check"><input type="checkbox" name="is_required" value="1"<?= $lesson['is_required'] ? ' checked' : '' ?>> <span>Required for the certificate</span></label>
                    <div class="admin-form__actions">
                        <button class="btn btn--primary btn--lg" type="submit"><?= $isNew ? 'Add the lesson' : 'Save changes' ?></button>
                    </div>
                </form>
<?php if (!$isNew): ?>
                <section class="admin-form admin-video" aria-labelledby="video-title">
                    <fieldset>
                        <legend id="video-title">Lesson video</legend>
<?php if (!video_configured()): ?>
                        <p class="muted">Video hosting is not set up yet. Add the Cloudflare Stream settings to the settings file to upload videos.</p>
<?php else: ?>
                        <p class="muted"><?= !empty($lesson['video_asset_id'])
                            ? 'This lesson has a video. Uploading another replaces it once Cloudflare has prepared it.'
                            : 'Upload a video and it appears in the lesson once Cloudflare has prepared it, usually within a few minutes.' ?>
                            Students enrolled in the course can watch it; it cannot be downloaded.</p>
                        <form data-video-upload data-lesson="<?= h($lesson['id']) ?>" data-csrf="<?= h(form_token($admin)) ?>">
                            <div class="field">
                                <label for="video-file">Video file</label>
                                <input id="video-file" type="file" accept="video/*" required aria-describedby="video-note">
                                <span class="form-note" id="video-note">MP4 or MOV, under 200 MB. Keep this page open until the upload finishes.</span>
                            </div>
                            <progress class="admin-video__progress" max="100" value="0" hidden></progress>
                            <p class="form-message" role="status" aria-live="polite" data-video-status hidden></p>
                            <button class="btn btn--secondary" type="submit" data-needs-js>Upload the video</button>
                            <noscript><p class="form-note">Uploading needs JavaScript.</p></noscript>
                        </form>
<?php endif; ?>
                    </fieldset>
                </section>
<?php endif; ?>
<?php
admin_page_end(['assets/js/academy-admin.js']);
