<?php
/* Membership plans, public: /academy/pricing.php. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$catalogue = plan_catalogue();
$titles = array_column(catalogue(), 'title', 'id');
$ready = commerce_ready();
header('Cache-Control: public, max-age=300');
academy_page_start([
    'section' => 'pricing',
    'title' => 'Pricing and membership | Ostento Academy',
    'description' => 'Start free with the Ostento Academy course outlines and sample lessons, buy a single course, or choose a membership.',
    'canonical' => absolute_url('/academy/pricing.php'),
]);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <span class="work-card__tag">Your skills, your pace</span>
                <h1 class="academy-title">Choose how you learn.</h1>
                <p class="lede">Start with a free sample. Buy a single course when its enrolment opens, or choose a membership for its included courses.</p>
                <div class="pricing-grid">
                    <article class="panel pricing-card">
                        <span class="work-card__tag">Explore</span>
                        <h2>Free</h2>
                        <p class="price-display">ZMW 0</p>
                        <ul class="studio-service__list"><li>Browse every course outline</li><li>Try the free sample lessons</li></ul>
                        <a class="studio-text-link" href="/academy.html#courses">See the courses <span aria-hidden="true">&rarr;</span></a>
                    </article>
<?php foreach ($catalogue['plans'] as $plan):
    $prices = array_filter($catalogue['prices'], fn ($p) => $p['plan_id'] === $plan['id'] && !empty($p['is_active']));
    $included = array_filter($catalogue['courses'], fn ($m) => $m['plan_id'] === $plan['id']);
?>
                    <article class="panel pricing-card">
                        <span class="work-card__tag">Membership</span>
                        <h2><?= h($plan['name']) ?></h2>
                        <p><?= h($plan['description']) ?></p>
                        <ul class="studio-service__list">
<?php foreach ($included as $m): ?>
                            <li><?= h($titles[$m['course_id']] ?? 'Included course') ?></li>
<?php endforeach; ?>
<?php foreach ($plan['features'] as $feature): ?>
                            <li><?= h($feature) ?></li>
<?php endforeach; ?>
                        </ul>
<?php foreach ($prices as $price): ?>
                        <p class="price-display"><?= h(price_label($price)) ?></p>
<?php if ($ready): ?>
                        <a class="btn btn--primary" href="/academy/billing.php?plan=<?= h($price['id']) ?>">Choose <?= h($plan['name']) ?></a>
<?php else: ?>
                        <p class="form-note">Not open to join yet.</p>
<?php endif; ?>
<?php endforeach; ?>
<?php if (!$prices): ?>
                        <p class="form-note">Pricing is being prepared.</p>
<?php endif; ?>
                    </article>
<?php endforeach; ?>
                </div>
                <div class="pricing-notes">
                    <div><h2>A single course</h2><p>One payment for the course you choose. Its access period is shown before checkout and is separate from any membership.</p></div>
                    <div><h2>A membership</h2><p>Access to the plan's courses during the paid period. You approve every renewal yourself; cancelling keeps access until the period ends.</p></div>
                    <div><h2>Your progress stays yours</h2><p>When membership access ends, your progress and certificates stay in your account.</p></div>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
