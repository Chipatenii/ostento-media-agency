#!/usr/bin/env python3
"""Build the Ostento Academy pages from one place.

Run from the project root after changing a course or the site header/footer:

    python3 tools/academy.py

It writes academy.html (the Academy home) and, in academy/, one outline page
and one free sample lesson per course. Course content lives in COURSES below.
It also writes academy/lib/layout.php, the page shell for the PHP account pages.

The header, footer, cookie banner and scripts are copied from index.html each
time, so these pages never drift from the rest of the site. Edit the shared
blocks there, then re-run this script. Afterwards run tools/seo.py so the
sitemap's lastmod dates are refreshed.
"""

import html
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from seo import SITE_URL  # noqa: E402  one site address for every tool

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
EMAIL = "growth@ostentomedia-agency.com"
ORG = SITE_URL + "#organization"

# ---------------------------------------------------------------------------
# Course content. Covers live in assets/images/academy/. Keep the wording in
# step with the Academy's course records when enrolment opens.
# ---------------------------------------------------------------------------
COURSES = [
    {
        "slug": "graphic-design",
        "title": "Graphic Design",
        "category": "Design",
        "level": "Foundation",
        "cover": ("graphic-design.webp", 1533, 1026),
        "summary": "Turn your ideas into clear, compelling visuals.",
        "description": "Build your eye for design, explore typography and colour, and learn to turn a brief into visuals with a clear purpose. A practical starting point for your creative work.",
        "outcomes": [
            "Create a clear visual hierarchy",
            "Choose type and colour with purpose",
            "Develop layouts for everyday design briefs",
            "Explain and improve your design decisions",
        ],
        "requirements": [
            "A phone or computer for lessons and sketches",
            "A computer and design software for production exercises",
        ],
        "syllabus": [
            "The principles behind good design",
            "Typography, colour and visual hierarchy",
            "Layouts and brand consistency",
            "Bringing a design together",
        ],
        "sample": {
            "title": "Give your design a clear starting point",
            "outcome": "Sketch a layout that makes the most important message easy to find.",
            "body": [
                "Before opening a design app, decide what someone should notice first. This is the starting point of visual hierarchy.",
                "Imagine a poster for a fictional bakery’s weekend offer. The offer is the main message. The date and location support it. A short action tells the reader what to do next. If every element is equally loud, they compete.",
                "Use size, contrast, position and spacing to guide attention. Make two quick versions of the same poster. Keep the words the same and change how you arrange them. Then step back: can you spot the offer immediately?",
            ],
            "practice": [
                "Invent one weekend offer for a fictional bakery.",
                "Sketch two layouts in about ten minutes. Paper is fine.",
                "Show one version to someone and ask what they noticed first.",
            ],
            "checklist": [
                "The offer is easy to find",
                "Supporting details are grouped",
                "There is one clear next action",
                "The layout has room to breathe",
            ],
            "recall_question": "Apart from making text bigger, what are two ways to draw attention to the main message?",
            "recall_answer": "You could increase contrast, change its position, leave space around it, or group the supporting details away from it.",
            "tools": "Paper and a pen, or any drawing app.",
        },
    },
    {
        "slug": "web-design-development",
        "title": "Web Design & Development",
        "category": "Build",
        "level": "Foundation",
        "cover": ("web-development.webp", 1532, 1026),
        "summary": "Bring useful, responsive websites to life.",
        "description": "Connect thoughtful web design with the fundamentals of development. Learn how pages work, build for small screens, and practise creating a useful experience from the first click.",
        "outcomes": [
            "Plan pages around a visitor’s goal",
            "Create responsive layouts",
            "Work with HTML, CSS and JavaScript fundamentals",
            "Check usability across screen sizes",
        ],
        "requirements": [
            "A phone or computer for watching lessons",
            "A computer, browser and code editor for coding exercises",
        ],
        "syllabus": [
            "Planning the website experience",
            "Building structure with HTML",
            "Responsive layouts with CSS",
            "Interaction with JavaScript",
        ],
        "sample": {
            "title": "Start with the smallest screen",
            "outcome": "Plan a course card that stays useful on a narrow screen.",
            "body": [
                "Start by writing down what a visitor needs to do. For a course card, they need to recognise the course, understand its purpose and open the details. These needs give the layout its order.",
                "Sketch one column: image, title, short description and an action. Let the content determine the height. A fixed height may look tidy with a short title but cut off a longer one.",
                "If you are coding, use flexible widths and test with a long title. Add columns only when there is enough space to read and tap comfortably. A larger screen gives you more room; the visitor’s main goal stays the same.",
            ],
            "practice": [
                "Sketch a course card on a phone-sized rectangle.",
                "Try both a short and a long course title.",
                "If you have a computer, build the card and resize your browser.",
            ],
            "checklist": [
                "The next action is clear",
                "Text fits without horizontal scrolling",
                "The action is easy to tap",
                "The content reads in a sensible order",
            ],
            "recall_question": "Why test your layout with a long title?",
            "recall_answer": "It reveals fragile height and width assumptions. A flexible layout should adapt to real content without clipping or hiding the action.",
            "tools": "Paper for planning. A computer and code editor for the optional build.",
        },
    },
    {
        "slug": "digital-marketing",
        "title": "Digital Marketing",
        "category": "Grow",
        "level": "Foundation",
        "cover": ("digital-marketing.webp", 1030, 690),
        "summary": "Connect the right message with the right people.",
        "description": "Start with your audience, shape a message that matters, and plan digital campaigns with a clear goal. Learn to make content and measurement work together.",
        "outcomes": [
            "Define an audience and a campaign objective",
            "Plan content around customer needs",
            "Build a practical campaign outline",
            "Choose measurements that match your goal",
        ],
        "requirements": [
            "A phone or computer with internet access",
            "A notebook or document app for campaign exercises",
        ],
        "syllabus": [
            "Understanding your audience",
            "Content with a clear purpose",
            "Planning a digital campaign",
            "Measuring and improving your work",
        ],
        "sample": {
            "title": "Give your campaign one clear job",
            "outcome": "Write a campaign objective and choose a useful measurement.",
            "body": [
                "A campaign becomes easier to plan when it has one clear job. Start with a specific audience, a need and an action you want that audience to take.",
                "For a fictional catering business, the audience might be local office managers who need lunch for a small meeting. The action could be requesting a menu and a quote. Content should help them decide whether to take that step.",
                "Choose a measurement that is close to the objective. Likes can show a reaction, but quote requests are more relevant when the goal is enquiries. Review the result, then adjust the message or offer.",
            ],
            "practice": [
                "Choose a fictional business and describe one audience.",
                "Write one sentence that names the audience and desired action.",
                "Draft three headlines and select one measurement.",
            ],
            "checklist": [
                "The audience is specific",
                "The message addresses a real need",
                "There is one clear action",
                "The measurement matches the objective",
            ],
            "recall_question": "How could a post get many likes and still miss the campaign goal?",
            "recall_answer": "People may enjoy the post without taking the intended action. A campaign aimed at enquiries needs to measure relevant enquiries as well as engagement.",
            "tools": "A notebook or a notes app. No paid advertising needed.",
        },
    },
]

HERO_IMAGE = ("digital-skills-hub.webp", 2048, 1473,
              "A learner holding a tablet displaying the word Skills")

ARROW = '<span aria-hidden="true">&rarr;</span>'
BACK = '<span aria-hidden="true">&larr;</span>'


def e(text):
    """Escape course text for HTML."""
    return html.escape(text, quote=True)


def course_page(course):
    return "academy/%s.html" % course["slug"]


def sample_page(course):
    return "academy/%s-sample.html" % course["slug"]


def enquiry(subject):
    return "mailto:%s?subject=%s" % (EMAIL, subject.replace(" ", "%20").replace("&", "%26"))


# ---------------------------------------------------------------------------
# Shared blocks, read from index.html
# ---------------------------------------------------------------------------

def shared_blocks():
    s = open(os.path.join(ROOT, "index.html"), encoding="utf-8").read()
    start = s[s.index("<body>") + len("<body>"):s.index('<main id="main"')]
    end = s[s.index("</main>") + len("</main>"):]
    css = re.search(r'href="(assets/css/style\.css\?v=[^"]+)"', s).group(1)
    # The Academy, not Home, is the current page here.
    start = start.replace('<a class="nav__link is-active" aria-current="page" href="index.html">',
                          '<a class="nav__link" href="index.html">')
    start = start.replace('<a class="nav__link" href="academy.html">',
                          '<a class="nav__link is-active" aria-current="page" href="academy.html">')
    assert 'aria-current="page" href="academy.html"' in start, "Academy link not found in index.html"
    return start, end, css


LOCAL = re.compile(r'^(?!https?:|mailto:|tel:|#|/|data:)')


def prefix_paths(markup, prefix):
    """Point every site-relative href, src and srcset one folder up."""
    if not prefix:
        return markup

    def one(url):
        return prefix + url if LOCAL.match(url) else url

    def attr(m):
        name, value = m.group(1), m.group(2)
        if name == "srcset":
            value = ", ".join(" ".join([one(part.split()[0])] + part.split()[1:])
                              for part in value.split(","))
        else:
            value = one(value)
        return '%s="%s"' % (name, value)

    return re.sub(r'\b(href|src|srcset)="([^"]*)"', attr, markup)


def head(page, title, description, image, jsonld, css, extra_style=""):
    url = SITE_URL + page
    image = SITE_URL + "assets/images/academy/" + image
    return """<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{title}</title>
    <meta name="description" content="{description}">
    <meta name="theme-color" content="#FFFFFF">
    <link rel="canonical" href="{url}">
    <meta property="og:url" content="{url}">
    <meta property="og:site_name" content="Ostento">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{title}">
    <meta property="og:description" content="{description}">
    <meta property="og:image" content="{image}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{title}">
    <meta name="twitter:description" content="{description}">
    <meta name="twitter:image" content="{image}">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/images/ostento-favicon-32.png">
    <link rel="apple-touch-icon" href="assets/images/ostento-favicon-180.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{css}">
    <script type="application/ld+json">
{jsonld}
    </script>
    <noscript><style>
        /* Content fades in from script.js. Without JS it must simply be visible. */
        .reveal {{ opacity: 1; transform: none; }}{extra_style}
    </style></noscript>
</head>
<body>""".format(title=e(title), description=e(description), url=url, image=image,
                 css=css, jsonld=indent_json(jsonld), extra_style=extra_style)


def indent_json(data):
    return "\n".join("    " + line for line in json.dumps(data, indent=4, ensure_ascii=False).splitlines())


def cover(course, eager=False):
    name, w, h = course["cover"]
    return ('<img src="assets/images/academy/{n}" alt="" width="{w}" height="{h}" '
            '{load}decoding="async">').format(n=name, w=w, h=h,
                                               load='' if eager else 'loading="lazy" ')


def course_label(course):
    return "%s &middot; %s" % (e(course["category"]), e(course["level"]))


# ---------------------------------------------------------------------------
# Pages
# ---------------------------------------------------------------------------

def academy_home():
    cards = "\n".join("""                    <article class="course-card reveal">
                        <div class="course-card__media">
                            {cover}
                        </div>
                        <div class="course-card__body">
                            <span class="work-card__tag">{label}</span>
                            <h3><a class="course-card__link" href="{href}">{title}</a></h3>
                            <p>{summary}</p>
                            <p class="course-card__status">Enrolment opening soon</p>
                        </div>
                    </article>""".format(cover=cover(c), label=course_label(c), href=course_page(c),
                                         title=e(c["title"]), summary=e(c["summary"])) for c in COURSES)
    name, w, h, alt = HERO_IMAGE
    first = COURSES[0]
    main = """    <main id="main" class="standalone-main">
        <section class="section academy-hero">
            <div class="container academy-hero__grid">
                <div class="academy-hero__copy">
                    <p class="work-card__tag">Ostento Academy</p>
                    <h1 class="academy-title">Build the skill.<br><em>Make it real.</em></h1>
                    <p class="lede">Learn graphic design, web design and development, and digital marketing through focused lessons and practical work you can do on your phone.</p>
                    <div class="hero__actions">
                        <a class="btn btn--primary btn--lg" href="#courses">Explore the courses</a>
                        <a class="btn btn--secondary btn--lg" href="{sample}">Try a free lesson</a>
                    </div>
                    <p class="form-note">Course outlines and free sample lessons are open now. Full course enrolment opens soon.</p>
                </div>
                <figure class="academy-hero__media">
                    <img src="assets/images/academy/{name}" alt="{alt}" width="{w}" height="{h}" sizes="(max-width: 900px) calc(100vw - 48px), 560px" decoding="async" fetchpriority="high">
                </figure>
            </div>
        </section>

        <section class="section home-section home-section--tint" id="courses" aria-labelledby="academy-courses-title">
            <div class="container">
                <div class="home-head reveal">
                    <h2 class="sec-title" id="academy-courses-title">Three courses to start with</h2>
                    <p class="muted">Each one has a free sample lesson. No account needed.</p>
                </div>
                <div class="course-grid">
{cards}
                </div>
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
                    <a class="btn btn--primary" href="{sample}">Try a free lesson</a>
                    <a class="studio-text-link" href="{ask}">Ask about courses {arrow}</a>
                </div>
            </div>
        </section>
    </main>""".format(sample=sample_page(first), name=name, alt=e(alt), w=w, h=h, cards=cards,
                      ask=enquiry("Ostento Academy course enquiry"), arrow=ARROW)
    jsonld = {
        "@context": "https://schema.org",
        "@type": "ItemList",
        "name": "Ostento Academy courses",
        "url": SITE_URL + "academy.html",
        "itemListElement": [
            {"@type": "ListItem", "position": i + 1, "url": SITE_URL + course_page(c)}
            for i, c in enumerate(COURSES)
        ],
    }
    title = "Ostento Academy | Design, Development & Marketing Courses"
    description = "Learn graphic design, web design and development, and digital marketing with Ostento Academy in Lusaka. Browse the courses and try a free sample lesson."
    return "academy.html", "", title, description, name, jsonld, main, ""


def course(c):
    outcomes = "\n".join("                                <li>%s</li>" % e(x) for x in c["outcomes"])
    needs = "\n".join("                                <li>%s</li>" % e(x) for x in c["requirements"])
    syllabus = "\n".join('                                <li><span aria-hidden="true">%02d</span>%s</li>' % (i + 1, e(x))
                         for i, x in enumerate(c["syllabus"]))
    main = """    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="academy.html#courses">{back} All courses</a>
                <div class="course-layout">
                    <article class="course-detail">
                        <p class="work-card__tag">{label}</p>
                        <h1 class="academy-title">{title}</h1>
                        <p class="lede">{description}</p>
                        <ul class="course-features">
                            <li>Phone-friendly lessons</li>
                            <li>Practical exercises</li>
                            <li>Completion certificate</li>
                        </ul>
                        <section class="course-section reveal" aria-labelledby="outcomes-title">
                            <h2 id="outcomes-title">What you&rsquo;ll work towards</h2>
                            <ul class="studio-service__list">
{outcomes}
                            </ul>
                        </section>
                        <section class="course-section reveal" aria-labelledby="path-title">
                            <h2 id="path-title">Your learning path</h2>
                            <p class="muted">The planned course outline. Full lessons will be available when enrolment opens.</p>
                            <ol class="course-syllabus">
{syllabus}
                            </ol>
                        </section>
                        <section class="course-section reveal" aria-labelledby="needs-title">
                            <h2 id="needs-title">What you&rsquo;ll need</h2>
                            <ul class="studio-service__list">
{needs}
                            </ul>
                        </section>
                    </article>
                    <aside class="course-aside" aria-labelledby="enrol-title">
                        {cover}
                        <div class="course-aside__body">
                            <span class="work-card__tag">Your next step</span>
                            <h2 id="enrol-title">Enrolment opening soon</h2>
                            <p>Look around and try the free sample while we prepare the full course.</p>
                            <a class="btn btn--primary btn--lg" href="{sample}">Try the free sample</a>
                            <a class="btn btn--secondary btn--lg" href="{ask}">Ask about this course</a>
                            <p class="form-note">No account needed for the sample.</p>
                        </div>
                    </aside>
                </div>
            </div>
        </section>
    </main>""".format(back=BACK, label=course_label(c), title=e(c["title"]), description=e(c["description"]),
                      outcomes=outcomes, syllabus=syllabus, needs=needs, cover=cover(c, eager=True),
                      sample=sample_page(c), ask=enquiry("Ostento Academy: " + c["title"]))
    jsonld = {
        "@context": "https://schema.org",
        "@type": "Course",
        "@id": SITE_URL + course_page(c) + "#course",
        "name": c["title"],
        "description": c["description"],
        "url": SITE_URL + course_page(c),
        "image": SITE_URL + "assets/images/academy/" + c["cover"][0],
        "educationalLevel": c["level"],
        "inLanguage": "en",
        "teaches": c["outcomes"],
        "provider": {"@id": ORG},
    }
    title = "%s Course | Ostento Academy, Lusaka" % c["title"]
    description = "%s %s Try a free sample lesson, no account needed." % (c["summary"], c["description"].split(". ")[0] + ".")
    return course_page(c), "../", title, description, c["cover"][0], jsonld, main, ""


def sample(c):
    s = c["sample"]
    body = "\n".join("                            <p>%s</p>" % e(p) for p in s["body"])
    practice = "\n".join("                                <li>%s</li>" % e(x) for x in s["practice"])
    checks = "\n".join('                                <label><input type="checkbox"><span>%s</span></label>' % e(x)
                       for x in s["checklist"])
    main = """    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="{course_href}">{back} {course_title}</a>
                <p class="lesson-banner">Free sample lesson. Explore it without creating an account.</p>
                <div class="lesson-layout">
                    <article class="lesson-detail">
                        <p class="work-card__tag">A taste of the course</p>
                        <h1 class="academy-title">{title}</h1>
                        <p class="lede">{outcome}</p>
                        <div class="proof-tabs" role="tablist" aria-label="Lesson activities">
                            <button class="proof-tab" type="button" role="tab" id="tab-learn" aria-controls="panel-learn" aria-selected="true">Learn</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-practise" aria-controls="panel-practise" aria-selected="false" tabindex="-1">Practise</button>
                            <button class="proof-tab" type="button" role="tab" id="tab-recall" aria-controls="panel-recall" aria-selected="false" tabindex="-1">Recall</button>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-learn" role="tabpanel" aria-labelledby="tab-learn" tabindex="0">
                            <h2 class="proof-panel__title">Learn</h2>
{body}
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-practise" role="tabpanel" aria-labelledby="tab-practise" tabindex="0" hidden>
                            <h2>Put the idea to work.</h2>
                            <ol class="lesson-practice">
{practice}
                            </ol>
                            <fieldset class="lesson-checks">
                                <legend>Check your work</legend>
{checks}
                            </fieldset>
                            <p class="form-note">This is a free sample. Your ticks are for practice and are not saved.</p>
                        </div>
                        <div class="proof-panel lesson-panel" id="panel-recall" role="tabpanel" aria-labelledby="tab-recall" tabindex="0" hidden>
                            <h2>{question}</h2>
                            <p class="muted">Try answering without looking at the lesson. Your answer stays on this page and is not sent anywhere.</p>
                            <div class="field">
                                <label for="recall">Your answer</label>
                                <textarea id="recall" placeholder="Explain the idea in your own words"></textarea>
                            </div>
                            <button class="btn btn--secondary" type="button" aria-expanded="false" aria-controls="recall-answer" data-toggle-reveal="Hide the explanation">Compare with an explanation</button>
                            <div class="lesson-answer" id="recall-answer" hidden>
                                <p>{answer}</p>
                            </div>
                        </div>
                        <p class="lesson-next"><a class="arrow-link" href="{course_href}">Explore the full course {arrow}</a></p>
                    </article>
                    <aside class="lesson-aside">
                        <div class="panel">
                            <h2>Give this idea a little space.</h2>
                            <ol>
                                <li>Read once with your attention on the main idea.</li>
                                <li>Try the exercise before looking for more examples.</li>
                                <li>Use Recall to explain it in your own words.</li>
                                <li>Tomorrow, revisit your work and improve one thing.</li>
                            </ol>
                        </div>
                        <div class="panel">
                            <h2>What you&rsquo;ll need</h2>
                            <p>{tools}</p>
                        </div>
                    </aside>
                </div>
            </div>
        </section>
    </main>""".format(course_href=course_page(c), back=BACK, course_title=e(c["title"]), title=e(s["title"]),
                      outcome=e(s["outcome"]), body=body, practice=practice, checks=checks,
                      question=e(s["recall_question"]), answer=e(s["recall_answer"]), tools=e(s["tools"]),
                      arrow=ARROW)
    jsonld = {
        "@context": "https://schema.org",
        "@type": "LearningResource",
        "name": s["title"],
        "description": s["outcome"],
        "url": SITE_URL + sample_page(c),
        "learningResourceType": "Sample lesson",
        "isAccessibleForFree": True,
        "inLanguage": "en",
        "isPartOf": {"@id": SITE_URL + course_page(c) + "#course"},
        "provider": {"@id": ORG},
    }
    title = "Free %s Lesson: %s | Ostento Academy" % (c["title"], s["title"])
    description = "Free sample lesson from the Ostento Academy %s course. %s No account needed." % (c["title"], s["outcome"])
    # Without JS the tabs cannot switch, so every activity is shown in turn.
    extra = """
        .proof-panel[hidden], .lesson-answer[hidden] { display: block !important; }
        .proof-panel + .proof-panel { margin-top: var(--sp-6); }
        .proof-panel__title { display: block; }
        .proof-tabs, [data-toggle-reveal] { display: none; }"""
    return sample_page(c), "../", title, description, c["cover"][0], jsonld, main, extra


def write(page, prefix, title, description, image, jsonld, main, extra, blocks):
    start, end, css = blocks
    doc = head(page, title, description, image, jsonld, css, extra) + start + main + end
    doc = prefix_paths(doc, prefix)
    path = os.path.join(ROOT, page)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write(doc)


def write_php_layout(blocks):
    """Write academy/lib/layout.php, the shell the PHP account pages render in.

    Same header and footer as every other page. Account pages are private, so
    the head carries noindex and no canonical or share tags."""
    start, end, css = blocks
    head_html = """<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($title) ?> | Ostento Academy</title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#FFFFFF">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/images/ostento-favicon-32.png">
    <link rel="apple-touch-icon" href="assets/images/ostento-favicon-180.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="%s">
    <noscript><style>
        .reveal { opacity: 1; transform: none; }
        [data-needs-js] { display: none !important; }
    </style></noscript>
</head>
<body>""" % css
    before_body_end, after = end.rsplit("</body>", 1)
    shell_start = prefix_paths(head_html + start, "../")
    shell_end = prefix_paths(before_body_end, "../")
    php = ("<?php\n"
           "// Generated by tools/academy.py from index.html. Do not edit by hand:\n"
           "// change index.html or the script, then run python3 tools/academy.py.\n"
           "declare(strict_types=1);\n\n"
           "function academy_page_start(string $title): void\n{\n?>\n"
           + shell_start +
           "\n<?php\n}\n\n"
           "/** @param string[] $scripts paths relative to the site root, e.g. assets/js/x.js */\n"
           "function academy_page_end(array $scripts = []): void\n{\n?>\n"
           + shell_end +
           "<?php foreach ($scripts as $src): ?>\n"
           '    <script src="../<?= h($src) ?>" defer></script>\n'
           "<?php endforeach; ?>\n"
           "</body>" + after.rstrip("\n") + "\n<?php\n}\n")
    assert "<?xml" not in php
    path = os.path.join(ROOT, "academy", "lib", "layout.php")
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write(php)


PAGES = ["academy.html"] + [p for c in COURSES for p in (course_page(c), sample_page(c))]

if __name__ == "__main__":
    blocks = shared_blocks()
    write(*academy_home(), blocks)
    for c in COURSES:
        write(*course(c), blocks)
        write(*sample(c), blocks)
    write_php_layout(blocks)
    print("Wrote %d Academy pages and academy/lib/layout.php. Now run: python3 tools/seo.py" % len(PAGES))
