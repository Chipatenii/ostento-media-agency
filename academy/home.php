<?php
/*
 * The Academy home, served at /academy.html (see the root .htaccess).
 * A course catalogue: search, category tabs, course cards with ratings from
 * approved reviews, categories, how lessons work, what learners say, FAQ.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

try {
    $courses = catalogue();
} catch (SupabaseError) {
    $courses = [];
}
$samples = [];
$firstSample = null;
foreach ($courses as $course) {
    try {
        $sample = course_sample($course['slug']);
    } catch (SupabaseError) {
        break;
    }
    if ($sample) {
        $samples[$course['slug']] = $sample;
        $firstSample ??= $course;
    }
}
$reviews = approved_reviews();
$ratings = [];
$quotes = [];
$titles = array_column($courses, 'title', 'id');
foreach ($courses as $course) {
    $ratings[$course['id']] = course_rating($reviews[$course['id']] ?? []);
    foreach ($reviews[$course['id']] ?? [] as $review) {
        if ((int) $review['rating'] >= 4) {
            $quotes[] = $review + ['course_title' => $course['title']];
        }
    }
}
usort($quotes, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
$quotes = array_slice($quotes, 0, 3);

// Categories, in catalogue order, each with the cover of its first course.
$categories = [];
foreach ($courses as $course) {
    $key = strtolower((string) $course['category']);
    $categories[$key] ??= ['label' => ucfirst($key), 'cover' => cover_url($course['cover']), 'count' => 0, 'titles' => []];
    $categories[$key]['count']++;
    $categories[$key]['titles'][] = $course['title'];
}

$count = count($courses);
$topics = array_sum(array_map('topic_count', $courses));
$sampleNote = match (true) {
    !$samples => 'Browse the course outlines and find your starting point.',
    count($samples) === $count => ($count === 1 ? 'It has' : 'Each one has') . ' a free lesson you can try without an account.',
    default => 'Look for the free lesson badge to try a course without an account.',
};
// The hero shows a real lesson from the catalogue, so it previews the platform honestly.
$preview = $firstSample ? $samples[$firstSample['slug']] : null;

header('Cache-Control: public, max-age=300');
academy_page_start([
    'section' => 'courses',
    'title' => 'Ostento Academy | Design, Development & Marketing Courses',
    'description' => 'Learn graphic design, web design and development, and digital marketing with Ostento Academy in Lusaka. Short lessons, practical exercises, progress tracking and a certificate. Try a free lesson.',
    'canonical' => absolute_url('/academy.html'),
    'image' => absolute_url('/assets/images/academy/digital-skills-hub.webp'),
    'jsonld' => [
        '@context' => 'https://schema.org',
        '@type' => 'ItemList',
        'name' => 'Ostento Academy courses',
        'url' => absolute_url('/academy.html'),
        'itemListElement' => array_map(fn ($c, $i) => [
            '@type' => 'ListItem', 'position' => $i + 1, 'url' => absolute_url(course_url($c)),
        ], $courses, array_keys($courses)),
    ],
]);
$countWords = [1 => 'One course', 2 => 'Two courses', 3 => 'Three courses', 4 => 'Four courses', 5 => 'Five courses', 6 => 'Six courses'];
?>
    <main id="main" class="standalone-main">
        <section class="section academy-hero">
            <div class="container academy-hero__grid">
                <div class="academy-hero__copy">
                    <p class="academy-eyebrow"><?= icon('spark') ?> Online courses from Ostento, Lusaka</p>
                    <h1 class="academy-title">Build the skill.<br><em>Make it real.</em></h1>
                    <p class="lede">Learn graphic design, web design and development, and digital marketing in short lessons with practical work you can do on your phone. Track your progress and earn a certificate.</p>
                    <form class="academy-search" action="/academy.html#courses" method="get" role="search" data-course-search>
                        <label class="visually-hidden" for="course-search">Search the courses</label>
                        <span class="academy-search__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></span>
                        <input id="course-search" name="q" type="search" placeholder="What do you want to learn?" autocomplete="off">
                        <button class="btn btn--primary" type="submit">Search</button>
                    </form>
<?php if ($categories): ?>
                    <p class="academy-popular"><span>Popular:</span>
<?php foreach ($categories as $key => $cat): ?>
                        <a href="#courses" data-filter-link="<?= h($key) ?>"><?= h($cat['titles'][0]) ?></a>
<?php endforeach; ?>
                    </p>
<?php endif; ?>
<?php if ($courses && !array_filter($courses, fn ($c) => !empty($c['enrollment_open']))): ?>
                    <p class="form-note"><?= $samples ? 'Free lessons are open now. ' : '' ?>Full course enrolment opens soon.</p>
<?php endif; ?>
                </div>
                <div class="platform-preview" aria-hidden="true">
                    <div class="platform-preview__window">
                        <div class="platform-preview__top">
                            <span class="platform-preview__dots"><i></i><i></i><i></i></span>
                            <span><?= $firstSample ? h($firstSample['title']) : 'Your course' ?></span>
                        </div>
                        <div class="platform-preview__body">
                            <div class="platform-preview__progress">
                                <span>Course progress</span><strong>3 of 8</strong>
                                <div class="progress"><span style="width: 38%"></span></div>
                            </div>
                            <p class="platform-preview__tag"><?= $preview ? h($preview['module_title']) : 'Lesson 4' ?></p>
                            <p class="platform-preview__title"><?= $preview ? h($preview['title']) : 'Give your work a clear starting point' ?></p>
                            <div class="platform-preview__tabs"><span class="is-on">Learn</span><span>Practise</span><span>Recall</span></div>
                            <ul class="platform-preview__checks">
<?php foreach (array_slice($preview['checklist'] ?? ['Read the lesson', 'Try the exercise', 'Check your work'], 0, 3) as $i => $item): ?>
                                <li class="<?= $i < 2 ? 'is-done' : '' ?>"><span><?= $i < 2 ? icon('check') : '' ?></span><?= h($item) ?></li>
<?php endforeach; ?>
                            </ul>
                            <span class="platform-preview__button">Mark lesson complete</span>
                        </div>
                    </div>
                    <div class="platform-preview__badge"><?= icon('award') ?><span><strong>Certificate earned</strong>Course complete</span></div>
                </div>
            </div>
        </section>

<?php if ($courses): ?>
        <section class="academy-stats" aria-label="The Academy at a glance">
            <div class="container academy-stats__grid">
                <div><span class="academy-stats__icon"><?= icon('book') ?></span><strong><?= $count ?></strong><span><?= $count === 1 ? 'course' : 'courses' ?> to explore</span></div>
<?php if ($topics): ?>
                <div><span class="academy-stats__icon"><?= icon('list') ?></span><strong><?= $topics ?></strong><span>topics across the courses</span></div>
<?php endif; ?>
<?php if ($samples): ?>
                <div><span class="academy-stats__icon"><?= icon('play') ?></span><strong><?= count($samples) ?></strong><span>free <?= count($samples) === 1 ? 'lesson' : 'lessons' ?>, no account needed</span></div>
<?php endif; ?>
                <div><span class="academy-stats__icon"><?= icon('award') ?></span><strong><?= icon('check') ?></strong><span>a certificate for every course you finish</span></div>
            </div>
        </section>
<?php endif; ?>

        <section class="section home-section" id="courses" aria-labelledby="academy-courses-title">
            <div class="container">
                <div class="catalogue-head reveal">
                    <h2 class="sec-title" id="academy-courses-title"><?= $count ? h($countWords[$count] ?? ($count . ' courses')) . ' to start with' : 'Our courses' ?></h2>
                    <p class="muted"><?= h($sampleNote) ?></p>
                </div>
<?php if (!$courses): ?>
                <p class="muted">The course list is not available right now. Please try again in a few minutes.</p>
<?php else: ?>
<?php if (count($categories) > 1): ?>
                <div class="catalogue-tabs" role="group" aria-label="Filter by category" data-catalogue-tabs hidden>
                    <button type="button" aria-pressed="true" data-filter="">All courses</button>
<?php foreach ($categories as $key => $cat): ?>
                    <button type="button" aria-pressed="false" data-filter="<?= h($key) ?>"><?= h($cat['label']) ?></button>
<?php endforeach; ?>
                </div>
<?php endif; ?>
                <div class="catalogue-panel">
                    <p class="catalogue-status" role="status" aria-live="polite" data-catalogue-status></p>
                    <div class="course-grid">
<?php foreach ($courses as $course) {
    render_course_card($course, isset($samples[$course['slug']]), $ratings[$course['id']]);
} ?>
                    </div>
                </div>
<?php endif; ?>
            </div>
        </section>

<?php if (count($categories) > 1): ?>
        <section class="section home-section home-section--tint" aria-labelledby="academy-categories-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-categories-title">Browse by category</h2>
                </div>
                <ul class="category-tiles">
<?php foreach ($categories as $key => $cat): ?>
                    <li class="reveal">
                        <a href="#courses" data-filter-link="<?= h($key) ?>">
                            <img src="<?= h($cat['cover']) ?>" alt="" width="1536" height="1024" loading="lazy" decoding="async">
                            <span class="category-tiles__label"><strong><?= h($cat['label']) ?></strong><span><?= h(implode(', ', $cat['titles'])) ?></span></span>
                        </a>
                    </li>
<?php endforeach; ?>
                </ul>
            </div>
        </section>
<?php endif; ?>

        <section class="section home-section" aria-labelledby="academy-method-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-method-title">How every lesson works</h2>
                    <p class="muted">Short enough for a bus ride. Practical enough to change how you work.</p>
                </div>
                <ol class="academy-steps">
<?php foreach (LEARNING_STEPS as $i => [$icon, $title, $text]): ?>
                    <li class="reveal">
                        <span class="academy-steps__icon"><?= icon($icon) ?></span>
                        <span class="academy-steps__number" aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></span>
                        <h3><?= h($title) ?></h3>
                        <p><?= h($text) ?></p>
                    </li>
<?php endforeach; ?>
                </ol>
            </div>
        </section>

<?php if ($quotes): ?>
        <section class="section home-section home-section--tint" aria-labelledby="academy-voices-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-voices-title">What learners are saying</h2>
                </div>
                <div class="voice-grid">
<?php foreach ($quotes as $q): ?>
                    <figure class="voice-card reveal">
                        <?= stars((float) $q['rating']) ?>
                        <blockquote><p><?= h($q['comment']) ?></p></blockquote>
                        <figcaption><strong><?= h($q['reviewer_name']) ?></strong><span><?= h($q['course_title']) ?></span></figcaption>
                    </figure>
<?php endforeach; ?>
                </div>
            </div>
        </section>
<?php endif; ?>

        <section class="section home-section<?= $quotes ? '' : ' home-section--tint' ?>" aria-labelledby="academy-faq-title">
            <div class="container academy-faq">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-faq-title">Questions, answered</h2>
                    <p class="muted">Something else on your mind? <a href="<?= h(enquiry_link('Ostento Academy question')) ?>">Ask us</a>.</p>
                </div>
                <div class="academy-faq__list">
                    <details>
                        <summary>Do I need a laptop?</summary>
                        <p>No. Lessons are written for phone screens and most exercises work on paper or a phone. Each course and lesson lists anything extra you need, so you know before you start.</p>
                    </details>
<?php if ($samples): ?>
                    <details>
                        <summary>Can I try a course before I enrol?</summary>
                        <p>Yes. Courses with the free lesson badge let you open a complete lesson without an account, so you can see exactly how the Academy works.</p>
                    </details>
<?php endif; ?>
                    <details>
                        <summary>How is my progress saved?</summary>
                        <p>Each lesson ends with a short checklist. Your ticks save as you go, and once you mark a lesson complete your course progress updates, so you can stop and pick up again on any device.</p>
                    </details>
                    <details>
                        <summary>Do I get a certificate?</summary>
                        <p>Yes. Finish every required lesson in a course and your certificate appears in your account with your name and student number, ready to print or save as a PDF.</p>
                    </details>
                    <details>
                        <summary>What does it cost?</summary>
                        <p>Each course page shows its price and how long your access lasts. <a href="/academy/pricing.php">Pricing and membership</a> lists every option in one place.</p>
                    </details>
                </div>
            </div>
        </section>

        <section class="section studio-contact" aria-labelledby="academy-contact-title">
            <div class="container studio-contact__inner reveal">
                <div>
                    <h2 id="academy-contact-title">Your first lesson is waiting.</h2>
                    <p><?= $firstSample ? 'Open a free lesson now, or sign in to carry on where you left off.' : 'Sign in to carry on where you left off, or ask us about the courses.' ?></p>
                </div>
                <div class="studio-actions">
<?php if ($firstSample): ?>
                    <a class="btn btn--primary" href="<?= h(sample_url($firstSample)) ?>">Try a free lesson</a>
<?php endif; ?>
                    <a class="studio-text-link" href="/academy/dashboard.php">Student sign in <span aria-hidden="true">&rarr;</span></a>
                    <a class="studio-text-link" href="<?= h(enquiry_link('Ostento Academy course enquiry')) ?>">Ask about courses <span aria-hidden="true">&rarr;</span></a>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
