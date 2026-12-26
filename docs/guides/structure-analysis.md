# Structure analysis

Seven tools walk the graph instead of listing it: what depends on a symbol, how
one component reaches another, which modules are tangled, where the structural
hotspots are, which code no test reaches, which tests no longer match the code,
and where new code belongs. Four more work on tests alone: which doubles stand
in for a symbol, which fixtures no longer fit their type, a mock template for a
symbol, and the catalog of test rules. What the graph holds, and how far to trust each
fact, is on [the graph and its evidence](../concepts/graph-and-evidence.md).
Full input schemas are in the [MCP tool reference](../reference/mcp-tools.md).

| Tool                  | CLI                   | Answers                                                                                                                |
| --------------------- | --------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `impact_analysis`     | `impact-analysis`     | What depends on a symbol, with the edge that proves it.                                                                |
| `explain_flow`        | `explain-flow`        | How A reaches B, as ranked evidence-backed paths.                                                                      |
| `dependency_cycles`   | `dependency-cycles`   | Circular dependencies as bounded strongly connected groups.                                                            |
| `architecture_health` | `architecture-health` | Hubs, hotspots, and dead-code candidates.                                                                              |
| `untested_code`       | `untested-code`       | Files, or classes and functions, no test reaches.                                                                      |
| `audit_tests`         | `audit-tests`         | Test doubles that no longer match the code, and assertions that cannot fail; on request, over-mocking and stale mocks. |
| `verify_test_doubles` | `verify-test-doubles` | Every double of one symbol, each with its stored findings.                                                             |
| `check_fixtures`      | `check-fixtures`      | JSON and YAML fixtures that no longer fit the type they hold.                                                          |
| `synthesize_mock`     | `synthesize-mock`     | A mock template for a class, interface or trait, in the project's framework.                                           |
| `list_test_rules`     | `list-test-rules`     | Every test-fidelity rule, its tier, confidences and sub-rules.                                                         |
| `suggest_location`    | `suggest-location`    | Where new code for a feature belongs.                                                                                  |

Each tool takes the bounds that make sense for it: `max_depth` or
`max_nodes`/`max_edges` cap the walk, `timeout_ms` caps the time,
`min_confidence` filters weaker static facts (it never upgrades them), and
`edge_kinds` narrows which relationships count.

The walk tools (`impact_analysis`, `dependency_cycles`, `architecture_health`,
`check_architecture`, `suggest_location`, `change_impact`,
`changed_files_impact` and `test_impact`) size an omitted `timeout_ms` to the
graph: 1,000 ms plus one millisecond per 50 relationships, at most 5,000. A
graph of 20,000 relationships gets 1,400 ms; Knossos's own 156,000 get about
4,100 ms. A `timeout_ms` you pass is always used as given, and
`bounds.timeout_ms` reports the budget the call ran with. Exceeding a bound sets
`truncated` on the [envelope](../reference/response-envelopes.md) and records
why in `bounds`, so a partial answer never passes for a complete one.

## Impact analysis

Use `impact_analysis` before you change a symbol. It walks the graph backwards
from the symbol to everything that statically depends on it, up to `max_depth`
(1–8, default 6) hops.

For a class, interface, trait, enum or module the walk also starts from what it
contains (a module's classes and their members, at most 500), since a change to
a class is mostly a change to its methods. A caller of a method that never names
the class, such as one calling through what another method returns, is then
found next door, and each dependant reached through a member names it in
`via_member`. The members themselves are not listed.

A call through an interface or a parent class reaches every implementation.
The graph records such a call as one into the supertype's method, so for a
method the walk also takes what calls the methods of the same name its class's
ancestors declare (over `extends` and `implements`). The supertype's method is
passed through, never listed itself, and `via` names the edge into it. This
over-approximates the way a static answer has to: a caller of the interface
counts for each implementation, the same call dead-code analysis makes when it
keeps a method that fulfils a supertype's alive, and such a hop is `probable`
at best. Test reach and the pane's blast radius walk the same way. A method a
trait supplies is not linked to the interface method it satisfies: only
`extends` and `implements` between classes are followed.

A constructor runs whenever its class is constructed. The graph records
`new Foo()` as a `constructs` edge into the class `Foo`, not into its
constructor, so for a constructor the walk also takes what constructs its
class, or a subclass that declares no constructor of its own. A constructor
a PHP trait declares runs for each class using the trait, directly or through
another trait, that declares none of its own. Only `constructs`
edges count there: a type named in a signature constructs nothing. The class
is passed through, never listed itself. Test reach and the pane's blast radius
walk the same way.

A PHP property read or write on a receiver the scan can type (`$this`, a typed
variable or parameter, a static fetch on a named class) is a `references` edge
to the property. Any other use is not recorded against it: an untyped receiver,
a chained fetch such as `$this->a->b`, and properties in the other languages. So
for a property the walk also takes what uses its class, the class passed
through and never listed. Which use touches the property is a guess, so such a
hop is `probable` at best. Test reach and the pane's blast radius walk the same
way.

A method of a Rust type's `impl` of a trait from outside the project (a `syn`
visitor's override) is run by the trait's default methods. So the walk lists the
type (reached by `contains`) and takes what uses the type or its inherent
methods, `probable` at best. The crossing stands in for the trait's calls, so a
walk takes it only when `calls` is among the edge kinds, as it is by default.
Test reach and the pane's blast radius walk the same way.

```sh
knossos impact-analysis project_... 'Knossos\Scanner\ScannerClient' --json
```

`dependants` is a flat, BFS-ordered list rather than grouped by distance, so
sort or filter on `distance` and `path_confidence` yourself. Each entry carries
the `via` edge that justifies it, with its `origin`, `confidence` and the
`evidence` location (`path`, `start_line`, `end_line`), so the answer is
checkable instead of asserted. Over MCP the default `standard` profile
collapses `via` to the edge kind. Ask for `response_profile: "full"`, or use `--response-profile=full --json`
on the CLI, to get the whole edge. `counts` breaks the result down
`by_distance` and `by_confidence`, and `entry_points` lists the ways into the
system among the dependants: routes, commands and endpoints, and classes
classified as a controller, a command or an entry point. Test code is never an
entry point. This is the same definition the agent brief and the session brief
use, so all three name the same components.

The result always carries the warning "Impact is a conservative static blast
radius; it does not guarantee that a dependant will break." Reflection,
configuration-driven wiring and dynamic dispatch are invisible to a static
scan.

The pane draws the same walk as rings around the component:

![ResultEnvelope's detail: its dependencies, and its blast radius as nested rings one, two and three or more hops out, with the tests that reach each ring](../images/claude-code/rings.png)

## Explain flow

Use `explain_flow` to answer "how does a request here reach code there?". It
traces static paths between two components and returns up to `max_paths` (1–20,
default 5) of them within `max_depth` (1–12, default 6) hops, searching for at
most `timeout_ms` (default 3000).

```sh
knossos explain-flow project_... 'App\Http\CheckoutController' 'App\Billing\InvoiceGenerator' --json
```

Each path holds its `nodes`, its `hops` and a `score`. A hop is an edge with
the same evidence a single relationship carries. Paths are ranked by their
weakest edge first, then by fewest hops, so a short chain of certain edges
beats a short chain of guesses. Only flow relationships
count (`routes_to`, `calls`, `dispatches`, `handles`, `listens_to`,
`constructs`, `injects`, `binds`, `observes`, `depends_on`, `imports`,
`uses_middleware`, `calls_endpoint`, `resolves_to` and `launches`), so a link through
`extends` or `implements` is not a path. The two endpoint kinds are what carry a
path from a caller's `fetch` or `route()` call to the
handler that serves it, as [from request to handler](../concepts/request-to-handler.md)
describes.

A call through an interface or a parent class lands on that method, while an
implementation or override is what runs. When `calls` is followed, a path steps
from such a method into each method that implements or overrides it, as a hop of
kind `implemented_by`. Which one runs is a guess, so that hop is `derived`,
`probable` and has no evidence line, and `min_confidence: certain` leaves it out.

A pair with no static path returns an empty `paths` list rather than an error.
That is a real answer, though it proves nothing about the runtime.

The search is bounded by `timeout_ms` and by 10,000 states queued, so one
component with thousands of callees cannot exhaust it. A full queue accepts no
new states but still searches the ones it holds. When a bound cuts the search,
`truncated` is true, `bounds.truncation_reasons` names each bound met
(`time_limit`, `queue_limit` and others), and the summary says the search was
truncated. `bounds.visited_states` and `bounds.queued_states` say how far the
search got. An empty `paths` list from a truncated search means none were found
before that bound, not that none exist.

![A route from ServeCommand::run to ResultEnvelope: the route found, drawn as boxes down the pane with the call and its file and line on each hop](../images/claude-code/route.png)

## Dependency cycles

Use `dependency_cycles` before a refactor to see which modules are tangled. It
reports circular dependencies as bounded strongly connected groups rather than
one enumerated cycle per path, which keeps the output proportional to the
tangle instead of exponential in it.

```sh
knossos dependency-cycles project_... --limit=20 --json
```

Self-loops are excluded unless you pass `--include-self-loops`: a recursive
function is a real self-edge and almost never what someone hunting circular
imports is looking for. The same goes for a cycle whose members all belong to
one class, interface, trait or enum, such as a tree walk whose methods call each
other, and for a self-call inside a reported cycle, which is not listed among
its relationships. The quality gate's `new_cycles` applies the same rule. Pass
`--within-type` (`within_type` over MCP) to list those one-type cycles of two or
more members after the others, each marked `within_type: true` with its `type`;
a symbol that only calls itself stays out, unless self-loops are asked for too,
and then it is marked the same way. Those cycles have a `--limit` of their own:
`result_limit` only says that cycles between types were cut, and
`bounds.within_type_truncated` says whether these were. An import that only the compiler needs, such as a
TypeScript `import type`, is erased at runtime and does not count, so a loop
closed only by such imports is not reported. The result says so in its
`warnings`.

A re-export facade is left out too, unless you pass `--include-facades`
(`include_facades` over MCP). By language, that is:

- TypeScript and JavaScript: every `re_exports` edge, such as an `index.ts`
  barrel's `export * from './button'`.
- Rust: every `imports` edge between a module and one of its own ancestors in
  the `mod` tree, such as a parent's `pub use child::Item;` and a child's
  `use super::Shared;`. This holds whether or not the parent declares items of
  its own.
- Other languages: nothing. Their scanners record no re-exports and no
  module nested in another module, so a Python package's `__init__.py` is
  not treated as a facade.

An import that runs only when the code around it is called is left out as
well, unless you pass `--include-deferred-imports` (`include_deferred_imports`
over MCP). In Python that is an `import` inside a function or method body: it
runs when the function is called, not when the module loads, so it closes no
cycle at load time, and moving an import into a function is the usual way to
break one. `bounds.deferred_imports_ignored` counts the imports left out, and
the quality gate leaves them out the same way. An import under
`if TYPE_CHECKING:` never runs at all and counts as a type-only import.

A Python string that spells the name of a function or method in its own module
is recorded as a `possible` reference, which keeps the target out of the
dead-code candidates. It never closes a cycle, here or in the quality gate.

A parent that re-exports its children while they import what they share
back through it is the ordinary layout. With those edges, every such parent
and child read as one cycle, and a real cycle between siblings is hidden
among them. The quality gate's `new_cycles` uses the same definition, so a
cycle it counts is one this command lists. `bounds.facade_edges_ignored`
counts the edges left out. Each listed
relationship carries the `path` and `line` it was found at.

The default bounds cover the whole graph of most projects: `max_nodes`
(default 200,000) counts only the symbols that take part in a selected
relationship, and `max_edges` defaults to 500,000. The search reads bare
endpoint pairs first and loads names, files and lines only for the cycles it
reports, so a graph of tens of thousands of relationships is searched well
inside the default `timeout_ms`: Knossos's own 84,000 relationships take about
0.3 s. Past roughly 1,000,000 relationships even the 5,000 ms ceiling runs out
before `max_edges` does, so such a graph meets `time_limit` first; when a bound
stops the search, the summary names it. The Claude Code pane shows the count as `?`
rather than `0+` when nothing was found before the stop. A cycle that runs
through an edge whose node no longer exists, which only a graph written before
foreign keys were enforced can hold, lists the members it could load and is
marked truncated with `missing_detail`.

![The Cycles tab: a 10-member cycle inside Calls in the Rust worker drawn as a loop of boxes, an arrow from each member to the next and a return edge, and below it the list of cycles, none between types and the largest within one type first](../images/claude-code/cycles.png)

## Architecture health

Use `architecture_health` to decide where cleanup or extra test coverage pays
off most. One call ranks the hubs (the most depended-on components), the
`static_hotspots`, the [`god_classes`](#god-classes) and the
`dead_code_candidates`, and adds an
`in_degree_histogram`. Test-role components and, unless
`include_tests`/`include_external` say otherwise, external and unresolved
components are left out of the rankings: an unfiltered hub list is dominated by
framework symbols and says nothing about your own structure. `bounds` counts
what was left out, so the filtering is auditable.

```sh
knossos architecture-health project_... --limit=20 --json
```

A hub's score is its degree, the number of edges in and out, counted over
every selected relationship in the project. `max_nodes` keeps the components
the ranking can list first (external and test components only after them,
unless you include those), highest degree first, and drops the rest, so a cut
node window never hides a hub or the callers it counts. The top `limit`
components are always ranked, even when `timeout_ms` runs out while the
degrees are counted; the summary then still says the ranking was truncated.
A hotspot adds
twice its cross-boundary degree, plus three if it takes part in a cycle.
The cycle check runs with the same `max_nodes` (default 200,000) and
`max_edges` as the rest of the call, inside what is left of `timeout_ms`;
when it is cut short, `bounds.cycle_scan_truncated` says so, `cycle_scan` is
added to `bounds.truncation_reasons`, the result is `truncated` and the
summary names it, because a hotspot may then be missing its cycle bonus.
Hotspots are static structural signals and predict neither change frequency nor defects. For that, read [change review](change-review.md).

### God classes

`god_classes` lists the classes that carry too much. A class is listed when it
reaches two of three limits:

| Measure   | Limit | What it counts                                                                              |
| --------- | ----- | ------------------------------------------------------------------------------------------- |
| `lines`   | 500   | The class from its first line to its last, and in Rust its `impl` blocks in every file too. |
| `methods` | 20    | Its own methods, without the inherited ones.                                                |
| `fan_out` | 15    | The other classes it uses. Uses from its methods count, uses of itself do not.              |

One limit alone says little: a long class can be a table, and a class with many
small methods can be a plain interface. The limits, and the classes you accept
as they are, go in
[project configuration](../get-started/project-configuration.md#god-class-limits).

The classes that reach the most limits come first, then the ones furthest past
them, then the ones whose file changed most in the last thirty days. `commits`
holds that last figure and is absent when the Git history could not be read.
`limit` is the page size and `god_class_offset` pages on.

It covers classes in PHP, Python, JavaScript and TypeScript, and types with
methods in Rust. Test classes, external ones and example code are left out. A
file of loose functions is not a class, so it never appears here, however long
it is. Generated code is not recognised as such: accept it with a suppression.
When a scan did not record where a class ends, the class cannot be judged.
`bounds.god_classes.unmeasured` counts those by language, and the section is
then partial.

The quality gate's `new_god_classes` budget fails a change that adds one. See
[architecture rules](architecture-rules.md).

### Dead code

The dead-code half of the result is the subtlest thing Knossos reports. It
splits what nothing references from what only tests reach. What it excludes
before reporting, and why, is in [dead-code candidates](dead-code-candidates.md).

![The Hubs tab: the most depended-on components with ResultEnvelope marked, and its dependencies drawn beside the list](../images/claude-code/hubs-detail.png)

## Untested code

`untested_code` lists what no test reaches through the graph: whole files by
default, largest first, or each class, function and method with
`granularity: components`. One walk runs forward from every test component
along the same edges impact analysis reads, so a helper three calls below a
tested function counts as tested. An implementation a test reaches through its
interface counts too, and so does a constructor whose class a test constructs.
A Rust type a test reaches reaches its impls of traits from outside the
project, such as a `syn` visitor's overrides, which the trait's default methods
call. A composition root that builds the application is reached but never
walked out of, or every service would read as tested by a test that only boots
the app.

Some methods run although no code in the graph names them, and are reached
through a stand-in instead:

- A PHP magic method (`__destruct`, `__toString`, `__get` and the others PHP
  calls without the name being written) is reached where its class, or a
  subclass that inherits it, is constructed or injected, or where another
  method of the class is reached. Reading a class constant or naming the class
  in a signature makes no instance, so it reaches none. `__callStatic` and
  `__set_state`, which PHP runs on the class, are reached with the class too.
  An enum's magic methods and those of a class a container hands out by
  `Foo::class` are reached only through another method, since neither leaves a
  `constructs` edge. This covers PHP only; Python's dunder methods are not
  credited this way.
- The methods of an object literal returned from a function that declares its
  return type, or passed at a parameter that declares its type, are called
  through that type. When the type is an interface, a literal's method is
  reached where the interface's member is, or one it inherits through
  `extends` (followed through any depth, an interface that extends a class
  included), so a method nobody calls stays
  listed. When the type is a type alias, the graph has no member to reach, so
  the literal's methods are reached wherever the literal is built, together
  with what they call. So are they when the type comes from outside the
  project, such as a `ProxyHandler` handed to `new Proxy`, or is an inline
  type literal, since a library, the host or a caller runs them through a type
  with no members in the graph. That over-counts: a test that only builds the
  literal reaches every method the type declares, and a library may never call
  an optional hook.
- An anonymous PHP class's override of a member of a vendor supertype, such as
  a `NodeVisitorAbstract::enterNode`, is reached where the class is built, since
  the vendor's code calls it. An override of a project supertype's member is
  reached through that member as any other implementation is.
- The exported `register` of each hooks module a Claude Code plugin's
  `hooks/hooks.json` names under `modules` is reached by every test under the
  plugin's folder (the one above `hooks/`) that imports the engine package
  `claude-code` at run time (the harness is its `testing` subpath; the graph
  keeps only the package name): `claude plugin test` loads those modules
  and runs their `register`, so what its hooks call is reached too. A module
  the manifest does not name, a test outside the plugin's folder and a test
  that imports only the engine's types reach nothing this way.

`test_impact`, and the tests `file_context` names, read the same stand-ins
backward, so a change to such a method finds the tests that reach it the same
way. `impact_analysis`, and `change_impact` and
`changed_files_impact` with it, lists only code that names the method, so for
such a method its dependants are empty.

A class, interface, trait or enum is reached when one of its members is: a
static call reaches the method and constructs nothing, and a service only a
composition root builds is reached through the methods tests call on it. One
none of whose members a test reaches stays listed. Test code is never taken for a composition root, however much it
builds. A program a test runs as a process is reached when the test names the
file it runs (a `launches` edge), which for Rust includes a binary named
through `env!("CARGO_BIN_EXE_<name>")`; one whose path comes from an
environment variable a script sets cannot be seen, and the result says so in
its `warnings`.

Test files, tool configs (`vitest.config.ts`, `conftest.py`), declaration
files (`.d.ts`, `.d.mts`, Python's `.pyi`), Rust files of only `mod`
declarations, and support files that only a test-runner config names (a vitest
or jest alias target or setup file) are left out: none holds code a test would
reach. Among components, a declaration without a body is left out the same
way: an interface's method, an abstract method, and whatever a declaration
file or an ambient `declare module` / `declare global` block declares. They
stay in the graph for usages, impact and dead code. So is the `fn main` of a
Rust binary, example, test or benchmark (one at Cargo's default path, or a
`[[bin]]`, `[[example]]`, `[[test]]` or `[[bench]]` a manifest gives a custom
`path`) or build script, which Cargo runs and no test calls; what `main` calls
is not reached through it, and a function named `main` in a library module is
still listed. A
component with `no_inbound_edge` has no inbound edge at all; whether that makes
it dead is for [the dead-code report](dead-code-candidates.md) to say, since it
knows the entry points and framework conventions.

```sh
knossos untested-code /path/to/project --path=src/billing
knossos untested-code /path/to/project --granularity=components --limit=100
```

The answer is static. A test that reaches code through a framework, a callback
or an untyped receiver is not seen, so treat the list as where to look first,
not as a coverage figure. A walk cut short by `max_nodes` or `timeout_ms` says
so in `bounds.truncation_reasons`, since everything past the cut would read as
untested.

## Suggest location

Use `suggest_location` to find where new code belongs. It ranks existing
boundaries by how well a described feature fits them, so a new file lands
somewhere cohesive instead of wherever the author happened to be.

```sh
knossos suggest-location project_... "refund a completed checkout" --json
```

Each candidate shows its `factors` (name, member and role relevance, and
internal dependency cohesion) next to the score, so a ranking you disagree with
can be argued with. The `ranking` block says which mode was applied.
Cohesion counts dependency relationships only, the same kinds
`impact_analysis` follows: `contains`, which links every declaration to its
own members, is left out, so a boundary is not rewarded for how many
declarations it holds. Members and relationships are read within
`timeout_ms`, `max_members` and `max_edges`, and `bounds.truncation_reasons`
names whichever cut the read. When the project has more boundary members than
`max_members`, the cap is shared evenly across the boundaries (a boundary with
fewer members than its share leaves the rest to the others), and a boundary
cut to its share is scored on its first members by node id.

### Optional semantic ranking

`suggest_location` defaults to `ranking_mode: deterministic`. This mode is
offline, reproducible, inspectable and always available.

Library integrators can inject an implementation of
`Knossos\Query\SemanticRanker` into `ArchitectureQueryService::forDatabase()` and request
`semantic_if_available` through the MCP tool or the service. The provider
receives only the bounded feature text and candidate boundary text, and must
return one finite normalized score from 0 through 1 for every candidate within
the supplied timeout. Knossos adds at most 20 semantic points to the
deterministic score and reports the provider, the applied mode and a
`semantic_relevance` factor.

The packaged CLI and MCP runtime configure no external provider on purpose, so
an opt-in semantic request reports `provider_unavailable` and returns the exact
deterministic ordering. Missing or extra candidates, non-numeric or
out-of-range scores, exceptions and deadline overruns produce the same
fallback, with a `provider_failed` reason cut to 200 bytes. Project code
is never sent to a provider or executed by the core. A custom provider is
responsible for its own data-handling policy.
