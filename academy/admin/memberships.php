<?php
/*
 * Membership plans: name, description, included courses, grace period and
 * price. Prices are append-only in the database: a new price replaces the
 * old one for new members, and existing memberships keep the price they
 * joined at.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

$admin = require_admin();
$editId = valid_uuid($_GET['id'] ?? null);
$error = null;
$saved = isset($_GET['saved']) ? 'Saved.' : null;

try {
    $plans = admin_read('subscription_plans?select=*&order=sort_order.asc,name.asc', $admin);
    $prices = admin_read('plan_prices?select=*&order=created_at.desc', $admin);
    $mappings = admin_read('subscription_plan_courses?select=*', $admin);
    $courses = admin_read('courses?select=id,title&order=sort_order.asc,title.asc', $admin);
} catch (SupabaseError $e) {
    [$plans, $prices, $mappings, $courses, $error] = [[], [], [], [], admin_error($e)];
}
$plan = null;
foreach ($plans as $p) {
    if ($p['id'] === $editId) {
        $plan = $p;
    }
}
$plan ??= ['id' => null, 'slug' => '', 'name' => '', 'description' => '', 'features' => [], 'is_active' => false, 'grace_days' => 3];
$planCourses = array_column(array_filter($mappings, fn ($m) => $m['plan_id'] === $plan['id']), 'course_id');

if (admin_posted($admin)) {
    $plan = array_merge($plan, ['slug' => strtolower(post_text('slug')), 'name' => post_text('name'),
        'description' => post_text('description'), 'features' => post_lines('features'), 'is_active' => post_flag('is_active'),
        'grace_days' => (int) post_text('grace_days')]);
    $planCourses = array_values(array_filter(array_map('valid_uuid', is_array($_POST['courses'] ?? null) ? $_POST['courses'] : [])));
    try {
        if (!preg_match('/^[a-z0-9-]{2,60}$/', $plan['slug'])) {
            throw new InputError('The plan code may use only lowercase letters, numbers and hyphens.');
        }
        if (mb_strlen($plan['name']) < 2 || mb_strlen($plan['name']) > 100) {
            throw new InputError('The plan name must be 2 to 100 characters.');
        }
        if ($plan['grace_days'] < 0 || $plan['grace_days'] > 30) {
            throw new InputError('The grace period must be 0 to 30 days.');
        }
        $price = price_to_minor(post_text('price'));
        $unit = post_text('interval_unit');
        $count = (int) post_text('interval_count');
        if ($price !== null && (!in_array($unit, ['month', 'year'], true) || $count < 1 || $count > 12)) {
            throw new InputError('Choose how often members pay.');
        }
        if (!$plan['id'] && $price === null) {
            throw new InputError('Set a price for a new plan.');
        }
        $id = rpc('save_membership_plan', ['p_id' => $plan['id'], 'p_slug' => $plan['slug'], 'p_name' => $plan['name'],
            'p_description' => $plan['description'], 'p_features' => $plan['features'], 'p_active' => $plan['is_active'],
            'p_grace' => $plan['grace_days'], 'p_courses' => $planCourses, 'p_price' => $price,
            'p_unit' => $price === null ? null : $unit, 'p_count' => $price === null ? null : $count], $admin);
        clear_catalogue_cache();
        redirect_to('memberships.php?id=' . rawurlencode((string) $id) . '&saved=1');
    } catch (InputError | SupabaseError $e) {
        $error = admin_error($e);
        if (str_contains($error, 'subscription_plans_slug_key')) {
            $error = 'Another plan already uses that code.';
        }
    }
}
$isNew = !$plan['id'];
$active = array_values(array_filter($prices, fn ($p) => $p['plan_id'] === $plan['id'] && $p['is_active']));

admin_page_start('Memberships', 'memberships');
?>
                <h1 class="academy-title">Memberships</h1>
                <p class="muted">A membership gives access to its courses for each paid period. Members pay every renewal themselves; nothing is taken automatically.</p>
<?php if (!commerce_ready()): ?>
                <p class="form-message">Payments are not switched on, so nobody can join yet. You can still prepare plans.</p>
<?php endif; ?>
<?php admin_notice($saved, $error); ?>
<?php if ($plans): ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead><tr><th scope="col">Plan</th><th scope="col">Status</th><th scope="col">Price</th><th scope="col">Courses</th></tr></thead>
                        <tbody>
<?php foreach ($plans as $p):
    $current = array_values(array_filter($prices, fn ($x) => $x['plan_id'] === $p['id'] && $x['is_active']));
?>
                            <tr>
                                <th scope="row"><a href="memberships.php?id=<?= h($p['id']) ?>"><?= h($p['name']) ?></a><span class="admin-sub"><?= h($p['slug']) ?></span></th>
                                <td><span class="badge<?= $p['is_active'] ? ' badge--live' : '' ?>"><?= $p['is_active'] ? 'On sale' : 'Hidden' ?></span></td>
                                <td><?= $current ? h(implode(', ', array_map('price_label', $current))) : '&mdash;' ?></td>
                                <td><?= count(array_filter($mappings, fn ($m) => $m['plan_id'] === $p['id'])) ?></td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
<?php endif; ?>
                <h2 class="admin-section-title"><?= $isNew ? 'Add a plan' : 'Edit ' . h($plan['name']) ?></h2>
<?php if (!$isNew): ?>
                <p><a href="memberships.php">Add a new plan instead</a></p>
<?php endif; ?>
                <form class="admin-form" method="post" action="memberships.php<?= $isNew ? '' : '?id=' . h($plan['id']) ?>">
                    <?= csrf_field($admin) ?>
                    <fieldset>
                        <legend>Plan</legend>
                        <div class="form-grid">
                            <div class="field"><label for="name">Name</label><input id="name" name="name" required minlength="2" maxlength="100" value="<?= h($plan['name']) ?>" placeholder="Plus"></div>
                            <div class="field"><label for="slug">Code</label><input id="slug" name="slug" required pattern="[a-z0-9-]{2,60}" value="<?= h($plan['slug']) ?>"<?= $isNew ? '' : ' readonly' ?> placeholder="plus"></div>
                        </div>
                        <div class="field"><label for="description">Description</label><textarea id="description" name="description" rows="2" maxlength="500"><?= h($plan['description']) ?></textarea></div>
                        <div class="field"><label for="features">Benefits, one per line</label><textarea id="features" name="features" rows="3"><?= h(implode("\n", $plan['features'])) ?></textarea></div>
                        <fieldset class="admin-checks">
                            <legend>Included courses</legend>
<?php foreach ($courses as $c): ?>
                            <label class="admin-check"><input type="checkbox" name="courses[]" value="<?= h($c['id']) ?>"<?= in_array($c['id'], $planCourses, true) ? ' checked' : '' ?>> <span><?= h($c['title']) ?></span></label>
<?php endforeach; ?>
                        </fieldset>
                        <div class="field"><label for="grace_days">Grace period after a missed renewal, in days</label><input id="grace_days" name="grace_days" type="number" min="0" max="30" value="<?= (int) $plan['grace_days'] ?>"></div>
                        <label class="admin-check"><input type="checkbox" name="is_active" value="1"<?= $plan['is_active'] ? ' checked' : '' ?>> <span>On sale: shown on the pricing page</span></label>
                    </fieldset>
                    <fieldset>
                        <legend>Price</legend>
<?php if ($active): ?>
                        <p class="muted">Current price: <?= h(implode(', ', array_map('price_label', $active))) ?>. Leave the price blank to keep it. A new price applies to new members; existing members keep theirs.</p>
<?php endif; ?>
                        <div class="form-grid">
                            <div class="field"><label for="price">Price in kwacha (ZMW)</label><input id="price" name="price" inputmode="decimal" placeholder="<?= $active ? 'Keep the current price' : 'For example 350' ?>"></div>
                            <div class="field"><label for="interval_count">Every</label>
                                <div class="admin-interval">
                                    <input id="interval_count" name="interval_count" type="number" min="1" max="12" value="1">
                                    <select name="interval_unit" aria-label="Period"><option value="month">month(s)</option><option value="year">year(s)</option></select>
                                </div>
                            </div>
                        </div>
                    </fieldset>
                    <div class="admin-form__actions"><button class="btn btn--primary btn--lg" type="submit"><?= $isNew ? 'Add the plan' : 'Save changes' ?></button></div>
                </form>
<?php
admin_page_end();
