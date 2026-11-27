<?php
/*
 * The way in: sign in, create an account, verify the email code, reset a
 * password. Once signed in, the student's own profile. Every gated Academy
 * page sends a signed-out visitor here with ?next= set.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = current_student();
$next = safe_next($_GET['next'] ?? null);
$enabled = sign_in_enabled();
$signupOpen = accounts_enabled();
$firstName = $student ? explode(' ', trim((string) $student['profile']['full_name']))[0] : '';

$student
    ? portal_page_start(['section' => 'account', 'student' => $student, 'title' => 'Your account | Ostento Academy'])
    : academy_page_start(['section' => 'account', 'title' => 'Sign in | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container account-layout">
                <div class="account-intro">
                    <p class="work-card__tag"><?= $student ? 'Your account' : 'Ostento Academy' ?></p>
                    <h1 class="academy-title"><?= $student ? 'Hello, ' . h($firstName) . '.' : 'Your learning starts with you.' ?></h1>
                    <p class="lede"><?= $student
                        ? 'Keep your contact details up to date. Your student number stays with you throughout your learning.'
                        : 'One account for your courses, your progress and the things you create along the way.' ?></p>
                    <ul class="studio-service__list">
                        <li>Your own permanent student number</li>
                        <li>Access to the courses you enrol in</li>
                        <li>Your progress, saved as you learn</li>
                        <li>A certificate when you complete a course</li>
                    </ul>
                </div>

<?php if ($student): ?>
                <div class="panel account-panel">
                    <div class="student-number">
                        <span>Student number</span>
                        <strong><?= h($student['profile']['student_number'] ?? '') ?></strong>
                    </div>
                    <form class="account-form" data-profile-form novalidate>
                        <div class="field">
                            <label for="p-email">Email address</label>
                            <input id="p-email" type="email" value="<?= h($student['user']['email'] ?? '') ?>" disabled>
                        </div>
                        <div class="field">
                            <label for="p-name">Full name</label>
                            <input id="p-name" name="full_name" autocomplete="name" required minlength="2" maxlength="120" value="<?= h($student['profile']['full_name'] ?? '') ?>">
                        </div>
                        <div class="field">
                            <label for="p-phone">Contact number</label>
                            <input id="p-phone" name="phone" type="tel" autocomplete="tel" required maxlength="22" value="<?= h($student['profile']['phone'] ?? '') ?>">
                        </div>
                        <p class="form-message" role="status" aria-live="polite" data-message hidden></p>
                        <div class="account-actions">
                            <button class="btn btn--primary btn--lg" type="submit">Save my details</button>
                            <button class="btn btn--secondary btn--lg" type="button" data-sign-out>Sign out</button>
                        </div>
                    </form>
                    <ul class="dashboard-links">
                        <li><a href="/academy/dashboard.php">My learning</a></li>
                        <li><a href="/academy/certificates.php">Your certificates</a></li>
<?php if (($student['profile']['role'] ?? '') === 'admin'): ?>
                        <li><a href="/academy/admin/">Academy admin</a></li>
<?php endif; ?>
                    </ul>
                </div>
<?php else: ?>
                <div class="panel account-panel" data-auth data-next="<?= h($next) ?>" data-mode="login">
<?php if ($signupOpen): ?>
                    <div class="account-switch" data-show="login signup">
                        <button class="proof-tab" type="button" data-set-mode="login" aria-pressed="true">Sign in</button>
                        <button class="proof-tab" type="button" data-set-mode="signup" aria-pressed="false">Create account</button>
                    </div>
<?php else: ?>
                    <h2 class="account-heading" data-show="login">Sign in</h2>
<?php endif; ?>
                    <h2 class="account-heading" data-show="recover">Reset your password</h2>
                    <h2 class="account-heading" data-show="verify recovery-verify">Check your email</h2>
                    <h2 class="account-heading" data-show="reset">Choose a new password</h2>
<?php if (!$enabled): ?>
                    <p class="form-message">Student accounts open soon. You can explore the courses and free sample lessons today.</p>
<?php elseif (!$signupOpen): ?>
                    <p class="form-message" data-show="login">Student registration opens soon. Existing accounts can sign in.</p>
<?php endif; ?>
                    <noscript><p class="form-message">Signing in needs JavaScript. Turn it on in your browser and reload this page.</p></noscript>
                    <form class="account-form" data-auth-form novalidate>
                        <div class="field" data-show="signup">
                            <label for="a-name">Full name</label>
                            <input id="a-name" name="full_name" autocomplete="name" required minlength="2" maxlength="120" placeholder="Your name as it should appear on certificates">
                        </div>
                        <div class="field" data-show="signup">
                            <label for="a-phone">Contact number</label>
                            <input id="a-phone" name="phone" type="tel" autocomplete="tel" required maxlength="22" placeholder="+260">
                        </div>
                        <div class="field" data-show="login signup recover verify recovery-verify">
                            <label for="a-email">Email address</label>
                            <input id="a-email" name="email" type="email" autocomplete="email" required maxlength="254" placeholder="you@example.com">
                        </div>
                        <div class="field" data-show="login signup reset">
                            <label for="a-password"><span data-show="login signup">Password</span><span data-show="reset">New password</span></label>
                            <input id="a-password" name="password" type="password" autocomplete="current-password" required maxlength="128">
                            <span class="form-note" data-show="signup reset">Use at least 12 characters. A short phrase is easier to remember.</span>
                        </div>
                        <div class="field" data-show="verify recovery-verify">
                            <label for="a-code">Email verification code</label>
                            <input id="a-code" name="code" inputmode="numeric" autocomplete="one-time-code" required pattern="[0-9]{6,10}" maxlength="10">
                            <span class="form-note">Enter the code from the email. Check your spam folder too.</span>
                        </div>
                        <p class="form-note" data-show="signup">Your name, email and contact number are used to manage your learning account. We assign your student number after email verification.</p>
                        <p class="form-message" role="status" aria-live="polite" data-message hidden></p>
                        <button class="btn btn--primary btn--lg account-submit" type="submit" data-needs-js<?= $enabled ? '' : ' disabled' ?>>
                            <span data-show="login">Sign in</span>
                            <span data-show="signup">Create my account</span>
                            <span data-show="recover">Send recovery code</span>
                            <span data-show="verify recovery-verify">Verify email</span>
                            <span data-show="reset">Save new password</span>
                        </button>
                    </form>
                    <div class="account-links" data-needs-js>
                        <button class="btn-text" type="button" data-set-mode="recover" data-show="login">Forgot your password?</button>
                        <button class="btn-text" type="button" data-set-mode="login" data-show="signup recover verify recovery-verify reset">Back to sign in</button>
                        <button class="btn-text" type="button" data-resend data-show="verify recovery-verify"<?= $enabled ? '' : ' disabled' ?>>Send another code</button>
                    </div>
                </div>
<?php endif; ?>
            </div>
        </section>
    </main>
<?php
$student ? portal_page_end(['assets/js/academy-account.js']) : academy_page_end(['assets/js/academy-account.js']);
