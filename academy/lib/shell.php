<?php
/*
 * The two signed-in areas of the Academy, each with its own frame, so it is
 * always clear where you are:
 *
 *   Student portal  (dashboard, lessons, certificates, billing, account):
 *     a light app with its own top bar. No website header, footer or
 *     marketing scripts. "Browse courses" is the one way back to the public
 *     Academy, and it says so.
 *   Admin console   (academy/admin/):
 *     a dark sidebar app labelled "Admin console". The public site opens in a
 *     new tab; nothing in the console leads into the student portal.
 *
 * The public Academy pages keep the website's header and footer (layout.php).
 */
declare(strict_types=1);

const PORTAL_LINKS = [
    'learning' => ['/academy/dashboard.php', 'My learning', 'book'],
    'certificates' => ['/academy/certificates.php', 'Certificates', 'award'],
    'billing' => ['/academy/billing.php', 'Membership and billing', 'chart'],
    'account' => ['/academy/account.php', 'Account', 'phone'],
];

const ADMIN_LINKS = [
    'courses' => ['/academy/admin/', 'Courses', 'book'],
    'students' => ['/academy/admin/students.php', 'Students', 'list'],
    'memberships' => ['/academy/admin/memberships.php', 'Memberships', 'award'],
    'reviews' => ['/academy/admin/reviews.php', 'Reviews', 'spark'],
];

function shell_scripts(array $scripts): void
{
    ?>
    <script src="<?= h(ACADEMY_SITE_SCRIPT) ?>" defer></script>
    <script src="/assets/js/academy-app.js?v=20261127-shells" defer></script>
<?php foreach ($scripts as $src): ?>
    <script src="/<?= h($src) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/**
 * The student portal. $page as for academy_page_start(), with 'student' and
 * 'section' (one of PORTAL_LINKS, or 'course' while learning).
 */
function portal_page_start(array $page): void
{
    academy_head($page);
    $student = $page['student'] ?? null;
    $section = $page['section'] ?? '';
    ?>
<body class="app app--portal">
    <a class="skip-link" href="#main">Skip to content</a>
    <header class="portal-top">
        <div class="container portal-top__inner">
            <a class="portal-brand" href="/academy/dashboard.php">
                <img src="/assets/images/ostento-favicon-180.png" alt="" width="36" height="36">
                <span class="portal-brand__text"><strong>Ostento Academy</strong><span>Student portal</span></span>
            </a>
            <nav class="portal-nav" aria-label="Student portal">
                <ul>
<?php foreach (PORTAL_LINKS as $key => [$href, $label, $icon]): ?>
                    <li><a href="<?= h($href) ?>"<?= $section === $key ? ' aria-current="page"' : '' ?>><?= icon($icon) ?><span><?= h($label) ?></span></a></li>
<?php endforeach; ?>
                </ul>
            </nav>
            <div class="portal-top__end">
                <a class="portal-exit" href="/academy.html#courses">Browse courses <span aria-hidden="true">&#8599;</span></a>
<?php if ($student): ?>
                <span class="portal-user" title="<?= h($student['profile']['full_name'] ?? '') ?>"><span class="academy-avatar__initials" aria-hidden="true"><?= h(initials($student)) ?></span><span class="portal-user__name"><?= h(first_name($student)) ?></span></span>
                <button class="portal-signout" type="button" data-app-sign-out>Sign out</button>
<?php endif; ?>
            </div>
        </div>
    </header>
    <?php
}

function portal_page_end(array $scripts = []): void
{
    ?>
    <footer class="app-footer">
        <div class="container">
            <span>Ostento Academy &middot; Student portal</span>
            <a href="/terms.html">Terms</a>
            <a href="/privacy.html">Privacy</a>
            <a href="<?= h(enquiry_link('Ostento Academy help')) ?>">Get help</a>
        </div>
    </footer>
    <?php
    shell_scripts($scripts);
}

/** The admin console frame; the page's own content follows inside <main>. */
function admin_shell_start(string $title, string $current, ?array $admin): void
{
    academy_head(['title' => $title . ' | Academy admin']);
    ?>
<body class="app app--admin">
    <a class="skip-link" href="#main">Skip to content</a>
    <div class="admin-shell">
        <aside class="admin-side">
            <a class="admin-side__brand" href="/academy/admin/">
                <img src="/assets/images/ostento-favicon-180.png" alt="" width="36" height="36">
                <span><strong>Ostento Academy</strong><span class="admin-side__badge">Admin console</span></span>
            </a>
            <nav class="admin-side__nav" aria-label="Admin console">
                <ul>
<?php foreach (ADMIN_LINKS as $key => [$href, $label, $icon]): ?>
                    <li><a href="<?= h($href) ?>"<?= $key === $current ? ' aria-current="page"' : '' ?>><?= icon($icon) ?><span><?= h($label) ?></span></a></li>
<?php endforeach; ?>
                </ul>
            </nav>
            <div class="admin-side__foot">
<?php if ($admin): ?>
                <p class="admin-side__who"><span class="academy-avatar__initials" aria-hidden="true"><?= h(initials($admin)) ?></span><span>Signed in as <strong><?= h($admin['profile']['full_name'] ?? '') ?></strong></span></p>
<?php endif; ?>
                <a class="admin-side__link" href="/academy.html" target="_blank" rel="noopener">Open the Academy site <span aria-hidden="true">&#8599;</span><span class="visually-hidden"> (opens in a new tab)</span></a>
                <button class="admin-side__link" type="button" data-app-sign-out>Sign out</button>
            </div>
        </aside>
        <main id="main" class="admin-content">
    <?php
}

function admin_shell_end(array $scripts = []): void
{
    ?>
        </main>
    </div>
    <?php
    shell_scripts($scripts);
}
