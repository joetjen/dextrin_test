# dextrin_test

A cross-language round-trip test for [DXN (Data eXchange Notation)](https://github.com/joetjen/dextrin#readme):
one `.dxn` document exercising every DXN type, decoded and re-encoded
in turn by all three implementations —
[`dextrin`](https://github.com/joetjen/dextrin) (Elixir),
[`node-dextrin`](https://github.com/joetjen/node-dextrin), and
[`php-dextrin`](https://github.com/joetjen/php-dextrin) — verifying
that the *decoded value* survives the whole trip unchanged, structurally,
regardless of which language or wire format (`.dxn` text vs. `.dxnb`
binary) touched it along the way.

This is a **test/tooling project, not a library** — nothing here is
published to npm/Packagist/Hex. It always exercises whatever's
currently checked out in the three sibling directories (`../dextrin`,
`../node-dextrin`, `../php-dextrin`), via local path dependencies, not
a released version of any of them.

## The pipeline

```
                    ┌─────────┐        ┌─────────┐        ┌─────────┐
 all-types.dxn ───► │  start  │──┬───► │  relay  │──┬───► │ finish  │──► compared back
  (+ schema.dxns)   └─────────┘  │     └─────────┘  │     └─────────┘    against the
                                 tempA.dxn          tempB.dxn            original .dxn
                                 tempA.dxnb         tempB.dxnb
```

`run.sh` randomly assigns the three roles (`start`, `relay`, `finish`)
to the three languages on every run — so which language plays which
part changes from one run to the next, exercising all six possible
orderings over time rather than just one fixed pairing.

1. **`start`** reads `data/schema.dxns` and `data/all-types.dxn`,
   decodes the document, pretty-prints its own internal representation
   (for a human skimming the run's output), and encodes that same
   decoded value into a fresh temporary `.dxn` and `.dxnb` file.
2. **`relay`** reads the schema and *both* temp files the previous
   step wrote, decodes each, and asserts the two decoded values are
   structurally equal to each other (order of map/struct keys doesn't
   matter — this is a logical equality check, not a byte-for-byte
   one). It pretty-prints the result, then encodes it into a *new*
   pair of temp `.dxn`/`.dxnb` files for the next step.
3. **`finish`** does the same read/compare/pretty-print as `relay`,
   then encodes the result into one final temporary `.dxn` file,
   decodes *that* alongside the *original* `data/all-types.dxn` (both
   through the same schema), asserts those two are also structurally
   equal, and reports `ROUND TRIP OK`.

None of the three roles deletes anything — every `.dxn`/`.dxnb` file
this pipeline produces (`artifacts/a.dxn`, `a.dxnb`, `b.dxn`, `b.dxnb`,
`final.dxn`) is left on disk afterward, for inspection alongside each
step's own pretty-printed console output. `artifacts/` is only ever
cleared at the *start* of the next `./run.sh` invocation, not at the
end of the current one — so a run's artifacts (including a failed
run's partial ones) survive until you run it again.

Every comparison in this pipeline is **within one language** — Elixir
never has to compare its own decoded value against Node's or PHP's
internal representation directly (which would be a much harder, less
meaningful problem, given how differently each language represents a
decoded DXN value). What actually gets proven, transitively, is that
the *text/binary encoding itself* faithfully carries the value from
one language to the next, all the way around the loop back to the
original source document.

## Running it

Requires `mix`/`elixir`/`erlang` (see `elixir/.tool-versions`),
`node`, and `php`/`composer` (see `php/.tool-versions`) on your
`PATH` — [asdf](https://asdf-vm.com/) picks up the pinned versions
automatically if you use it.

```sh
./run.sh            # installs deps on first run (or after --setup), then runs the pipeline once
./run.sh --setup    # force a fresh `deps.get`/`npm install`/`composer install` first
```

Exits non-zero (via each runner's own uncaught error) the moment any
step's comparison fails.

## Project layout

```
data/
  all-types.dxn     # one document exercising every DXN type (dxn/DXN.md §1.3)
  schema.dxns        # the one schema (Widget + a Rating refine) it needs
elixir/               # dextrin's own role runner (mix project, path dep on ../../dextrin)
node/                  # node-dextrin's own role runner (path dep on ../../node-dextrin)
php/                   # php-dextrin's own role runner (path dep on ../../php-dextrin)
artifacts/             # gitignored -- last run's .dxn/.dxnb files, recreated by run.sh
run.sh                 # orchestrator -- randomizes role order, wires the three together
```

Each runner is a single script (`elixir/scripts/run.exs`,
`node/run.mjs`, `php/run.php`) implementing the exact same three-role
interface, so `run.sh` can hand any of the three roles to any of the
three languages without caring which is which.

## Bugs found and fixed via this project

The pipeline's whole point is catching exactly this class of thing —
a real decode/encode disagreement that only shows up once a value has
actually made a round trip through all three implementations. It
found five, across all three libraries:

**`dextrin` (Elixir)** — two bugs in `Dextrin.Text.Formatter` (the
`pretty: true` path only; `Dextrin.Text.Printer`, the compact path,
was unaffected):

- A map/struct key that happened to be exactly the atom `:nan`,
  `:positive_infinity`, or `:negative_infinity` rendered as the float
  sigil (`Infinity => ...`) instead of the keyword it actually was.
- A string-typed map key that happened to look like a bare identifier
  (e.g. a schema-materialized struct's field name, always a string)
  rendered via keyword-shorthand, silently turning it into a keyword
  key on the next decode.

See `dextrin`'s own `CHANGELOG.md` (`### Fixed`) for the full writeup.

**`php-dextrin`** — two bugs, both in the same family as the two
above (keyword-vs-string map-key ambiguity), plus their own knock-on
fix:

- `Text\Printer`/`Text\Formatter` and `Binary\Encoder` disagreed about
  what a bare-array `map`'s identifier-shaped key had originally been:
  the text side always guessed "keyword," the binary side always
  assumed "string," so the *same* decoded PHP value's `.dxn` and
  `.dxnb` output could decode back to two different things — a bug hit
  on essentially every map in this fixture, including its own
  top-level document. Fixed by marking a genuinely string-typed key
  with a single leading NUL byte in `MapBuilder`, leaving the far more
  common keyword-derived key exactly as ergonomic as before.
- Once that was fixed, a second-order case surfaced: `Schema\Validator`'s
  default struct materialization (no custom materializer registered)
  built its resulting field-name keys *unmarked*, so a schema-typed
  struct with no registered materializer silently round-tripped its
  field names as `keyword`s instead of `string`s — diverging from
  `dextrin`'s and `node-dextrin`'s own equivalent defaults. Fixed by
  marking those keys too, via the same `MapBuilder` convention.

See `php-dextrin`'s own `CHANGELOG.md` (`### Changed`) for the full
writeup.

**`node-dextrin`** — one bug, the same map-key-ambiguity family again,
this time in the pretty formatter specifically:

- `src/text/formatter.cjs`'s `renderEntry()` treated *any* plain
  string map key as keyword-shaped — correct for a `DXNStruct`'s own
  field-name pairs, but wrong for a genuine `string`-typed `Map`
  entry, which it silently rendered as `id: 1` instead of `"id" =>
  1`, disagreeing with both the single-line printer and the binary
  encoder's handling of the identical value. Fixed by giving struct
  field names their own dedicated render path, mirroring
  `printer.cjs`'s existing split.

See `node-dextrin`'s own `CHANGELOG.md` (`### Fixed`) for the full
writeup.

**This project's own Elixir runner** (`elixir/scripts/run.exs`) —
not a library bug, but worth documenting: comparing two independently
`Regex.compile`d values with plain `==`/`!=` is *always* unequal in
Elixir, because each compile embeds a fresh, per-call `re_pattern` NIF
reference — `dextrin`'s own property tests already exclude `Regex`
from round-trip generation for the same reason. `assert_equal!`
normalizes a `%Regex{}` to `{source, sorted opts}` before comparing
(recursing through maps/lists/tuples/sets to find one nested
anywhere), leaving every other value's comparison untouched.
