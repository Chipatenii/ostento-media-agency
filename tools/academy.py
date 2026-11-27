#!/usr/bin/env python3
"""Build the page shell for the Academy's PHP pages.

Run from the project root after changing the site header or footer:

    python3 tools/academy.py

Course content is not here: courses, lessons and the free samples live in the
Academy database and are edited in the admin console at /academy/admin/.

This script only writes academy/lib/layout.php, which wraps every Academy
page (public course pages, the student account pages and the admin console)
in the same header, footer, cookie banner and scripts as the rest of the site.
They are copied from index.html each time, so the Academy never drifts from
the other pages. Edit those blocks in index.html, then re-run this script.
"""

import os
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def shared_blocks():
    s = open(os.path.join(ROOT, "index.html"), encoding="utf-8").read()
    start = s[s.index("<body>") + len("<body>"):s.index('<main id="main"')]
    end = s[s.index("</main>") + len("</main>"):]
    css = re.search(r'href="(assets/css/style\.css\?v=[^"]+)"', s).group(1)
    # The Academy, not Home, is the current page in this shell.
    start = start.replace('<a class="nav__link is-active" aria-current="page" href="index.html">',
                          '<a class="nav__link" href="index.html">')
    start = start.replace('<a class="nav__link" href="academy.html">',
                          '<a class="nav__link is-active" aria-current="page" href="academy.html">')
    assert 'aria-current="page" href="academy.html"' in start, "Academy link not found in index.html"
    return start, end, css


# Leaves absolute addresses and PHP output (<?= ... ?>) alone.
LOCAL = re.compile(r'^(?!https?:|mailto:|tel:|#|/|data:|<\?)')


def root_relative(markup):
    """Academy pages are served at several depths (/academy.html,
    /academy/x.html, /academy/admin/), so every site link starts at the root."""
    def one(url):
        return "/" + url if LOCAL.match(url) else url

    def attr(m):
        name, value = m.group(1), m.group(2)
        if name == "srcset":
            value = ", ".join(" ".join([one(part.split()[0])] + part.split()[1:]) for part in value.split(","))
        else:
            value = one(value)
        return '%s="%s"' % (name, value)

    return re.sub(r'\b(href|src|srcset)="([^"]*)"', attr, markup)


HEAD = """<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($page['title']) ?></title>
<?php if (!empty($page['description'])): ?>
    <meta name="description" content="<?= h($page['description']) ?>">
<?php endif; ?>
<?php if (!empty($page['canonical'])): ?>
    <link rel="canonical" href="<?= h($page['canonical']) ?>">
    <meta property="og:url" content="<?= h($page['canonical']) ?>">
    <meta property="og:site_name" content="Ostento">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= h($page['title']) ?>">
    <meta property="og:description" content="<?= h($page['description'] ?? '') ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= h($page['title']) ?>">
    <meta name="twitter:description" content="<?= h($page['description'] ?? '') ?>">
<?php if (!empty($page['image'])): ?>
    <meta property="og:image" content="<?= h($page['image']) ?>">
    <meta name="twitter:image" content="<?= h($page['image']) ?>">
<?php endif; ?>
<?php else: ?>
    <meta name="robots" content="noindex, nofollow">
<?php endif; ?>
    <meta name="theme-color" content="#FFFFFF">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/images/ostento-favicon-32.png">
    <link rel="apple-touch-icon" href="assets/images/ostento-favicon-180.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="%(css)s">
<?php if (!empty($page['jsonld'])): ?>
    <script type="application/ld+json"><?= json_encode($page['jsonld'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>
    <noscript><style>
        /* Content fades in from script.js. Without JS it must simply be visible. */
        .reveal { opacity: 1; transform: none; }
        [data-needs-js] { display: none !important; }<?= $page['noscript_css'] ?? '' ?>
    </style></noscript>
</head>
<body>"""


def write_php_layout():
    start, end, css = shared_blocks()
    before_body_end, after = end.rsplit("</body>", 1)
    head = root_relative(HEAD % {"css": css})
    head_only = head[:head.rindex("<body>")].rstrip()
    script = re.search(r'src="(assets/js/script\.js\?v=[^"]+)"', end).group(1)
    # The Academy's own bar (academy/lib/ui.php) sits under the site header.
    shell_start = "<body>" + root_relative(start).rstrip() + "\n<?php academy_bar($page); ?>\n    "
    shell_end = root_relative(before_body_end)
    php = ("<?php\n"
           "// Generated by tools/academy.py from index.html. Do not edit by hand:\n"
           "// change index.html or the script, then run python3 tools/academy.py.\n"
           "declare(strict_types=1);\n\n"
           "/** The site's script, for the student portal and admin console shells (lib/shell.php). */\n"
           "const ACADEMY_SITE_SCRIPT = '/" + script + "';\n\n"
           "/** <!DOCTYPE> to </head>, shared by every Academy page and shell. */\n"
           "function academy_head(array $page): void\n{\n?>\n"
           + head_only +
           "\n<?php\n}\n\n"
           "/**\n"
           " * @param array{title:string,description?:string,canonical?:string,image?:string,\n"
           " *   jsonld?:array,noscript_css?:string,section?:string,student?:array} $page\n"
           " *   With no canonical the page is noindex. section marks the Academy bar link;\n"
           " *   student (private pages only) shows the bar signed in.\n"
           " */\n"
           "function academy_page_start(array $page): void\n{\n    academy_head($page);\n?>\n"
           + shell_start +
           "\n<?php\n}\n\n"
           "/** @param string[] $scripts paths from the site root, e.g. assets/js/x.js */\n"
           "function academy_page_end(array $scripts = []): void\n{\n?>\n"
           + shell_end +
           "<?php foreach ($scripts as $src): ?>\n"
           '    <script src="/<?= h($src) ?>" defer></script>\n'
           "<?php endforeach; ?>\n"
           "</body>" + after.rstrip("\n") + "\n<?php\n}\n")
    path = os.path.join(ROOT, "academy", "lib", "layout.php")
    with open(path, "w", encoding="utf-8", newline="\n") as f:
        f.write(php)


if __name__ == "__main__":
    write_php_layout()
    print("Wrote academy/lib/layout.php")
