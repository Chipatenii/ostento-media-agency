<?php
/* Student reviews: approve to publish them, or reject. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$error = null;
$saved = isset($_GET['saved']) ? 'Saved.' : null;

if (admin_posted($admin)) {
    try {
        $reviewId = valid_uuid(post_text('review_id'));
        $status = post_text('status');
        if (!$reviewId || !in_array($status, ['approved', 'rejected'], true)) {
            throw new InputError('Please try again.');
        }
        rpc('moderate_course_review', ['p_review_id' => $reviewId, 'p_status' => $status], $admin);
        clear_catalogue_cache();
        redirect_to('reviews.php?saved=1');
    } catch (InputError | SupabaseError $e) {
        $error = admin_error($e);
    }
}

try {
    $reviews = admin_read('course_reviews?select=id,course_id,rating,comment,reviewer_name,status,created_at&order=status.desc,created_at.desc&limit=100', $admin);
    $titles = array_column(admin_read('courses?select=id,title', $admin), 'title', 'id');
} catch (SupabaseError $e) {
    [$reviews, $titles, $error] = [[], [], admin_error($e)];
}
$pending = array_values(array_filter($reviews, fn ($r) => $r['status'] === 'pending'));
$decided = array_values(array_filter($reviews, fn ($r) => $r['status'] !== 'pending'));

admin_page_start('Reviews', 'reviews');
?>
                <h1 class="academy-title">Reviews</h1>
                <p class="muted">Students can review a course they are enrolled in. A review appears on the site only after you approve it.</p>
<?php admin_notice($saved, $error); ?>
                <h2 class="admin-section-title">Waiting for approval</h2>
<?php if (!$pending): ?>
                <p class="muted">Nothing waiting.</p>
<?php endif; ?>
<?php foreach ($pending as $review): ?>
                <article class="panel admin-review">
                    <p class="admin-sub"><?= h($titles[$review['course_id']] ?? 'Course') ?> &middot; <?= (int) $review['rating'] ?> out of 5 &middot; <?= h($review['reviewer_name']) ?></p>
                    <p><?= nl2br(h($review['comment']), false) ?></p>
                    <div class="admin-review__actions">
<?php foreach (['approved' => 'Approve', 'rejected' => 'Reject'] as $status => $label): ?>
                        <form method="post" class="admin-inline">
                            <?= csrf_field($admin) ?>
                            <input type="hidden" name="review_id" value="<?= h($review['id']) ?>">
                            <input type="hidden" name="status" value="<?= $status ?>">
                            <button class="btn <?= $status === 'approved' ? 'btn--primary' : 'btn--secondary' ?>" type="submit"><?= $label ?></button>
                        </form>
<?php endforeach; ?>
                    </div>
                </article>
<?php endforeach; ?>
<?php if ($decided): ?>
                <h2 class="admin-section-title">Recently decided</h2>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th scope="col">Course</th><th scope="col">Review</th><th scope="col">Decision</th></tr></thead>
                        <tbody>
<?php foreach ($decided as $review): ?>
                            <tr>
                                <td><?= h($titles[$review['course_id']] ?? 'Course') ?></td>
                                <td><?= h(mb_strimwidth($review['comment'], 0, 120, '…')) ?><span class="admin-sub"><?= (int) $review['rating'] ?>/5 &middot; <?= h($review['reviewer_name']) ?></span></td>
                                <td><span class="badge<?= $review['status'] === 'approved' ? ' badge--live' : '' ?>"><?= $review['status'] === 'approved' ? 'Approved' : 'Rejected' ?></span></td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
<?php endif; ?>
<?php
admin_page_end();
