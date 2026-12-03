# 13 — Layouts and anchors

RZ-27. One layout per site, and named **anchors** that pages and components push markup into.
It replaces the habit of splitting a page shell into `head.tpl` and `foot.tpl` and of
special-casing "this page needs that script" in the footer.

Code: `src/library/Razy/View/Anchors.php`, `Template::renderPage()`, `Controller::render()`,
`src/plugins/Template/function.anchor.php`, `function.push.php`.

## 1. The layout

Set the site layout in `dist.php`:

```php
'layout' => 'site',            // = @layout/site.tpl in the dist's layout folder
// or 'layout' => '@layout/app/shell.tpl'
```

The layout is an ordinary template. It prints anchors where markup goes, and the page itself at
the reserved anchor `content`:

```html
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>{$title}</title>
  {@anchor name="head.meta"}
  {@anchor name="head.styles"}
  {@importmap}
</head>
<body>
  {@anchor name="content"}
  {@anchor name="body.overlays"}
  {@anchor name="body.scripts"}
</body>
</html>
```

Render a page into it from a controller:

```php
$this->render('members', ['rows' => $rows]);   // module view/members.tpl
```

`render()` loads the view as `loadTemplate()` does, assigns the values, renders the page, and then
renders the layout around it. Without a `'layout'` the page is printed alone. Values for the layout
itself (`title`, …) go on the global template scope (`$this->getTemplate()->assign(...)`).
`loadTemplate()`, `queue()` and `view()` work as before.

## 2. Pushing to an anchor

```html
{@push to="head.styles" key="members-css"}<link rel="stylesheet" href="{@asset file='css/members.css'}">{/push}
{@push to="body.scripts" order=10}<script type="module" src="{@asset file='js/members.js'}"></script>{/push}
{@if $canEdit}
  {@push to="body.overlays" key="add-member"}<rui-dialog id="add-member">…</rui-dialog>{/push}
{/if}
```

- **Prints nothing where it stands.** The body is rendered with the current values and added to the
  anchor.
- **Conditional.** A `{@push}` inside a false `{@if}` branch never runs (since RZ-30, only the chosen
  branch is expanded).
- **Dedupe.** A second push with the same `key` is dropped. Without a key, the first `src` / `href`
  in the markup is the key, else the markup itself. A stylesheet that ten components push prints
  once.
- **Order.** Lower `order` first; equal orders keep push order.
- **Anywhere in the response.** Anchors are filled when the outermost render finishes
  (`Source::output()`, `outputQueued()`, `render()`), so a `head.styles` anchor printed before
  the page body still receives the body's pushes. This also works with the older
  `INCLUDE BLOCK: @layout/head.tpl` style and with queued sections.
- **Printed twice.** If an anchor is printed twice, its content goes to the first one.

## 3. CSP and the importmap

- Every `<script>` and `<link rel="modulepreload">` that enters through a push gets
  `nonce="…"` with this request's CSP nonce (unless it already has one).
- An **inline** script cannot be pushed, except `type="importmap"` and
  `type="application/json"` (data). Load code with `src`.
- `{@importmap}` prints once per response; a second one prints nothing. Put it in the layout.

## 4. Markers and safety

`{@anchor}` prints a placeholder comment with a random token made for each response
(`<!--rz-anchor:<token>:<name>-->`). Only that exact token is replaced. Markup that only looks like
a marker, such as user content or a cached fragment from another response, stays literal text.
The anchors are reset at the start of every request, including each request a long-lived worker
serves, so nothing carries over.

Content pushed to an anchor that no template printed is not shown.
`$this->getTemplate()->anchors()->unresolved()` lists such anchors (for example, a component that
pushes to `body.overlays` on a site whose layout has no such anchor).

## 5. Includes and blocks inside a function tag (RZ-26, 1148)

```html
<div class="shell">
{@if !$hide_rail='1'}
    <aside class="rail">
        <!-- INCLUDE BLOCK: @layout/side/a.tpl -->
        <!-- INCLUDE BLOCK: @layout/side/b.tpl -->
    </aside>
{/if}
</div>
```

Blocks (`START` / `END`, `TEMPLATE`, `WRAPPER`, `RECURSION`, `USE`) and `INCLUDE BLOCK` lines are
resolved while the file is **parsed**, before any `{@if}` runs. Inside an open function tag:

- **An include** joins the enclosed text, as if its lines were written in place. Inside `{@if}` it
  renders only when the branch is taken (also in `{@else}` and nested `{@if}`s); inside `{@each}` it
  repeats per item. It is still resolved at parse time, also in a branch that is not taken: a missing
  file throws there in strict mode (the default); with dist.php `'templates' => ['strict_include' =>
  false]` it is skipped with an `E_USER_DEPRECATED` notice, as for any include (RZ-11).
- **A block** may sit inside `{@if}`, directly or in an included file. It is parsed as usual
  (`newBlock()` works whatever the condition) and its entities print where it stands only when that
  branch is taken. They print in template order with the text around them, so a `{@push}` in the block
  registers after the pushes written before it and before the ones written after it (for one `key`, the
  first push in template order wins).

The two immediate branches of one if can each define a START block with the same name, including
in separate includes. Create and assign the entities once by that name. The selected branch supplies
their markup on each render. This also applies to nested blocks. For example, if only the false arm
defines `leaf` inside `row/detail`, call `newBlock('row')->newBlock('detail')->newBlock('leaf')`
before choosing an arm. The leaf renders only in the false arm. A second declaration in the same
branch or in a separate if still raises a duplicate block error. When a child block uses
`USE row BLOCK: copy` to refer to a paired `row` in its parent's scope, `copy` renders the true-arm
definition regardless of the condition.

Under paired definitions, a child can be a START in one arm and a WRAPPER with a same-named
inner START in the other. Create the child entities once by name. The wrapped arm encloses the
entities in its wrapper markup, and the direct arm renders them in place. Set defaults with
`getBlock($name)->assign(...)` on the paired parent in either declaration order. The wrapper's own
markup and both START bodies can read those defaults. For example, assign `cls` there to populate
`<div class="{$cls}">` on the wrapper. Entity assignments still apply to each START instance.
Use distinct child names when one arm declares a block and the other uses a RECURSION reference.

A bare `{@else}` may span multiple lines and contain whitespace and `{# … }` template comments
before its closing brace. Close the comment and then close the divider with a separate brace.
A comment ends at its first `}`. If that brace is part of `{/if}` inside the comment, the enclosing
if still needs its own `{/if}`. Both can appear on the same line:

```html
{@if $ready}Ready{@else
{# Example closing tag:
{/if} }Waiting{/if}
```

Finish the divider before a block or INCLUDE directive. A bare `{@else}` in a child block raises
a parse error if it would split an if opened outside the block, even when the opener and closing
brace are on separate lines. Inside `{@each}` in that child block, a bare `{@else}` prints as text
when the loop is the nearest enclosing tag.

The included text joins the enclosing text, so an included file can close or split an outer `{@if}`
without an error. Keep includes balanced: open and close their own tags in the same file. An
unbalanced include can change the meaning of the template around it.

```html
{@if $show}<!-- INCLUDE BLOCK: @layout/panel.tpl -->{/if}
<!-- Unbalanced panel.tpl: --><p>Panel</p>{/if}
<!-- Balanced panel.tpl: -->{@if $details}<p>Details</p>{/if}
```

Before RZ-26 the include always printed and the `{/if}` was dropped; RZ-27 made every such line a
parse error; 1148 gives them the meaning above. What cannot work stays a `TemplateException` that
names the line of the block comment and the line of the open tag:

| Template | Why it fails |
|---|---|
| A block inside `{@each}`, `{@repeat}` or `{@push}` | they repeat or move their body; move the block outside, or include a file with no blocks |
| A block whose text closes an outer if or uses a bare `{@else}` to split it | a block must open and close in one branch |
| `END BLOCK` while a tag opened in that block is open | close the tag first |
| An open tag around an include or a block that is never closed | close it |
| Two block definitions with the same name, outside the paired START case above | names are unique per parent. The same `RECURSION` in both branches is fine |
| A closer that crosses an open tag, such as `{/if}` while an inner `{@each}` is open | close tags innermost-first. This applies around plain text too |
| A `START BLOCK` with no `END BLOCK` before the end of the file | add it (before, PHP failed with an `Error`) |

```
'START BLOCK: row' at …/page.tpl:3 is inside {@each} opened at …/page.tpl:2. Only {@if} can wrap a block: …
```

Only tags whose plugin encloses content count (`{@if}`, `{@push}`, `{@repeat}`, …). An unknown opener
`{@tag}` prints as text and takes no arguments. Recognized tags later in the text still take effect.
A `{/name}` inside a quoted argument (`{@def "x" "{/if}"}`) is part
of its argument and closes nothing. This applies after an escaped quote and across line breaks.
Finish the function tag before a block or INCLUDE directive. Inside a child block, a template comment
between a bare else opener and its closing brace does not hide the outer divider. Finish the
opener before another block or INCLUDE directive.
An argument-bearing `{@else …}` prints as text when the nearest enclosing function tag is not an if. A block body starts its own context. In quotes, a backslash followed by the
matching quote keeps both characters when the quote is followed by prose, including whitespace
before prose. For example, `{@def "l" "say \"hi\" there"}` stores `say \"hi\" there`.
The quote closes the argument at end of input or immediately before a line break, the tag end
(`}`), `,`, `|` or `)`. After horizontal whitespace it also closes before a line break, `}`, a
single or double quote, `$`, a named argument followed by `=`, a decimal number with an optional minus or fraction, or a boolean. The number or boolean must be
followed by whitespace, the tag end, or end of input. A quote followed by horizontal whitespace
and end of input also closes the argument. The trailing backslash is kept.
In `{@def "l" "a\"}"}[{$l}]`, the first `}` ends the tag, so the output is `"}[a\]`.
To include a double quote and brace within the argument, use single quotes.

## 6. API

| API | Purpose |
|---|---|
| `dist.php 'layout'` | The site layout (`'site'` or `'@layout/…'`) |
| `Controller::render(string $view, array $parameters = [])` | Render a view inside the layout and print it |
| `Template::renderPage(Source $page): string` | The same, returned as a string |
| `Template::anchors(): Razy\View\Anchors` | This request's anchors |
| `Anchors::push(string $anchor, string $html, ?string $key = null, int $order = 0)` | Push from PHP |
| `Anchors::marker(string $name): string` | The placeholder `{@anchor}` prints |
| `Anchors::unresolved(): array` | Anchors holding content nothing printed |

Anchor names are lowercase letters, digits, `.`, `_` and `-`, starting with a letter. `content` is
reserved for the page body.

## 7. Rendering a fixture (`ui render`, RZ-29)

A **fixture** renders one piece of UI on its own, with injected values, in named states, as a
standalone HTML file. A screenshot harness turns those files into pixel goldens.

Put a `*.fixture.php` next to the template:

```php
<?php // view/card.fixture.php
use Razy\View\Fixture;

return Fixture::template('card.tpl')          // relative to this file
    ->themes('light', 'dark')                 // sets <html data-theme>
    ->widths(1280, 360)                       // read by the screenshot harness only
    ->assets(css: ['../webassets/card.css'])  // local files; copied next to the HTML
    ->layouts('../../layout')                 // where @layout/… includes resolve (optional)
    ->base(['title' => 'Members', 'rows' => $rows])
    ->state('default')
    ->state('empty', ['rows' => []])
    ->state('zh', ['title' => '成員'], lang: 'zh-HK');
```

```
php Razy.phar ui list [<root>…] [--json]
php Razy.phar ui render <name|file.fixture.php> [<state>] [--theme=<t>] [--root=<dir>]… [--out=<dir>]
```

- **`ui list`** finds fixtures under the roots (default: the current folder; `vendor/`,
  `node_modules/` and dot folders are skipped). `--json` prints each fixture's name, file, states,
  themes and widths for the harness.
- **`ui render`** without `--out` prints one state in one theme to stdout. With `--out` it writes
  `<out>/<name>/<state>-<theme>.html` for every state and theme (or only the given ones) and copies
  the assets to `<out>/<name>/assets/`.
- **The frame.** Each state renders into a built-in frame: a doctype, `<html lang data-theme>`, the
  anchors `head.styles`, `head.scripts`, `body.overlays`, `body.scripts`, and the template at
  `content` inside `<main id="ui-fixture">`. Values are always escaped (auto-escape on), and pushes,
  the CSP nonce and dedupe behave as on a real page.
- **Self-contained.** A render fails if the HTML loads anything over the network (`src`, `href`,
  `action`, `poster`, `data` pointing at `http(s)://` or `//`), or if the template pushes to an
  anchor the frame does not have. The command exits 1 on any error.
- **No width option.** The HTML is the same at every width; the harness sets the viewport from
  `widths()`.
