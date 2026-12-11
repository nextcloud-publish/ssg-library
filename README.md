# ssg-library

CommonMark-based static site generator for Nextcloud Collectives page exports.

A standalone PHP library that turns a Collectives export — a directory tree of
Markdown files — into a static HTML site. It's a port of the layout/rendering
logic from the Collectives SSG microservice, with the HTTP/payload plumbing
stripped out: everything is read straight off disk, so it can be iterated on
locally.

## Requirements

- PHP >= 8.4
- ext-json, ext-mbstring

## Installation

```sh
composer install
```

## Usage

### Command line

For quick local iteration, `bin/build-site.php` builds a site straight from
the terminal:

```sh
bin/build-site.php <pages-dir> <out-dir> [site-title] [layout] [theme]
```

`[layout]` is `wiki` (default) or `topnav`, `[theme]` one of `greyscale`
(default), `blue`, `red`, `green`, `orange`, `pink`, `rainbow` or
`high-contrast` — see
[Render options](#render-options).

Try it against the sample export in `examples/pages`:

```sh
bin/build-site.php examples/pages examples/output "Sample Site" wiki rainbow
```

Then serve it with PHP's built-in server rather than opening the file
directly, since relative links (`../style.css`, sub-pages, attachments) expect
to be resolved by a webserver:

```sh
php -S 0.0.0.0:8090 -t examples/output
```

Of course, you can simply chain it in a one-liner:

```sh
bin/build-site.php examples/pages examples/output "Sample Site" wiki rainbow && php -S 0.0.0.0:8090 -t examples/output

```

and open `http://localhost:8090/` in a browser. `examples/output/` is
gitignored, so re-running the command is always safe.

### As a library

```php
use SsgLab\SiteBuilder;

$builder = new SiteBuilder();
$pageCount = $builder->build($pagesDir, $outDir, siteTitle: 'My Collective', renderOptions: [
    'layout' => 'topnav',
    'theme' => 'rainbow',
]);
```

`build()` returns the number of rendered pages. It throws a `RuntimeException`
if `$pagesDir` doesn't exist or contains no `.md` files, and an
`InvalidArgumentException` if `$renderOptions` is neither `null` nor a JSON
object — read first, before `$pagesDir` is looked at and before anything is
written. An unknown *key* or *value* inside that object is not an error: it
falls back to the default, see below.

## Architecture

The library is a single pass over a directory tree. `SiteBuilder` owns the
file-system side (what becomes a page, where it is written, what links it),
`MarkdownConverter` owns the Markdown-to-HTML side; nothing else holds state
between pages.

`build()` walks the export twice:

```
build($pagesDir, $outDir, $siteTitle, $renderOptions)
│
├── scanTree()          the whole export  →  a PageNode tree, held in memory
│
└── renderDirectory()   recursing the export again, once per page:
    │
    ├── InputSanitizer       the .md file's raw bytes  →  well-formed UTF-8
    ├── MarkdownConverter    that text                 →  safe HTML
    └── writePage()          that HTML + the PageNode tree
                             →  $outDir/<slugs>/index.html
```

The first walk exists because the second one can't see far enough: while
rendering a page, the recursion only knows the folder it is in, but that
page's navigation has to link pages elsewhere in the site. So the tree is
scanned in full first, and every page is written against it.

`MarkdownConverter` is itself a chain, run once per page:

```
Markdown  →  CalloutPreprocessor  →  MultilineTablePreprocessor
          →  league/commonmark (+ NonImageEmbedRewriter, FencedCodeRenderer)
          →  HTMLPurifier  ←  the security boundary
          →  HTML
```

### Input tree → output tree

A Collectives export maps onto the output like this:

| In the export                | In the output                   |
| ---------------------------- | ------------------------------- |
| folder + its `Readme.md`     | `<folder>/index.html`           |
| plain `.md` next to a Readme | `<folder>/<name>/index.html`    |
| `.attachments.<id>/`         | `<folder>/.attachments.<id>/`   |

Three rules keep that mapping total and unambiguous, all of them in
`readEntries()`:

- Names and extensions match case-insensitively — `README.md` is a Readme,
  `Notes.MD` is a leaf page.
- Dot-prefixed entries are skipped, and only regular files and real
  directories are read: symlinks, FIFOs, devices and sockets are ignored, so
  nothing outside `$pagesDir` is read or published. `$pagesDir` itself may be a
  symlink.
- Where a leaf and a folder of one parent would claim the same name, the
  folder keeps it and the leaf is numbered off it (`Cats.md` beside `Cats/`
  renders as `Cats-2/`), so neither overwrites the other.

Only attachments of an allowlisted type are published: images, PDF, office
documents, text, audio/video and archives. Every other type — including HTML,
SVG and scripts — is left out, since the output is served from the published
site's origin, where a file the browser renders as a document or runs as
script would run with the site's privileges. The full list is
`ATTACHMENT_EXTENSIONS` in `src/SiteBuilder.php`.

Because a leaf page renders one directory below the folder its attachments
live in, its attachment links get an extra `../` — applied inside
HTMLPurifier by `AttachmentPathFilter`, so it rewrites real URLs only, never
text that merely looks like one.

### Paths and slugs

Both walks go through `readEntries()`, which is what keeps the navigation and
the written pages agreeing on slugs.

Rendering recurses with `$path` — the slugs from the site root down to
the page being written. Its length is the page's depth, giving the relative
prefix (`../` repeated) for every asset and link; the slugs themselves locate
the page in the tree, for marking the current entry and finding its children.
Every navigation href goes through `url()`, which percent-encodes slugs before
HTML-escaping them: page names are directory names off disk and can contain
anything the filesystem allows.

### Markdown conversion

`MarkdownConverter::toHtml()` runs league/commonmark with `html_input: allow`
and `allow_unsafe_links: false`, then pipes the result through HTMLPurifier.
Purification is the actual XSS boundary, not CommonMark's escaping — and it
runs once over the *final* combined HTML, so everything the preprocessors and
custom renderers generate passes through it too.

| Component                     | Stage              | Does                                                                        |
| ----------------------------- | ------------------ | --------------------------------------------------------------------------- |
| `InputSanitizer`              | before parsing     | Byte hygiene: BOM, null bytes, CRLF/CR → LF, invalid UTF-8                   |
| `CalloutPreprocessor`         | before parsing     | Nextcloud Text's `::: info` containers → callout `<div>`s                   |
| `MultilineTablePreprocessor`  | before parsing     | MultiMarkdown multiline tables (as Nextcloud Text emits them) → HTML tables |
| `FencedCodeRenderer`          | rendering          | Server-side syntax highlighting with `hljs-*` classes, silent fallback      |
| `NonImageEmbedRewriter`       | parsed AST         | `![report.pdf](…)` embeds of non-images → links                             |
| HTMLPurifier                  | after conversion   | Strips scripts, event handlers, unsafe URLs; applies the URI filters        |

Both preprocessors render cell/body content by recursing through the same
converter, then splice the resulting HTML back into the Markdown stream.
`NonImageEmbedRewriter` works on the AST rather than the source, so image
syntax inside code spans and fenced blocks is untouched; it is deliberately
biased toward leaving things as images, skipping `data:` URIs and URLs with
nothing extension-shaped in their last path segment.

### Assets

`src/style.css`, `src/theme.js` and `src/nav.js` are copied verbatim into the
output root on every build, alongside the selected theme's stylesheet as
`theme.css` and the selected layout's as `layout.css`. Pages link them by the
same `../`-repeated relative paths as everything else, so the filenames are
fixed and nothing has to be threaded through the rendering recursion.

The three stylesheets are linked in this order, each winning over the one
before it on ties:

- `style.css` holds every design token at its default (`light-dark()` color
  pairs, typography, `--header-height`) plus the chrome and prose rules every
  page shares.
- `src/themes/*.css` — the `theme` option — overrides colors and typography
  and nothing else. It changes no markup: the same pages render under any of
  them.
- `src/layouts/{wiki,topnav}.css` — the `layout` option — says where the
  navigation sits and how it looks, in terms of those tokens. Last, so a
  layout can claim a structural token (`topnav` its taller `--header-height`)
  whatever the theme had to say about it.
- `theme.js` owns `data-theme` on `<html>` — the light/dark toggle, unrelated
  to the `theme` option above and working the same under all of them.
- `nav.js` owns `data-nav` — the narrow-screen drawer. It knows nothing about
  either layout: it finds the drawer by `id="site-nav"`, and if that or the
  toggle is missing it removes `data-nav` again rather than leave a navigation
  hidden with nothing to open it.

Both scripts load blocking in `<head>`, because the stylesheets key off their
attributes before the first paint, and every rule that hides a drawer hangs
off its attribute *being present* — which is the no-JS fallback: without a
script to open it, the navigation stays on the page as a plain band and the
toggle stays hidden.

## Render options

`$renderOptions` is optional and defaults to `null`. It takes the value as
decoded from JSON, unchecked by the caller: `null`, or a JSON object of the
keys below, decoded with `assoc: true` so it arrives as an associative array
(an empty object decodes to `[]`, so `[]` is accepted as well).

| Key      | Type   | Default     | Values                                                                            |
| -------- | ------ | ----------- | --------------------------------------------------------------------------------- |
| `layout` | string | `wiki`      | `wiki` or `topnav`                                                                |
| `theme`  | string | `greyscale` | `greyscale`, `blue`, `red`, `green`, `orange`, `pink`, `rainbow`, `high-contrast` |

The two are independent — any theme under either layout — because they answer
different questions: `layout` is **where things sit**, `theme` is **what they
look like**.

Values are read leniently. Case, surrounding whitespace and the separator
between two words say nothing about which value is meant, so `"High Contrast"`
and `"high_contrast"` both select `high-contrast`. An unknown key is ignored,
and a value outside the list above — or one that isn't a string at all — falls
back to that key's default: render options say how a site should look, and no
way of looking is worth not publishing it over.

The one thing that still throws an `InvalidArgumentException` is
`$renderOptions` not being a JSON object in the first place (a string, a list,
or an object decoded without `assoc: true`), which is the calling code passing
the wrong argument rather than a request asking for something unknown.

### `layout`

Picks which `src/layouts/*.css` is copied out as `layout.css`, and which
navigation `SiteBuilder` writes into the page. Prose, the light/dark toggle,
the drawer script and the content around a page's body — the way back up a
level, the dividers, the prev/next links in the tree's reading order — are the
same under both.

- **`wiki`** puts the site's whole page tree in a sidebar, identical on every
  page, with the current page marked `aria-current="page"`. Output grows with
  the square of the page count — roughly 180 KB for 50 pages, 2 MB for 200,
  16 MB for 600 — so it is worth a thought before pointing it at a large
  export. Build time stays well under a second throughout.
- **`topnav`** is a navbar carrying one level at a time: the current page's
  siblings in the primary bar, its own children in a second bar below. At the
  deepest level, where there are no children, the pair shifts up one level
  instead. Output grows linearly.

Below their breakpoint (60rem for `wiki`, 40rem for `topnav`) both navigations
become a drawer, opened from a button in the site header and closed by that
button, the dimmed page behind it, or <kbd>Esc</kbd>. Neither layout repeats a
page's sub-pages as a list in the page body — the navigation already links
them.

### `theme`

Picks which `src/themes/*.css` is copied out as `theme.css`: colors and
typography, as overrides of the tokens in `style.css`. A theme changes no
markup at all, so the same build renders identically under any of them but for
its palette.

- **`greyscale`** has no color: the page is carried by weight, size and
  spacing, and links lean on their underline.
- **`blue`**, **`red`**, **`green`**, **`orange`** and **`pink`** tint the
  whole page — backs, borders and accent together — rather than setting one
  accent on a neutral page.
- **`rainbow`** keeps the page near-neutral and hands out seven real hues
  instead: each of the site's top-level pages, and every page below it, is
  drawn in its own.
- **`high-contrast`** is black on white and white on black, with every token
  pushed to the edges and no color anywhere: links thickly underlined rather
  than tinted, a wider focus ring, headings set in the sans face with weight
  instead of a serif, code highlighted by weight rather than by hue.

Each top-level page of the site carries a `data-section` ordinal — on its own
navigation link and on the `<body>` of every page below it — which the theme
turns into one of seven `--hue-N` colors and the layout paints the page title
and that section's navigation entry with. A theme that doesn't hand out hues
of its own gets a tonal ramp off its accent, so sections stay distinguishable
without it having to pick seven colors; `rainbow` is the one theme where that
says something at a glance, and under `high-contrast` the ramp collapses into
the single color that theme has.

## Security model

Sanitization is split across two pipeline stages, by what kind of problem each
one solves:

- **`InputSanitizer`** runs *before* Markdown parsing, on the raw bytes read
  off disk. It handles encoding and byte-level hygiene — a BOM, null bytes,
  CRLF/CR normalization, invalid UTF-8 — problems that have nothing to do with
  HTML, just making sure the string is well-formed text before CommonMark sees
  it. It is small and dependency-free, reusable anywhere raw file content is
  read.
- **HTMLPurifier** (inside `MarkdownConverter`) runs *after* Markdown→HTML
  conversion, on the generated HTML. It's the XSS boundary: `<script>` tags,
  event handler attributes, `javascript:` URLs. It is needed specifically
  because `MarkdownConverter` sets `html_input: allow`, letting raw HTML in
  the Markdown source pass straight through CommonMark untouched. Its config
  is tightly coupled to that output — the task-list `<input>` allowlist, the
  callout `data-callout` attribute — so it lives there rather than standing on
  its own.

Two URI filters run inside the purifier:

- `RootRelativeResourceFilter` rejects embedded resources (`<img src>`, CSS
  `url()`) addressed by an absolute path such as `/x`. Together with
  HTMLPurifier's `URI.DisableExternalResources`, this means embeds load from
  the site itself only, so a page can't make its visitors fetch from
  elsewhere. Links are kept; external ones get `rel="nofollow"`.
- `AttachmentPathFilter` applies the leaf page's `../` prefix described above.

The library sets no Content-Security-Policy: the web server serving the output
should send one as a response header, so it also covers attachments opened
directly. Scripts from the site's own origin are enough (`theme.js` and
`nav.js` are the only ones), images and media from the site only, and inline
styles are needed for the `style` attributes HTMLPurifier keeps.

## Testing

```sh
vendor/bin/phpunit
```

Run a single test:

```sh
vendor/bin/phpunit --filter testMethodName tests/MarkdownConverterTest.php
```

Static analysis, PHPStan at level 10:

```sh
vendor/bin/phpstan analyse
```

Code style, PSR-12, checked and fixed with PHP-CS-Fixer:

```sh
vendor/bin/php-cs-fixer check --diff
vendor/bin/php-cs-fixer fix
```

[pre-commit](https://pre-commit.com) runs the tests, PHPStan and the style
check, plus `composer validate`, `composer audit`, `php -l` and gitleaks, on
every commit. Set it up once:

```sh
pre-commit install
```

CI runs the same checks on every pull request, and the tests on PHP 8.4 and
8.5, each with the lowest and the highest dependency versions `composer.json`
allows.

## Releases

A release is a tag like `1.2.3`, without a leading `v`, on `main`:

1. In the release PR, turn `## [Unreleased]` in `CHANGELOG.md` into a version
   section and add its link at the bottom.
2. After the merge, tag `main` and push the tag:

   ```sh
   git tag -a 1.2.3
   git push origin 1.2.3
   ```

CI then creates the GitHub release with that CHANGELOG section as its notes.
It fails, and creates nothing, if the tag is not on `main` or `CHANGELOG.md`
has no section or link for it. Composer reads the version from the tag.

## License

AGPL-3.0-or-later
