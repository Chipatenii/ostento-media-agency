<?php
/*
 * Shared code for the admin console in academy/admin/.
 *
 * Two independent locks guard every change. The website lets in only a
 * signed-in account whose profile has the admin role, and the database
 * refuses every write function unless private.is_admin() is true for the
 * token it receives. Administrators are made in the database, never from
 * the website (see README).
 */
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

const COVER_MAX_BYTES = 5 * 1024 * 1024;
const COVER_MAX_WIDTH = 1600;

function require_admin(): array
{
    private_page_headers();
    renew_session();
    $student = require_student();
    if (($student['profile']['role'] ?? '') !== 'admin') {
        http_response_code(403);
        academy_page_start(['title' => 'Administrators only | Ostento Academy']);
        ?>
    <main id="main" class="standalone-main">
        <section class="section">
            <div class="container">
                <div class="sec-head">
                    <h1 class="sec-title">Administrators only</h1>
                    <p>This account does not have access to the Academy admin console.</p>
                </div>
                <a class="btn btn--primary" href="/academy/account.php">Back to your account</a>
            </div>
        </section>
    </main>
        <?php
        academy_page_end();
        exit;
    }
    return $student;
}

/* A per-administrator form token, on top of the same-origin check. It cannot
   be computed without the server's secret key. */
function csrf_token(array $admin): string
{
    $key = setting('SUPABASE_SECRET_KEY') ?: setting('SUPABASE_PUBLISHABLE_KEY');
    return hash_hmac('sha256', 'academy-admin|' . $admin['user']['id'], $key);
}

function csrf_field(array $admin): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token($admin)) . '">';
}

/* True for a genuine form submission from this site; stops anything else. */
function admin_posted(array $admin): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return false;
    }
    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
    if (!same_origin() || !hash_equals(csrf_token($admin), $token)) {
        http_response_code(403);
        exit('This form has expired. Go back, reload the page and try again.');
    }
    return true;
}

function rpc(string $name, array $args, array $admin): mixed
{
    return db('rpc/' . $name, ['method' => 'POST', 'body' => $args, 'token' => $admin['token']]);
}

function admin_read(string $path, array $admin): array
{
    $rows = db($path, ['token' => $admin['token']]);
    return is_array($rows) ? $rows : [];
}

/* The database's own messages are written for administrators, so they are shown. */
function admin_error(Throwable $error): string
{
    if ($error instanceof SupabaseError && $error->detail !== '') {
        if (str_contains($error->detail, 'enrollment_open') || str_contains($error->detail, 'courses_check')) {
            return 'A course must be published before enrolment can open.';
        }
        return $error->detail;
    }
    if ($error instanceof InputError || $error instanceof SupabaseError) {
        return $error->getMessage();
    }
    error_log('Academy admin: ' . $error->getMessage());
    return 'Something went wrong. Please try again.';
}

function redirect_to(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function post_text(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : '';
}

/** One item per line, blank lines dropped. */
function post_lines(string $name): array
{
    return array_values(array_filter(array_map('trim', explode("\n", post_text($name))), 'strlen'));
}

function post_flag(string $name): bool
{
    return ($_POST[$name] ?? '') === '1';
}

/* "1,500" or "1500.50" ZMW to minor units. Blank means free. */
function price_to_minor(string $price): ?int
{
    $price = str_replace([',', ' '], '', $price);
    if ($price === '') {
        return null;
    }
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $price) || (float) $price <= 0) {
        throw new InputError('Enter the price in kwacha, for example 1500 or 1500.50, or leave it blank for a free course.');
    }
    return (int) round(((float) $price) * 100);
}

function minor_to_price(?int $minor): string
{
    return $minor === null ? '' : rtrim(rtrim(number_format($minor / 100, 2, '.', ''), '0'), '.');
}

function uploads_dir(): string
{
    return dirname(__DIR__) . '/uploads/covers';
}

/**
 * Store an uploaded cover and return its path for the course record, or
 * null when no file was chosen. Every image is decoded and re-encoded as
 * WebP, which also strips anything that was hidden inside the file. Without
 * the GD extension a checked JPEG, PNG or WebP is stored as uploaded.
 */
function store_cover_upload(string $field, string $slug): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > COVER_MAX_BYTES) {
        throw new InputError('The cover image must be smaller than 5 MB.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InputError('The cover image did not upload. Please try again.');
    }
    $info = @getimagesize($file['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($types[$info[2]])) {
        throw new InputError('The cover must be a JPEG, PNG or WebP image.');
    }
    [$width, $height] = $info;
    if ($width < 600 || $height < 400 || $width > 8000 || $height > 8000) {
        throw new InputError('The cover should be at least 600 by 400 pixels.');
    }
    $dir = uploads_dir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new InputError('The uploads folder could not be created on the server.');
    }
    $base = substr(preg_replace('/[^a-z0-9-]/', '', $slug) ?: 'course', 0, 40) . '-' . bin2hex(random_bytes(4));

    if (function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
        $source = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
        if (!$source) {
            throw new InputError('The cover image could not be read. Try saving it again as a JPEG.');
        }
        if ($width > COVER_MAX_WIDTH) {
            $scaled = imagescale($source, COVER_MAX_WIDTH, (int) round($height * COVER_MAX_WIDTH / $width));
            imagedestroy($source);
            $source = $scaled;
        }
        $name = $base . '.webp';
        $ok = imagewebp($source, $dir . '/' . $name, 82);
        imagedestroy($source);
        if (!$ok) {
            throw new InputError('The cover image could not be saved.');
        }
    } else {
        $name = $base . '.' . $types[$info[2]];
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
            throw new InputError('The cover image could not be saved.');
        }
    }
    chmod($dir . '/' . $name, 0644);
    return 'uploads/covers/' . $name;
}

function remove_cover_upload(?string $cover): void
{
    if ($cover && preg_match('#^uploads/covers/[a-z0-9_-]+\.(webp|jpe?g|png)$#', $cover)) {
        @unlink(dirname(__DIR__) . '/' . $cover);
    }
}

function admin_page_start(string $title, string $current): void
{
    academy_page_start(['title' => $title . ' | Academy admin']);
    $links = ['courses' => ['/academy/admin/', 'Courses'], 'reviews' => ['/academy/admin/reviews.php', 'Reviews']];
    ?>
    <main id="main" class="standalone-main admin-main">
        <section class="section academy-page">
            <div class="container">
                <nav class="admin-bar" aria-label="Academy admin">
                    <span class="work-card__tag">Academy admin</span>
<?php foreach ($links as $key => [$href, $label]): ?>
                    <a href="<?= h($href) ?>"<?= $key === $current ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
<?php endforeach; ?>
                    <a href="/academy.html">View the Academy <span aria-hidden="true">&#8599;</span></a>
                </nav>
    <?php
}

function admin_page_end(): void
{
    ?>
            </div>
        </section>
    </main>
    <?php
    academy_page_end();
}

function admin_notice(?string $saved, ?string $error): void
{
    if ($error) {
        echo '<p class="form-message form-message--error" role="alert">' . h($error) . '</p>';
    } elseif ($saved) {
        echo '<p class="form-message" role="status">' . h($saved) . '</p>';
    }
}
