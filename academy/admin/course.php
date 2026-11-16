<?php
/* Create a course, or edit every detail of one: text, cover, status and price. */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$id = valid_uuid($_GET['id'] ?? null);
$error = is_string($_GET['created_error'] ?? null)
    ? 'The course was added, but its status and price were not saved: ' . $_GET['created_error'] : null;
$saved = isset($_GET['saved']) ? 'Saved. Changes appear on the Academy pages straight away.' : null;

$blank = ['id' => null, 'slug' => '', 'title' => '', 'category' => '', 'level' => 'Foundation', 'summary' => '',
    'description' => '', 'cover' => '', 'outcomes' => [], 'requirements' => [], 'syllabus' => [], 'sort_order' => 0,
    'is_published' => false, 'enrollment_open' => false, 'price_minor' => null, 'currency' => 'ZMW', 'access_days' => null];
$course = $blank;
if ($id) {
    try {
        $rows = admin_read('courses?select=*&id=eq.' . $id, $admin);
    } catch (SupabaseError $e) {
        $rows = [];
        $error = admin_error($e);
    }
    if (!$rows && !$error) {
        not_found_page('That course does not exist.');
    }
    $course = $rows[0] ?? $blank;
}

if (admin_posted($admin)) {
    $course = array_merge($course, [
        'slug' => strtolower(post_text('slug')), 'title' => post_text('title'), 'category' => post_text('category'),
        'level' => post_text('level'), 'summary' => post_text('summary'), 'description' => post_text('description'),
        'outcomes' => post_lines('outcomes'), 'requirements' => post_lines('requirements'), 'syllabus' => post_lines('syllabus'),
        'sort_order' => (int) post_text('sort_order'), 'is_published' => post_flag('is_published'),
        'enrollment_open' => post_flag('enrollment_open'),
        'access_days' => post_text('access_days') === '' ? null : (int) post_text('access_days'),
    ]);
    $uploaded = null;
    try {
        $course['price_minor'] = price_to_minor(post_text('price'));
        if ($course['access_days'] !== null && ($course['access_days'] < 1 || $course['access_days'] > 3650)) {
            throw new InputError('The access period must be between 1 and 3650 days, or empty for access that does not expire.');
        }
        $uploaded = store_cover_upload('cover_file', $course['slug']);
        $previousCover = $course['cover'];
        if ($uploaded) {
            $course['cover'] = $uploaded;
        }
        $result = rpc('save_course', [
            'p_id' => $id, 'p_slug' => $course['slug'], 'p_title' => $course['title'], 'p_category' => $course['category'],
            'p_level' => $course['level'], 'p_summary' => $course['summary'], 'p_description' => $course['description'],
            'p_cover' => $course['cover'], 'p_outcomes' => $course['outcomes'], 'p_requirements' => $course['requirements'],
            'p_syllabus' => $course['syllabus'], 'p_sort_order' => $course['sort_order'],
        ], $admin);
        $uploaded = null; // kept: the course now uses it
        if ($previousCover !== $course['cover']) {
            remove_cover_upload($previousCover);
        }
        $id = $result['id'];
        rpc('upsert_course', [
            'p_id' => $id, 'p_title' => $course['title'], 'p_summary' => $course['summary'],
            'p_price_minor' => $course['price_minor'], 'p_is_published' => $course['is_published'],
            'p_enrollment_open' => $course['enrollment_open'],
        ], $admin);
        rpc('set_course_access_days', ['p_id' => $id, 'p_days' => $course['access_days']], $admin);
        clear_catalogue_cache();
        redirect_to('course.php?id=' . rawurlencode($id) . '&saved=1');
    } catch (InputError | SupabaseError $e) {
        remove_cover_upload($uploaded);
        $error = admin_error($e);
        if ($id && !$course['id']) {
            // The course was created but its status or price could not be set:
            // open it for editing and say what went wrong.
            redirect_to('course.php?id=' . rawurlencode($id) . '&created_error=' . rawurlencode($error));
        }
    }
}

$isNew = !$course['id'];
admin_page_start($isNew ? 'Add a course' : $course['title'], 'courses');
?>
                <a class="back-link" href="./"><span aria-hidden="true">&larr;</span> All courses</a>
                <div class="admin-head">
                    <h1 class="academy-title"><?= $isNew ? 'Add a course' : h($course['title']) ?></h1>
<?php if (!$isNew): ?>
                    <a class="btn btn--secondary" href="lessons.php?course=<?= h($course['id']) ?>">Lessons</a>
<?php endif; ?>
                </div>
<?php admin_notice($saved, $error); ?>
                <form class="admin-form" method="post" enctype="multipart/form-data">
                    <?= csrf_field($admin) ?>
                    <fieldset>
                        <legend>Course page</legend>
                        <div class="form-grid">
                            <div class="field">
                                <label for="title">Title</label>
                                <input id="title" name="title" required minlength="2" maxlength="120" value="<?= h($course['title']) ?>">
                            </div>
                            <div class="field">
                                <label for="slug">Web address</label>
                                <input id="slug" name="slug" required maxlength="60" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= h($course['slug']) ?>" aria-describedby="slug-note">
                                <span class="form-note" id="slug-note">ostentomedia-agency.com/academy/<strong>this-part</strong>.html. Lowercase letters, numbers and hyphens.<?= $isNew ? '' : ' Changing it breaks links people have saved.' ?></span>
                            </div>
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="category">Category</label>
                                <input id="category" name="category" required minlength="2" maxlength="40" value="<?= h($course['category']) ?>" placeholder="Design, Build, Grow">
                            </div>
                            <div class="field">
                                <label for="level">Level</label>
                                <input id="level" name="level" maxlength="40" value="<?= h($course['level']) ?>" placeholder="Foundation">
                            </div>
                        </div>
                        <div class="field">
                            <label for="summary">Summary</label>
                            <input id="summary" name="summary" required minlength="10" maxlength="200" value="<?= h($course['summary']) ?>" aria-describedby="summary-note">
                            <span class="form-note" id="summary-note">One sentence, shown on the course card.</span>
                        </div>
                        <div class="field">
                            <label for="description">Description</label>
                            <textarea id="description" name="description" required minlength="20" maxlength="2000" rows="4"><?= h($course['description']) ?></textarea>
                        </div>
                        <div class="field">
                            <label for="outcomes">What students will work towards</label>
                            <textarea id="outcomes" name="outcomes" rows="4" aria-describedby="lines-note"><?= h(implode("\n", $course['outcomes'])) ?></textarea>
                        </div>
                        <div class="field">
                            <label for="syllabus">Course outline</label>
                            <textarea id="syllabus" name="syllabus" rows="5"><?= h(implode("\n", $course['syllabus'])) ?></textarea>
                        </div>
                        <div class="field">
                            <label for="requirements">What students will need</label>
                            <textarea id="requirements" name="requirements" rows="3"><?= h(implode("\n", $course['requirements'])) ?></textarea>
                            <span class="form-note" id="lines-note">In these three boxes, put each item on its own line.</span>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Cover image</legend>
<?php if ($course['cover']): ?>
                        <img class="admin-cover" src="<?= h(cover_url($course['cover'])) ?>" alt="Current cover" width="320" height="213">
<?php endif; ?>
                        <div class="field">
                            <label for="cover_file"><?= $course['cover'] ? 'Replace the cover' : 'Cover image' ?></label>
                            <input id="cover_file" name="cover_file" type="file" accept="image/jpeg,image/png,image/webp"<?= $course['cover'] ? '' : ' required' ?>>
                            <span class="form-note">JPEG, PNG or WebP, at least 1200 by 800 pixels, under 5 MB. A 3:2 landscape image fits best.</span>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend>Status and price</legend>
                        <label class="admin-check"><input type="checkbox" name="is_published" value="1"<?= $course['is_published'] ? ' checked' : '' ?>> <span>Published: shown on the Academy pages</span></label>
                        <label class="admin-check"><input type="checkbox" name="enrollment_open" value="1"<?= $course['enrollment_open'] ? ' checked' : '' ?>> <span>Enrolment open: students can join (the course must be published)</span></label>
                        <div class="form-grid">
                            <div class="field">
                                <label for="price">Price in kwacha (ZMW)</label>
                                <input id="price" name="price" inputmode="decimal" value="<?= h(minor_to_price($course['price_minor'] === null ? null : (int) $course['price_minor'])) ?>" placeholder="Leave blank for free">
                            </div>
                            <div class="field">
                                <label for="access_days">Access period in days</label>
                                <input id="access_days" name="access_days" type="number" min="1" max="3650" value="<?= $course['access_days'] === null ? '' : (int) $course['access_days'] ?>" placeholder="Leave blank: access does not expire" aria-describedby="access-note">
                                <span class="form-note" id="access-note">How long a student keeps the course after enrolling or paying.</span>
                            </div>
                        </div>
                        <div class="form-grid">
                            <div class="field">
                                <label for="sort_order">Order on the Academy page</label>
                                <input id="sort_order" name="sort_order" type="number" min="0" max="999" value="<?= (int) $course['sort_order'] ?>">
                                <span class="form-note">Lower numbers come first.</span>
                            </div>
                        </div>
                    </fieldset>
                    <div class="admin-form__actions">
                        <button class="btn btn--primary btn--lg" type="submit"><?= $isNew ? 'Add the course' : 'Save changes' ?></button>
<?php if (!$isNew && $course['is_published']): ?>
                        <a class="studio-text-link" href="/academy/<?= h($course['slug']) ?>.html">View the course page <span aria-hidden="true">&rarr;</span></a>
<?php endif; ?>
                    </div>
                </form>
<?php
admin_page_end();
