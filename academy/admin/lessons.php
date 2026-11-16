<?php
/* A course's lessons: order, publish or hide, and choose the free sample. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$courseId = valid_uuid($_GET['course'] ?? null);
if (!$courseId) {
    redirect_to('./');
}
$error = null;
$saved = isset($_GET['saved']) ? 'Saved.' : null;

if (admin_posted($admin)) {
    try {
        $action = post_text('action');
        $lessonId = valid_uuid(post_text('lesson_id'));
        if ($action === 'publish' && $lessonId) {
            rpc('publish_lesson', ['p_lesson_id' => $lessonId, 'p_is_published' => post_flag('value')], $admin);
        } elseif ($action === 'sample') {
            rpc('set_sample_lesson', ['p_course_id' => $courseId, 'p_lesson_id' => $lessonId], $admin);
        } else {
            throw new InputError('Please try again.');
        }
        clear_catalogue_cache();
        redirect_to('lessons.php?course=' . rawurlencode($courseId) . '&saved=1');
    } catch (InputError | SupabaseError $e) {
        $error = admin_error($e);
    }
}

try {
    $course = admin_read('courses?select=id,slug,title,is_published&id=eq.' . $courseId, $admin)[0] ?? null;
    $lessons = admin_read('lessons?select=id,title,module_title,position,is_published,is_sample,is_required&course_id=eq.'
        . $courseId . '&order=position.asc', $admin);
} catch (SupabaseError $e) {
    [$course, $lessons, $error] = [null, [], admin_error($e)];
}
if (!$course && !$error) {
    not_found_page('That course does not exist.');
}

admin_page_start('Lessons: ' . ($course['title'] ?? 'Course'), 'courses');
?>
                <a class="back-link" href="course.php?id=<?= h($courseId) ?>"><span aria-hidden="true">&larr;</span> <?= h($course['title'] ?? 'Course') ?></a>
                <div class="admin-head">
                    <div>
                        <h1 class="academy-title">Lessons</h1>
                        <p class="muted">New lessons start hidden. Students see a lesson once it is published and they are enrolled; the free sample is open to everyone.</p>
                    </div>
                    <a class="btn btn--primary" href="lesson.php?course=<?= h($courseId) ?>">Add a lesson</a>
                </div>
<?php admin_notice($saved, $error); ?>
<?php if (!$lessons): ?>
                <p class="muted">No lessons yet.</p>
<?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr><th scope="col">#</th><th scope="col">Lesson</th><th scope="col">Status</th><th scope="col">Free sample</th></tr>
                        </thead>
                        <tbody>
<?php foreach ($lessons as $lesson): ?>
                            <tr>
                                <td><?= (int) $lesson['position'] ?></td>
                                <th scope="row">
                                    <a href="lesson.php?course=<?= h($courseId) ?>&amp;id=<?= h($lesson['id']) ?>"><?= h($lesson['title']) ?></a>
                                    <span class="admin-sub"><?= h($lesson['module_title']) ?><?= $lesson['is_required'] ? '' : ' &middot; optional' ?></span>
                                </th>
                                <td>
                                    <form method="post" class="admin-inline">
                                        <?= csrf_field($admin) ?>
                                        <input type="hidden" name="action" value="publish">
                                        <input type="hidden" name="lesson_id" value="<?= h($lesson['id']) ?>">
                                        <input type="hidden" name="value" value="<?= $lesson['is_published'] ? '0' : '1' ?>">
                                        <span class="badge<?= $lesson['is_published'] ? ' badge--live' : '' ?>"><?= $lesson['is_published'] ? 'Published' : 'Hidden' ?></span>
                                        <button class="btn-text" type="submit"><?= $lesson['is_published'] ? 'Hide' : 'Publish' ?></button>
                                    </form>
                                </td>
                                <td>
<?php if ($lesson['is_sample']): ?>
                                    <form method="post" class="admin-inline">
                                        <?= csrf_field($admin) ?>
                                        <input type="hidden" name="action" value="sample">
                                        <input type="hidden" name="lesson_id" value="">
                                        <span class="badge badge--live">Free sample</span>
                                        <button class="btn-text" type="submit">Remove</button>
                                    </form>
<?php else: ?>
                                    <form method="post" class="admin-inline">
                                        <?= csrf_field($admin) ?>
                                        <input type="hidden" name="action" value="sample">
                                        <input type="hidden" name="lesson_id" value="<?= h($lesson['id']) ?>">
                                        <button class="btn-text" type="submit">Make this the sample</button>
                                    </form>
<?php endif; ?>
                                </td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
<?php endif; ?>
<?php
admin_page_end();
