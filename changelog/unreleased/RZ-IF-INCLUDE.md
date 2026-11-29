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
- The same block name twice in one parent, also in the two branches of one `{@if}` (as before).

## Notes
- An include is resolved while the file is parsed, also inside a branch that will not be taken: a path
  that does not resolve throws as before (RZ-11).
- Templates that parsed before this change render byte for byte the same.

Manual: `manual/13-layouts-and-anchors.md` §5, `manual/05-templates.md`.
