<?php
/* Find a student and give or remove access to a course. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$error = null;
$saved = match ($_GET['saved'] ?? '') {
    'granted' => 'Access given. The student sees the course under My learning.',
    'revoked' => 'Access removed. The student keeps their progress and any certificate.',
    default => null,
};

if (admin_posted($admin)) {
    try {
        $userId = valid_uuid(post_text('user_id'));
        $courseId = valid_uuid(post_text('course_id'));
        if (!$userId || !$courseId) {
            throw new InputError('Choose a student and a course.');
        }
        if (post_text('action') === 'revoke') {
            rpc('revoke_enrollment', ['p_user_id' => $userId, 'p_course_id' => $courseId], $admin);
            $done = 'revoked';
        } else {
            $until = post_text('expires_at');
            if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
                throw new InputError('Choose an end date, or leave it empty for access that does not expire.');
            }
            // Access ends at the end of the chosen day in Lusaka.
            $expires = $until === '' ? null : (new DateTimeImmutable($until . ' 23:59:59', new DateTimeZone('Africa/Lusaka')))->format(DATE_ATOM);
            rpc('grant_enrollment', ['p_user_id' => $userId, 'p_course_id' => $courseId, 'p_expires_at' => $expires], $admin);
            $done = 'granted';
        }
        redirect_to('students.php?q=' . rawurlencode(post_text('q')) . '&saved=' . $done);
    } catch (InputError | SupabaseError $e) {
        $error = admin_error($e);
    }
}

$students = [];
try {
    $titles = array_column(admin_read('courses?select=id,title&order=sort_order.asc,title.asc', $admin), 'title', 'id');
    if (mb_strlen($query) >= 3) {
        $students = rpc('find_students', ['p_query' => $query], $admin) ?: [];
    }
} catch (SupabaseError $e) {
    $titles = $titles ?? [];
    $error = admin_error($e);
}

admin_page_start('Students', 'students');
?>
                <h1 class="academy-title">Students</h1>
                <p class="muted">Find a student by email address, student number or name to give them access to a course without payment, or to remove access.</p>
<?php admin_notice($saved, $error); ?>
                <form class="admin-search" method="get">
                    <div class="field">
                        <label for="q">Email, student number or name</label>
                        <input id="q" name="q" type="search" minlength="3" required value="<?= h($query) ?>">
                    </div>
                    <button class="btn btn--primary" type="submit">Find</button>
                </form>
<?php if ($query !== '' && !$students && !$error): ?>
                <p class="muted">No student matches &ldquo;<?= h($query) ?>&rdquo;. Students appear here once they have verified their email.</p>
<?php endif; ?>
<?php foreach ($students as $s): ?>
                <article class="panel admin-student">
                    <h2><?= h($s['full_name']) ?><?= $s['role'] === 'admin' ? ' <span class="badge">Admin</span>' : '' ?></h2>
                    <p class="admin-sub"><?= h($s['email']) ?> &middot; <?= h($s['student_number']) ?> &middot; joined <?= h(lusaka_date($s['created_at'])) ?></p>
<?php if ($s['enrollments']): ?>
                    <ul class="admin-access">
<?php foreach ($s['enrollments'] as $e): ?>
                        <li>
                            <span><?= h($titles[$e['course_id']] ?? 'Course') ?></span>
                            <span class="badge<?= $e['status'] === 'active' ? ' badge--live' : '' ?>"><?= $e['status'] === 'active' ? ($e['source'] === 'payment' ? 'Paid' : 'Given') : 'Removed' ?></span>
                            <?= $e['expires_at'] ? '<span class="admin-sub">until ' . h(lusaka_date($e['expires_at'])) . '</span>' : '' ?>
<?php if ($e['status'] === 'active'): ?>
                            <form method="post" class="admin-inline">
                                <?= csrf_field($admin) ?>
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="q" value="<?= h($query) ?>">
                                <input type="hidden" name="user_id" value="<?= h($s['id']) ?>">
                                <input type="hidden" name="course_id" value="<?= h($e['course_id']) ?>">
                                <button class="btn-text" type="submit">Remove access</button>
                            </form>
<?php endif; ?>
                        </li>
<?php endforeach; ?>
                    </ul>
<?php else: ?>
                    <p class="muted">No course access yet.</p>
<?php endif; ?>
                    <form method="post" class="admin-grant">
                        <?= csrf_field($admin) ?>
                        <input type="hidden" name="action" value="grant">
                        <input type="hidden" name="q" value="<?= h($query) ?>">
                        <input type="hidden" name="user_id" value="<?= h($s['id']) ?>">
                        <div class="field">
                            <label for="course-<?= h($s['id']) ?>">Give access to</label>
                            <select id="course-<?= h($s['id']) ?>" name="course_id" required>
                                <option value="">Choose a course</option>
<?php foreach ($titles as $courseId => $title): ?>
                                <option value="<?= h($courseId) ?>"><?= h($title) ?></option>
<?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="until-<?= h($s['id']) ?>">Until (optional)</label>
                            <input id="until-<?= h($s['id']) ?>" name="expires_at" type="date">
                        </div>
                        <button class="btn btn--secondary" type="submit">Give access</button>
                    </form>
                </article>
<?php endforeach; ?>
<?php
admin_page_end();
