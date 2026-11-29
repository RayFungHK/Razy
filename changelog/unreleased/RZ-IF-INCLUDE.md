# RZ-IF-INCLUDE (1148): an include or a block inside `{@if}`

## Changed
- `<!-- INCLUDE BLOCK: x.tpl -->` inside an open enclosing function tag (`{@if}`, `{@each}`, `{@repeat}`,
  `{@push}`, …) is no longer a parse error. The included lines join the enclosed text, exactly as if
  they were written in place: inside `{@if}` they render only when the branch is taken (both branches
  of `{@else}`, nested `{@if}`s and an `{@if}` in the included file work); inside `{@each}` they repeat
  per item.
- A block (`START` / `END`, `WRAPPER`, `TEMPLATE`, `RECURSION`, `USE`) may sit inside `{@if}`, directly
  or in an included file. Its entities print where it stands when the branch that holds it is taken, and
  nothing prints when it is not (entities made with `newBlock()` are kept, just not printed). The block
  is still parsed with the file, so `newBlock()` works whatever the condition.
- `Block::__construct()` takes an optional last argument (the function tags open around the block);
  `Block::fillSlots()` is new. Both are engine internals used by `Entity`.

## Still a parse error (the message names both lines)
- A block inside `{@each}`, `{@repeat}` or `{@push}`: they repeat or move their body.
- A block whose text closes (`{/if}`) or splits (`{@else}`) an `{@if}` opened outside it.
- `END BLOCK` while a tag opened inside that block is still open.
- An enclosing tag that wraps an include or a block and is never closed (an unclosed tag around plain
  text drops it, as before).
- The same block name twice in one parent, also in the two branches of one `{@if}` (as before), and a
  `USE` / `RECURSION` in a branch that names a different block than one already under that name (the
  same `RECURSION` in both branches is fine).
- A closer that crosses a still-open inner tag (`{/if}` while `{@each}` is open) when they wrap an
  include or a block. Around plain text it closes nothing, as at render time.
- A `START BLOCK` with no `END BLOCK` before the end of the input (before, PHP failed with
  `Error: Call to a member function valid() on null`).

## Notes
- An include is resolved while the file is parsed, also inside a branch that will not be taken: a path
  that does not resolve throws in strict mode (the default) and is skipped with `E_USER_DEPRECATED`
  when `strict_include` is false, as before (RZ-11).
- Blocks in a kept branch print in template order with the text around them, so their `{@push}`es
  register in template order (for one `key`, the first in template order wins).
- The parse-time check now reads tags as the renderer does: a `{/name}` inside a quoted argument
  closes nothing, and a closer that crosses an open inner tag does not close it. A template where the
  old check was misled by either now gets the meaning above.
- Other templates that parsed before this change render byte for byte the same.

Manual: `manual/13-layouts-and-anchors.md` §5, `manual/05-templates.md`.
