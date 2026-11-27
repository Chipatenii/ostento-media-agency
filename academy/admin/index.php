<?php
/* Admin console home: every course, published or not, and what needs attention. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$error = null;
try {
    $courses = admin_read('courses?select=id,slug,title,category,level,is_published,enrollment_open,price_minor,currency,sort_order&order=sort_order.asc,title.asc', $admin);
    $lessons = admin_read('lessons?select=course_id,is_published,is_sample', $admin);
    $pending = admin_read('course_reviews?select=id&status=eq.pending', $admin);
} catch (SupabaseError $e) {
    [$courses, $lessons, $pending, $error] = [[], [], [], admin_error($e)];
}
$counts = [];
foreach ($lessons as $lesson) {
    $c = &$counts[$lesson['course_id']];
    $c['all'] = ($c['all'] ?? 0) + 1;
    $c['live'] = ($c['live'] ?? 0) + (!empty($lesson['is_published']) ? 1 : 0);
    $c['sample'] = ($c['sample'] ?? false) || (!empty($lesson['is_sample']) && !empty($lesson['is_published']));
    unset($c);
}

admin_page_start('Courses', 'courses');
?>
                <div class="admin-head">
                    <div>
                        <h1 class="academy-title">Courses</h1>
                        <p class="muted">Hidden courses are visible only here. Publish a course when its page is ready.</p>
                    </div>
                    <a class="btn btn--primary" href="course.php">Add a course</a>
                </div>
<?php admin_notice(null, $error); ?>
<?php if ($pending): ?>
                <p class="form-message"><a href="reviews.php"><?= count($pending) ?> student review<?= count($pending) === 1 ? '' : 's' ?> waiting for approval</a></p>
<?php endif; ?>
<?php if (!$courses && !$error): ?>
                <p class="muted">No courses yet. Add the first one.</p>
<?php elseif ($courses): ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr><th scope="col">Course</th><th scope="col">Status</th><th scope="col">Lessons</th><th scope="col">Price</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr>
                        </thead>
                        <tbody>
<?php foreach ($courses as $course): $n = $counts[$course['id']] ?? []; ?>
                            <tr>
                                <th scope="row">
                                    <a href="course.php?id=<?= h($course['id']) ?>"><?= h($course['title']) ?></a>
                                    <span class="admin-sub"><?= h($course['category']) ?> &middot; <?= h($course['level']) ?></span>
                                </th>
                                <td>
                                    <span class="badge<?= $course['is_published'] ? ' badge--live' : '' ?>"><?= $course['is_published'] ? 'Published' : 'Hidden' ?></span>
<?php if ($course['enrollment_open']): ?>
                                    <span class="badge badge--live">Enrolment open</span>
<?php endif; ?>
                                </td>
                                <td><?= (int) ($n['live'] ?? 0) ?> of <?= (int) ($n['all'] ?? 0) ?> published<?= !empty($n['sample']) ? '<span class="admin-sub">Has a free sample</span>' : '' ?></td>
                                <td><?= $course['price_minor'] === null ? 'Free' : h($course['currency'] . ' ' . minor_to_price((int) $course['price_minor'])) ?></td>
                                <td class="admin-actions">
                                    <a href="lessons.php?course=<?= h($course['id']) ?>">Lessons</a>
<?php if ($course['is_published']): ?>
                                    <a href="/academy/<?= h($course['slug']) ?>.html" target="_blank" rel="noopener">View<span class="visually-hidden"> on the site (opens in a new tab)</span> <span aria-hidden="true">&#8599;</span></a>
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
