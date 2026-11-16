<?php
/*
 * The Academy home, served at /academy.html (see the root .htaccess).
 * Lists every published course from the database.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

try {
    $courses = catalogue();
} catch (SupabaseError) {
    $courses = [];
}
$firstSample = null;
$withSample = 0;
foreach ($courses as $course) {
    try {
        if (course_sample($course['slug'])) {
            $firstSample ??= $course;
            $withSample++;
        }
    } catch (SupabaseError) {
        break;
    }
}
$sampleNote = match (true) {
    $withSample === 0 => 'Browse the course outlines.',
    $withSample === count($courses) => (count($courses) === 1 ? 'It has' : 'Each one has') . ' a free sample lesson. No account needed.',
    default => 'Courses with a free sample lesson say so on their page. No account needed.',
};

header('Cache-Control: public, max-age=300');
academy_page_start([
    'title' => 'Ostento Academy | Design, Development & Marketing Courses',
    'description' => 'Learn graphic design, web design and development, and digital marketing with Ostento Academy in Lusaka. Browse the courses and try a free sample lesson.',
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
$count = count($courses);
$countWords = [1 => 'One course', 2 => 'Two courses', 3 => 'Three courses', 4 => 'Four courses', 5 => 'Five courses'];
?>
    <main id="main" class="standalone-main">
        <section class="section academy-hero">
            <div class="container academy-hero__grid">
                <div class="academy-hero__copy">
                    <p class="work-card__tag">Ostento Academy</p>
                    <h1 class="academy-title">Build the skill.<br><em>Make it real.</em></h1>
                    <p class="lede">Learn graphic design, web design and development, and digital marketing through focused lessons and practical work you can do on your phone.</p>
                    <div class="hero__actions">
                        <a class="btn btn--primary btn--lg" href="#courses">Explore the courses</a>
<?php if ($firstSample): ?>
                        <a class="btn btn--secondary btn--lg" href="<?= h(sample_url($firstSample)) ?>">Try a free lesson</a>
<?php endif; ?>
                    </div>
                    <p class="form-note">Course outlines and free sample lessons are open now. Full course enrolment opens soon.</p>
                </div>
                <figure class="academy-hero__media">
                    <img src="/assets/images/academy/digital-skills-hub.webp" alt="A learner holding a tablet displaying the word Skills" width="2048" height="1473" sizes="(max-width: 900px) calc(100vw - 48px), 560px" decoding="async" fetchpriority="high">
                </figure>
            </div>
        </section>

        <section class="section home-section home-section--tint" id="courses" aria-labelledby="academy-courses-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-courses-title"><?= h($countWords[$count] ?? ($count . ' courses')) ?> to start with</h2>
                    <p class="muted"><?= h($sampleNote) ?></p>
                </div>
<?php if (!$courses): ?>
                <p class="muted">The course list is not available right now. Please try again in a few minutes.</p>
<?php else: ?>
                <div class="course-grid">
<?php foreach ($courses as $course): ?>
                    <article class="course-card reveal">
                        <div class="course-card__media">
                            <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" loading="lazy" decoding="async">
                        </div>
                        <div class="course-card__body">
                            <span class="work-card__tag"><?= course_label($course) ?></span>
                            <h3><a class="course-card__link" href="<?= h(course_url($course)) ?>"><?= h($course['title']) ?></a></h3>
                            <p><?= h($course['summary']) ?></p>
                            <p class="course-card__status"><?= h(course_price($course)) ?></p>
                        </div>
                    </article>
<?php endforeach; ?>
                </div>
<?php endif; ?>
            </div>
        </section>

        <section class="section home-section" aria-labelledby="academy-method-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-method-title">Small steps, real skills</h2>
                </div>
                <ol class="home-steps home-steps--3">
                    <li class="reveal"><span class="home-steps__number" aria-hidden="true">01</span><h3>Choose your starting point</h3><p>Find the course that fits what you want to create.</p></li>
                    <li class="reveal"><span class="home-steps__number" aria-hidden="true">02</span><h3>Learn it, then try it</h3><p>Practical prompts turn each lesson into something you can do.</p></li>
                    <li class="reveal"><span class="home-steps__number" aria-hidden="true">03</span><h3>See how far you&rsquo;ve come</h3><p>Track your completed lessons and earn a certificate when you finish a course.</p></li>
                </ol>
            </div>
        </section>

        <section class="section studio-contact" aria-labelledby="academy-contact-title">
            <div class="container studio-contact__inner reveal">
                <div>
                    <h2 id="academy-contact-title">Curious? Try a lesson.</h2>
                    <p>Start with a free sample, or ask us when full courses and enrolment open.</p>
                </div>
                <div class="studio-actions">
<?php if ($firstSample): ?>
                    <a class="btn btn--primary" href="<?= h(sample_url($firstSample)) ?>">Try a free lesson</a>
<?php endif; ?>
                    <a class="studio-text-link" href="/academy/pricing.php">Pricing and membership <span aria-hidden="true">&rarr;</span></a>
                    <a class="studio-text-link" href="<?= h(enquiry_link('Ostento Academy course enquiry')) ?>">Ask about courses <span aria-hidden="true">&rarr;</span></a>
                    <a class="studio-text-link" href="/academy/dashboard.php">Student sign in <span aria-hidden="true">&rarr;</span></a>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
