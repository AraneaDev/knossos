# Knossos scanner worker protocol v1

Wire format: UTF-8 newline-delimited JSON-RPC 2.0  
Protocol version: `1.0`  
Output schema version: `1.0`

## Framing

Each line on standard input or output is exactly one JSON-RPC message. Scanner
workers write logs only to standard error. Empty lines and non-JSON stdout are
protocol violations. The core imposes line, message, total output, and time
limits before accepting contributions.

## Lifecycle

1. Core starts a worker with a clean argument list and controlled environment.
2. Core calls `initialize` and validates protocol and output schema versions.
3. Core may call `scan` one or more times.
4. Core may send `cancel` for an active request.
5. Core calls `shutdown`; it terminates an unresponsive worker after a grace
   period.

## Methods

The worker protocol has four methods: `initialize`, `scan`, `cancel`, and
`shutdown`. `cancel` is advisory and best-effort: a worker handles one request at a time and reads the next line only after the scan in progress has answered, so the host terminates the process rather than waiting. No worker advertises a `cancel` capability.

### `initialize`

Request parameters contain the core protocol/output versions, and `accepts`: a
list naming the optional forms of a reply this core reads. A worker ignores a
name it does not know and never uses a form the list leaves out, so it keeps
working under a host that sends no list. The one name so far is `read_table`
(see the read table, below). The result is a scanner manifest:

```json
{
    "id": "knossos.typescript",
    "version": "0.8.0",
    "protocol_version": "1.0",
    "output_schema_version": "1.0",
    "languages": ["typescript", "javascript"],
    "file_extensions": [
        "ts",
        "tsx",
        "mts",
        "cts",
        "js",
        "jsx",
        "mjs",
        "cjs",
        "vue",
        "svelte",
        "astro"
    ],
    "capabilities": [
        "project_program",
        "partial_ast",
        "content_hash",
        "input_hashes",
        "read_attribution",
        "added_files_affect_all"
    ]
}
```

Version mismatch is fatal and occurs before project paths are sent.

A packaged worker's manifest names what the core's descriptor of that language
says: the id it is launched as, the same languages, every extension discovery
routes to those languages, and `added_files_affect_all` exactly when the
descriptor treats an added file as affecting every other. Every scan checks it
when a language's worker initializes (`ScannerManifest::assertDescribes`), and
`doctor` does too: a manifest that says otherwise fails that language with
`WORKER_MANIFEST_MISMATCH` before any file is sent.

A compiled worker may add `source_hash`: the lowercase hex SHA-256 of the
source it was built from. The Rust worker embeds it at build time, and `doctor`
recomputes it over `workers/rust` to warn when the binary is older than the
checkout. The definition (which files, in what order, hashed how) lives in
`workers/rust/src/source_hash.rs` and `src/Scanner/Worker/WorkerSourceHash.php`. Other
workers leave the field out.

### `scan`

Accepts a request ID and `params` that carry the project's real root (`root`), the project-relative paths this request must scan (`files`), and the bounds (`limits`: `max_files` and `max_file_bytes`, both integers of at least 1, as [`scan-request.schema.json`](../../schemas/scanner/v1/scan-request.schema.json) states). The core always sends both; a worker has no defaults of its own and refuses a request whose limits are missing or malformed. Every path in `files` is one the core's `RelativePath` accepts, and a worker refuses any other as a malformed request rather than translating it. The core sends only the files that need scanning: a file whose cached contribution is still valid is not sent. The packaged workers receive extra fields for their own language: `frameworks` (PHP and Rust), `config_files` (TypeScript and Rust), `exclusions` (TypeScript and Python), `source_files` (TypeScript, Python and Rust: every discovered file of the language, sorted), `scan_files` (TypeScript: every file the scan sends, in whichever batch, sorted, so the worker type-checks each program once per scan and keeps the facts of the files a later batch names), and several TypeScript project lists. A worker streams zero or more
`scan/contribution` notifications, and zero or more `scan/input_hashes`
notifications (below), followed by a final result containing counts.

`exclusions` holds the rules discovery leaves paths out by, so a worker that
resolves imports leaves out the same files instead of keeping its own copy of
the list: `segments` and segment `prefixes` excluded wherever they appear, pairs
of consecutive segments (`sequences`), file-name `suffixes`, `path_prefixes`
from the root, and the project's own `patterns`. A pattern is a regular
expression `regex`, matched as `^regex(?:/.*)?$` against the whole path when
it is `anchored` and as `^regex$` against each segment when it is not; the
last pattern that matches decides, and a `negated` one takes the path back. A
path is left out when it, or a directory above it, matches, since discovery never
descends into a directory that matches. Inside a `node_modules` or `vendor`
directory the dependency's own layout governs, so only the part of the path
above it is checked. A worker reads nothing of a file these rules leave out,
and reports no read of it. Discovery leaves out more than these rules say, such
as a file a `.gitignore` names: a worker may reach such an undiscovered file
through resolution, read it by its bytes and report that read, as the packaged
Rust worker does at a probed module path and the Python worker does for an
imported module.

The request's time limit is an inactivity limit: every notification the worker
sends restarts it, up to a hard cap per request (the maximum worker timeout,
120 seconds). A worker busy for longer than the limit with nothing to report
yet, such as while building a large program, sends `scan/heartbeat`
notifications (method `scan/heartbeat`, no params) to say so. A worker that
sends only heartbeats is still ended at the cap.

The cap counts from the worker's last step forward, not from the start of the
request: a `scan/contribution`, or a `scan/progress` whose `checked` or
`collected` rose since the last one, restarts it. A heartbeat, or a progress
report with the same counts, does not. However far a request gets, it ends 30
minutes after it began.

A worker may also say how far a request got before its answers, with
`scan/progress` notifications whose params are `checked` and `collected`: how
many of the requested files it has type-checked and collected the facts of so
far. They are optional and advisory. The core turns them into the parse count
`knossos scan --progress` reports, ignores one whose counts are not whole
numbers, and a core that predates them ignores them as any notification it
does not know. The TypeScript worker sends them, since it answers a request only
once the whole request is done.

**One language's files arrive over several `scan` requests on the same
session.** The line, total-output, and time limits are enforced per request, so
the core splits a language's work into batches bounded by both a file count and
a cumulative source-byte budget; the batch bounds differ per language. A worker
must therefore treat every `scan` as covering only the files that request named,
and must not assume the first `scan` sees the whole project or that any request
is the last one.

Three consequences for a worker author:

- **Every integer in the result is a per-request count, and the core sums it
  across a language's requests.** `files_scanned`, and any counter of its own a
  worker adds, must report what THIS request did alone: a worker
  that returns a cumulative figure will be double-counted. Other non-integer
  result fields are not summed; the last request's value is the one reported.
  `input_hashes` (below) is the exception: the core verifies it against
  discovery on every request and then discards it, so it never reaches
  `scanner_metadata` at all, summed or otherwise.
- **Work that can be amortised across requests should be cached on the session.**
  The packaged TypeScript worker keeps its `ts.Program` cache on the scanner
  instance for exactly this reason, and the core in turn gives TypeScript a much
  larger file batch than PHP or Python so a normal project is still one request.
- **A request that exceeds the output limit may be re-sent as smaller batches.**
  The core cannot predict how much output a request will produce (measured
  expansion from source bytes to protocol output ranges from under 2x for real
  hand-written sources to 15x for code dense in declared symbols), so it sizes
  batches optimistically and halves the budget, up to four times, when a worker overflows. A worker
  must therefore be safe to re-ask for files it has already partially reported
  on; the core discards the partial output of a failed request. Ordinary worker
  failures are not retried.

Each contribution has one stable owner key and lists node facts, unresolved edge
facts, and diagnostics. Re-emitting an owner replaces that owner's previous
facts atomically during reconciliation.

#### Function signatures

A `function` or `method` node may carry a `signature` attribute, the signature
as the source writes it:

```json
{
    "params": [
        { "name": "root", "type": "string" },
        { "name": "limit", "type": "number", "optional": true },
        { "name": "rest", "type": "string[]", "variadic": true }
    ],
    "returns": "Promise<void>"
}
```

- `type` and `returns` are the annotations written, on one line. Nothing is
  inferred: a parameter without an annotation has no `type`, and a function
  that declares no return type has no `returns`. A signature therefore reads
  the same whether or not the project's dependencies are installed.
- `optional` marks a parameter a caller may leave out, `variadic` one that
  takes the rest, and `by_ref` (PHP only) one taken by reference (`&$out`). A signature may carry `"variadic": true` itself, beside
  `params`, when the function takes any number of arguments past them without
  a rest parameter (a PHP body that calls `func_get_args()`). A receiver the
  caller does not pass (`this`, `self`) is not listed. A destructured
  parameter is named by its shape, `{…}` or `[…]`.
- At most 12 parameters are listed and a type's text is at most 80 characters.
  A signature that lost a parameter or part of a type says `"truncated": true`.
- Control characters and line separators in a type are replaced by a space:
  the text is shown to an agent as one line.
- A TypeScript function or method declared with overload signatures keeps the
  first signature on its one node and carries `"overloaded": true` beside it;
  a reader must not judge a call against that signature alone.

Every packaged worker sends it. TypeScript and Rust types are the text as
written; PHP types are the native declarations with class names resolved
(`?App\Model\User`), and a docblock is not read; Python types are the
annotations as written, and `*args` and `**kwargs` keep their stars in `name`.
A Python parameter may carry `kind`, `positional_only` (before a `/`) or
`keyword_only` (after `*` or `*args`), omitted for an ordinary one. A Python
function or method carries `"decorated": true` when it has a decorator outside
`staticmethod`, `classmethod`, `abstractmethod`, `override`, `final`,
`functools.cache` and `functools.lru_cache`: a decorator may change the
signature, so a reader must not judge a call against it. It is set too when the
def's module or class body binds its name again (`f = wrap(f)`, a `def` in
another branch, a fallback import, a function's `global f`, a method's
`self.m = …`), which may leave the name holding another signature. `"overloaded": true`
is also set on a Python def that `@overload` stubs precede. A Python method
carries `visibility`: `protected` for `_x`, `private` for `__x` where it is not
a dunder, omitted otherwise.
A Rust parameter bound by a pattern rather than a name is listed as `_`. A node
whose function cannot be read, such as a property assigned the result of a
call, has no `signature`.

A TypeScript or Rust signature also carries `type_params`, the function's own
type parameters each as written (`U extends string`, `T: Clone`, `'a`), and a
Rust one `where`, its where clause as written, each only when there is one. A
Rust signature carries `receiver`, the receiver as written (`&self`, `&mut
self`, `self`, `mut self`, `self: Box<Self>`), absent for an associated
function; the receiver is still not listed in `params`. A cut text sets
`truncated` as a cut type does.

Beside the signature, on the node: a TypeScript or Rust function or method
declared `async` carries `"async": true`, and a Rust one declared `unsafe`
carries `"unsafe": true`, each only when true (a Python method sends `async`
always). A Rust free function or inherent method carries `visibility`:
`private` when it has no `pub`, and the restriction as written (`pub(crate)`,
`pub(super)`, `pub(in …)`) for a restricted one. Plain `pub`, a trait's
items and a trait impl's methods send none, so an absent `visibility` means
public from every worker. A TypeScript class or interface, and a Rust
struct, enum or trait, with type parameters carries `type_params`, and
a Rust one with a where clause `where`; a text cut to 80 characters ends in
`…`. A Rust enum or union node carries `rust_item: "enum"` or `"union"`,
whether or not it sends `cases`. A Rust trait node carries `associated_types`,
each name with its bounds as written (`Item: Clone`), and `associated_consts`,
each `{name, type}`, each only when there is one. A Rust trait impl's method
carries `impl_trait`, the trait path as the `impl` writes it (`Repo<String>`),
and the impl's own associated items: `impl_types`, each `{name, type}` as
written, and `impl_consts`, each `{name, type, value?}`, `value` sent only for
a literal; each list only when there is one, on every method of the impl.
A Rust module node carries `trait_impls`, every trait impl its file writes for
a project type, method-less ones and those of traits outside the project
included: each `{type, trait, types?, consts?, methods?, unsafe?, generics?}`,
`type` the canonical name of the type implemented for, `trait` as written,
`types` and `consts` as above, `methods` the names its functions declare,
`unsafe` and `generics` (an `impl<T>`) only when true. The worker reads one
file at a time, so an impl of a type another file declares is listed on its
own file's module, and a reader gathers them by `type`.
A mock template reads them all; the drift rules read none of them, and a
Rust double stays compile-checked, so `VISIBILITY_BREACH` stays silent for it.

#### Complete name lists

All of it optional. A TypeScript module node may carry `exports` and a class
or interface node `member_names`: the sorted names the worker read through its
type checker, so a core can tell a name that is gone from one that has no node
of its own (`export const`, `export { a as b }`, accessors, constructor
parameter properties, static members). `exports` names every export, the
default export as `"default"`, and follows `export *` and aliases; `member_names`
names every member the type declares or inherits. A class node may also carry
`private_names`, those of its `member_names` that are ECMAScript private members
(`#name`): a member named by the string `'#name'` is spelled the same but is
public, so a reader takes a `#` name as private only when `private_names` lists
it, and a class that sends none has none. A list is sent only when the
worker could read it, and a list that cannot be complete says so with
`exports_open: true` (an `export *` from a module that does not resolve, an
`export =`) or `member_names_open: true` (a base type that does not resolve, an
index signature). A reader judges a name absent only from a list that is
present, complete and not open; a node without one says nothing.

A Python class node may carry `member_names` and a module node `exports`, with
the same `member_names_open` and `exports_open` flags. `member_names` lists its
defs, class-body bindings, nested classes, the names in `__slots__`, `self.` and
`cls.` writes (`setattr` with a literal name included) and `_C__x` for each
`__x`; `member_names_open` is set when a name may come from elsewhere
(`__getattr__`, `__getattribute__`, `__init_subclass__`, a class keyword such as
a metaclass, a decorator other than `dataclass` or `final`, a base that gives no
`extends` edge other than `object`, `Generic[…]` and `Protocol[…]`, a base whose
name the module binds more than once, a non-literal `setattr`, a write to
`__dict__` or `vars()`, a class body with a `for`, `while`, `with`, `match`,
`exec`, `locals()` or a bare call, a module write to the class, the class
handed to a call other than a read-only builtin such as `isinstance`, its
name stored in another binding, a display, a `for` iterable or a
comprehension, or returned (`Alias = C`, `REGISTRY = {"c": C}`), a
rebinding of its name, or module-level `exec`, `eval`, `globals()` or
`vars()`). Type parameters (`class C[T]`) keep it closed. Inherited names come
from the class's `extends` edges: a reader takes a name as absent only when
every ancestor is in the scan with a list that is complete and not open, so an
external or open ancestor leaves it unknown. A Python class also carries
`"methods_rewritable": true`, only when true, where its methods or a
subclass's may not keep the signature their def writes: a metaclass other than
`type`, `abc.ABCMeta` or `enum.EnumMeta`, an `__init_subclass__`, a class
decorator other than `dataclass`, `final`, `total_ordering`,
`runtime_checkable` or `enum.unique`, the class written, handed to a call or
held by another name in its module, or a module that runs dynamic code. A reader carries it down the
class's `extends` edges, as it does an open list; a base outside the project
is not taken to rewrite. `exports` lists every top-level
binding in both branches of an `if` or `try` and the names a `global`
declaration hands the module; `exports_open` is set for `import *`, a module
`__getattr__`, `globals()`, `exec`, `eval`, `sys.modules`, and on every
package: a submodule becomes the package's attribute once imported, and is
never listed. Neither list holds a dunder name (`__x__`).

Any node may carry `test`, a boolean a worker sends when it knows better than
the path whether the node is test code. `true` gives it the test role
(`quality.test_module`) wherever its file sits, and `false` withholds the role
even where the core's path rule would give it. The Rust worker marks `true` on
items under `#[cfg(test)]`. The Python worker marks every node of every file,
one way or the other, when the root's pytest configuration declares
`python_files` (see [Python test doubles](../languages/python.md#test-doubles)).
A node without the attribute is judged by its path.

A Python worker reads one file at a time, so a write from another file adds a
name neither list holds. A Python module node may carry `foreign_writes`, each
name its file writes on a project module or class that another file declares,
sorted: `{target, name?}`, where `target` is the module's or class's reference
(`py:module:config`, `py:class:config.Settings`) and `name` the name written,
absent for a `setattr` whose name no literal spells. Only a target the file
reaches through an import counts, written as an attribute (`config.FLAG = 1`,
`Settings.debug = True`, `config.Settings.debug = True`, `del`, `+=`) or by
`setattr`; a target the worker cannot resolve to a project module or a class
one declares (its own module, a class nested in another, a module outside the
project), and a dunder name, give none. The writer's `reads` name the
target's file, so a change to either rescans the writer. A reader opens the
target's list on any entry, as a write in the target's own file does: no name
on it is judged absent, and a subclass inherits the open list. The def a
written name holds may be replaced, so its signature says nothing; an entry
without `name` may replace any def of the class (as `methods_rewritable`) or
of the module. An entry with `instance: true` writes an instance built right
there (`Far().x = 1`), which a reader does not follow: the target's list
stays as it is, and the target counts as naming `instance_write` below.

A Python class or module node may carry `unfollowed_writes`, sorted: the
patterns of a write the worker sees but does not follow, by the user's
decision of 2026-11-27, so a list may lack a name, or a def its signature,
without being marked open. On a class: `self_alias` (a method writes an
attribute through another name it binds its receiver to,
`me = self; me.x = 1`), `instance_write` (`C().x = 1` in its file),
`nested_class_write` (`O.I.x = 1`), `default_holder` (a function writes
through a parameter whose default holds the class, `def f(k=C): k.x = 1`),
`rebound_builtin` (the class handed to a call named like a read-only builtin
that the module binds to something else), `builtins_exec` (`builtins.exec` or
`builtins.eval` in the module) and `assigned_frame_hack` (a class-body
assignment that reaches a frame). On a module: `module_self_write`
(`import m; m.x = 1` inside `m`), `builtins_exec`, and `frame_write` (code
that may write a frame's `f_locals`, so a caller's locals: a store or `del`
through a subscript of it, a writing method such as `update`, or the mapping
bound to a name, handed to a call or returned; a read is none). A reader
reports a ghost or an arity mismatch whose target's lineage names one, and a
`constant` a test's local holds in a test that calls into, or whose file
imports, a production module naming `frame_write`, as a warning only, never
as a definite.

A PHP class, interface, trait or enum node may carry `member_names` too: the
methods it declares itself, its `@method` docblock names, its trait-use aliases
and an enum's built-ins. Inherited names come from its `extends`, `implements`
and `uses_trait` edges. A `uses_trait` edge may carry `visibility_changed`, the
method names whose visibility the trait use changes in place
(`use T { load as public; }`), omitted when there are none; a reader takes
those members' visibility as unknown.

#### Field lists

All of it optional. A class, interface, trait, type alias or Rust struct node
may carry `fields`: the fields a deserialiser fills, sorted by name, each
`{name, type?, required, line, visibility?, source_name?}`. `name` is the key
the deserialiser reads; `source_name` is the field's name in the source, sent
only when the two differ (a Rust serde rename), so a reader that writes the
type's literal uses it, or gives none. `type` is the type as the source
writes it, but with a PHP class name fully qualified, and is absent when it
writes none; `required` says whether a
deserialiser needs the key; `visibility` is `protected` or `private` for a
field so declared, and absent (public) otherwise. A reader takes a non-public
field as a known key, never as one a fixture must hold. A node that declares an enum (`enum` for TypeScript and PHP,
`class` for Rust and Python) may carry `cases` instead, each `{name, value?}`
sorted by name, where `value` is the backing literal as text, sent for every
case or for none. A node carrying `cases` is an enum, whatever its kind. A PHP
enum also carries `backing`: `string` or `int`, or `none` for a pure enum, so
a backed enum with a computed case, which sends no values, is never taken for
a pure one; a reader that finds no `backing` leaves it unknown. A PHP enum
that declares class constants also lists their names in `constants`, sorted
and uncapped, since `Enum::NAME` may name one instead of a case.

A list holds at most 64 entries. Past that it is cut and carries
`fields_truncated: true` or `cases_truncated: true`, and a reader never judges
it. `fields_open: true` says a wire name may differ from a field's name or a
field may come from elsewhere, and a reader then says nothing about the list.
A reader judges against a list only when it is present, well formed, whole and
not open; a node without one says nothing, and a worker that sends none stays
valid.

A TypeScript class, interface or object-literal type alias lists what its type
checker reads, inherited fields and those of a resolved intersection included;
methods, accessors, static members and `#private` fields are left out. A field
is not required when it is written `?`, its type is a union with `undefined`,
or a class field or constructor parameter property has an initializer.
`fields_open` is set for a base, heritage clause or intersection part the
checker cannot read or that is a type parameter, an index signature, or a
decorator on the class, any of its members or a class it extends. A
TypeScript enum sends a case's `value` when every member has a string or
number literal initializer (`-1` included), and no values otherwise. An
inherited field's `line` is the line of the declaration that inherits it.

A PHP class, interface or trait lists the fields it declares itself: its
instance properties and its promoted constructor properties, with class names
in `type` fully qualified. A field is not required when it has a default; an
untyped property defaults to null, and a nullable type alone does not make the
key optional. Inherited fields come from its `extends` and `uses_trait` edges,
as `member_names` do: a reader takes a list as whole only when every such
ancestor is in the scan, inside the project, with a list that is whole and not
open. An `implements` edge adds no field. `fields_open` is set for an
attribute or docblock tag from Symfony Serializer, JMS Serializer or Spatie
Data on the class or a field (`SerializedName`, `SerializedPath`, `Groups`,
`MapInputName`, `MapName` under any namespace). `__get` and `__set` leave the
list closed: a reader finds them as the type's own methods. A backed enum's
cases carry `value` when every case is a string or integer literal; a pure
enum's carry none.

A Python class sends a list only when its file shows what makes its
annotations fields: the `dataclasses.dataclass` decorator, or a base that is
pydantic's `BaseModel`, a `TypedDict`, or a class of the same file that is one.
A plain class, and a subclass of a class in another file, sends none. The list
holds the class's own annotated fields, `ClassVar`, `KW_ONLY` and a pydantic
`_private` name left out; inherited fields come from its `extends` edges as
for PHP, a `BaseModel` or `TypedDict` outside the project ending the walk. A
field is not required when it has a default; a pydantic `Field(...)` or
`Field()` with no `default` or `default_factory`, and `= ...`, stay required,
as does `Optional[X]` without a default in a file that imports a name only
pydantic v2 has (`ConfigDict`, `field_validator`, `TypeAdapter` and the like);
in any other file pydantic v1 may fill it with `None`, so an `Optional`, `X |
None` or `Any` field is required there only when written `...`. A field a
validator may reach before the type check covers (`field_validator` with mode
`before`, `wrap` or `plain`, v1 `validator(pre=True)`, `"*"` naming every
field, or a `BeforeValidator`, `PlainValidator` or `WrapValidator` anywhere in
its annotation) sends no `type`, since it may accept another kind; a field
validator whose field names cannot be read, or that names a field the class
does not declare, sets `fields_open`. A TypedDict key follows `total`,
`Required` and `NotRequired`. `fields_open` is set for an `alias`,
`validation_alias` or `serialization_alias`, a `model_config` or `class
Config`, a field call with `init`, `metadata` or `**`, an `InitVar`, a
constructor or a pydantic hook that may reread the input
(`model_validator`, `computed_field`), a decorator other than `dataclass`, a
class keyword (but a TypedDict's `total`), a base outside the project or that
the file cannot read, a name in an annotation or a bare-name value that may
hold an alias (a module binding that is no class, `TypeVar` or `NewType`, a
non-class symbol of another project module, or an unresolved name that is no
builtin), and the causes that open `member_names`, but for `__getattr__` and
`__getattribute__`. An `Enum` sends `cases`, with `value`
when every case is a string or integer literal and no `_missing_`, `__new__`,
`__init__` or `_generate_next_value_` in its same-file lineage may give another; an Enum whose members its body may not show sends none, and so does one with a nested class, a member before Python 3.13 and not after.

A Rust named-field struct that derives `Deserialize` (directly or through
`cfg_attr`) sends its fields, `type` as written; one without the derive sends
none, and a reader gives no list for a type with an `implements` edge to
`Deserialize`, whose hand-written impl may read another shape. A field is not
required when it is an `Option`, a `type` alias the same file declares of
one (`type Maybe<T> = Option<T>`, through other such aliases too), a bare type
parameter, or `#[serde(default)]`, `skip` or `skip_deserializing` on the
field (`default` also on the struct). A field read `with` or
`deserialize_with` sends no `type`. An `Option` field read
`deserialize_with` is sent not required, although serde then requires its
key: a reader stays silent on a missing one. A field's `name` is the key serde
reads: its own `rename = "x"`, or the `deserialize` name of `rename(serialize
= ..., deserialize = ...)`, else the struct's `rename_all` rule for
deserialising (`rename_all = "rule"` or `rename_all(deserialize = "rule")`)
applied as serde_derive's `RenameRule::apply_to_field` applies it, else the
field's name without `r#`. A `rename` or `rename_all` for serialising alone
changes nothing. `fields_open` is set for any other `serde` key not known to
keep the field names (`alias`, `flatten`, `tag`, `untagged`, `transparent`,
`from` and the rest), a `rename_all` rule serde does not know, a rename value
that is not a plain string literal, a second `rename` or `rename_all` (serde
reads a second one as an alias), a `rename` or `rename_all` a `cfg_attr`
applies unless that `cfg_attr` also holds the type's only
`derive(Deserialize)`, two fields read under one key, a
derive other than `Clone`, `Copy`, `Debug`, `Default`, `Eq`, `Hash`, `Ord`,
`PartialEq`, `PartialOrd`, `Serialize` and `Deserialize`, any other attribute
that may be a macro, a `cfg` on a field, a `cfg_attr` applying any of these,
and a second declaration of the same path. A Rust struct inherits no field, so
its list is taken as sent. A unit-only enum deriving `Deserialize` sends
`cases`, each `name` the variant's and `value` the string serde reads it from:
the variant's own `rename`, else the enum's `rename_all` rule applied as
`RenameRule::apply_to_variant` applies it, else the variant's name. Any other
serde key on the enum or a variant (`alias`, `other`, `tag`, `untagged` and
the rest), a rename the struct rules above would open on, or two variants read
from one string, and it sends none; so do any other enum, a tuple or unit
struct and a union.

#### Repeated edges

A worker reports an edge once per site it saw: `helper(); helper();` is two
`calls` facts. The core collapses them after resolving both ends, so the graph
holds one edge per kind, source node, target node and owner key, and for
`mounts` one per `prefix` attribute as well (a router mounted under two
prefixes answers both). Within a group:

- The surest occurrence wins: the higher `confidence` (`certain` over
  `probable` over `possible`), then an occurrence without `speculative: true`
  over one with it, then the earliest evidence. Its `origin` and `confidence`
  are the edge's.
- The attributes are the union of every occurrence's, the winner's value
  standing on a key two occurrences disagree on. `speculative` is the winner's
  alone.
- For `imports` and `re_exports`, when any occurrence carries `type_only`, the
  edge gets `type_only_variants`: every `type_only` value seen, sorted, a
  missing marker counting as `false`. One runtime import among them keeps the
  dependency real.
- The evidence is the winner's span, so the edge's line points at the site
  that earned its confidence, and the edge's stable id hashes that evidence.

The rule does not depend on the order facts arrive in, so a worker need not
sort or merge its edges, and an incremental scan collapses exactly as a full
scan does.

#### Test facts

A worker that reads test files may send `test_double` and `test_case` nodes and
the `doubles` edge. All of it is optional: the protocol stays at `1.0`, a
worker that sends none of it stays valid, and the core ignores what it does not
know. The attributes are `testDoubleAttributes` and `testCaseAttributes` in
`schemas/scanner/v1/contribution.schema.json`.

- `test_double`, named `<file>#double:<line>:<col>`: a mock, spy, stub or fake.
  `framework` (`vitest`, `jest`, `phpunit`, `mockery`, `pest`, `prophecy`,
  `unittest`, `pytest-mock`, `pytest`, and Rust's `mockall`, `faux`, `mry`,
  `mockers`, `mockiato`, `mocktopus`, `mock_derive`, `galvanic` or
  `hand-written`), `pattern` (how it was made, such as `vi.mock`,
  `vi.spyOn`, `vi.fn`, `object-literal`, `proxy`, `manual-mock`; a Python worker writes
  `<module>.<callable>`, such as `unittest.mock.patch.object` or
  `pytest_mock.mocker.patch`; a double of pattern `manual-mock`, whose
  members carry api `mockFactoryKey`, is a `__mocks__/` file that stands in
  for the module beside it, and core does not read that file as a test file
  on request), `target`
  (`{kind, specifier?, export?, member?}`, `kind` one of `module`, `class`,
  `instance-member`, `global`, `unknown`; a virtual module mock, made with
  `{ virtual: true }`, names no file and carries no `specifier`), `automock`,
  `invocations` (call sites of the double in its file), `test_case` (canonical
  name of the enclosing test, optional) and `members`: the members the test
  configures, each
  `{name, line, api, params?, returns}` where `api` is how the test names the
  member (`spyOn`, `mockFactoryKey`, `objectLiteralKey`, `instance-member`,
  PHPUnit's `method`, `configured`, `partial` and `addMethods` (a name the
  double adds to its class, which is never a ghost; PHPUnit 9's
  `setMethods()` sends its names so, as it adds any the class lacks),
  Mockery's `shouldReceive` and, for a member a spy assertion names,
  `shouldHaveReceived`, `prophecy`, Python's `patch`, `patch.object`,
  `patch.multiple`, `patch.dict`, `spy` and `setattr` (the name the patch form
  or `monkeypatch.setattr` replaces), `attribute` (a name read through a
  spec'd handle) and `assigned` (`m.x = v`, `configure_mock` or a constructor
  keyword, recorded only under `spec_set`), Rust's `expect` (mockall's and
  mockiato's `expect_<m>()`, mockers' `expect`), `context` (mockall's
  `MockS::<m>_context()`), `when` (faux), `mock` (mry's `mock_<m>`), `mock_fn`
  (mocktopus), `given` (galvanic) and `impl` (a hand-written fake's method), or
  `unknown`), `params` is the signature shape
  above and each `returns` entry is `{api, line, once, assignable, typed}`
  (`assignable` is `true`, `false` or `"unknown"`). A member may carry
  `replacement`, what replaces it when that is no stub: `raises` for one that
  only raises (`side_effect=AssertionError(...)`, a function whose body only
  raises or throws), `wraps` for one that calls the original (`wraps=`,
  `mocker.spy`, a function calling a name bound to the original); the Python
  worker sends both and the TypeScript worker `raises` for a
  `mockImplementation` that only throws. A Python member a patch replaces may
  carry `seam`, another private member the test calls on the same receiver.
  A member may also carry
  `called_with`, the argument-list assertions on it, each
  `{api, line, count, spread, keywords?, negated?, literals?, refused_arguments?}` (`count` arguments listed, `spread` when one is a
  spread so the real count is open; `keywords`, the keyword names among them in
  source order, which Python sends. A reader that finds a malformed `keywords`
  keeps the matcher and takes it as `spread`, since a count holding unnamed
  keywords cannot be bound; `negated`, `true` when the matcher is called
  through `.not`, which the TypeScript worker sends: a negated matcher that
  lists fewer arguments than the member requires cannot fail, so a reader
  takes it as a vacuous assertion, not as drift of the signature;
  `literals`, which the PHP worker sends, one entry per listed argument in
  order: `{type, value}` for a string or integer literal (`type` `string` or
  `int`, `value` its text, a negative integer with its sign), null for any
  other argument, sent only when one is a literal and never for a spread list;
  a reader drops a `literals` of another length than `count` and keeps the
  matcher; `refused_arguments`, which the TypeScript worker sends without
  `literals` (only the PHP worker sends `literals`), the listed
  literals its checker finds the member's declared parameter types refuse,
  each `{position, parameter, argument, declared}` (the parameter's 1-based
  position and name, the literal's source text, the parameter's type), in
  order of position and only when one is refused; a reader drops a malformed
  list and keeps the matcher), and a `returns` entry may carry `type`, the
  pinned value's own type as the worker names it: a non-empty string, which
  the PHP worker spells `int`, `float`, `string`, `bool`, `null`, `array`,
  `closure`, `class:<FQCN>` or `unknown`, and the Python worker `int`,
  `float`, `complex`, `str`, `bytes`, `bool`, `None`, `list`, `dict`, `set`,
  `tuple`, `callable`, `class:<qualname>` or `unknown` (the TypeScript and
  Rust workers send none). A reader takes a spelling it does not know as
  unknown. For a class built into the language a `returns` entry may carry
  `type_ancestors`, every class and interface it extends or implements as
  the worker's runtime reflects them (the PHP worker runs Reflection on PHP's
  own classes only, never on a project's). A PHP `returns` entry may also
  carry `constant`, `{class, name}`, when the value is a class-constant fetch
  `Foo::BAR` (the class fully qualified), which may name an enum case. A
  TypeScript `returns` entry may carry `promise_on_sync`, `true` when the pin
  hands back a promise from a member whose declared return holds none
  (`mockResolvedValue` on `latest(): string`), with `assignable` then
  `false`. A
  `test_double` may carry
  `allows_protected` (`true` when the framework lets the double stub protected
  members, as Mockery's `shouldAllowMockingProtectedMethods()` does),
  `compile_checked` (`true` on a Rust double: a reader must not judge drift on
  it, the language's compiler rejects any mismatch), and
  `also_implements`, the further classes and interfaces the double is made to
  be, fully qualified (Mockery's `mock(A::class, B::class)`), or
  `also_implements_open: true` when the worker could not name them all. A
  reader drops a malformed `called_with` entry, `type`, `type_ancestors`, `constant`,
  `allows_protected` or `compile_checked` (read as false) and keeps the
  double; a malformed `also_implements` leaves what the double implements
  unknown.
- `test_case`, named `<file>#test:<line>` (a second test that starts on the
  same line `<file>#test:<line>.2`, a third `.3`, and so on): `name`,
  `production_calls`, `subjects` (canonical names of the production modules
  those calls land in), `should_panic` (optional), `fails` (optional, `true`
  for a test the runner expects to fail, Vitest's `it.fails`: it passes only
  when an assertion fails, so a reader judges none of its assertions, nor a
  double it answers for, a tautology) and `assertions`, each
  `{api, line, negated?, operands}` (`api` is the matcher's name; `negated` is
  `true` when the matcher is called through `.not`) with operands
  `{source, text?, value?, double?, unconfigured_spy?, fake?}`, `source` one of
  `mock-config`, `mock-call`, `production`, `literal`, `parameter`, `unknown`.
  `fake` (optional, TypeScript) is `true` on an `unknown` operand the test made
  as a stand-in that names no double: an import a hoisted module mock's factory
  makes a `vi.fn()`, or an object literal of `vi.fn()`s; a reader takes a
  malformed one as absent.
  `text` is the operand's own source text, left out when evaluating it again
  could give another value: when any part of it is a call, a `new` or a tagged
  template. `value` is, for a stubbed operand, the source text of the value the
  stub was configured to return, and for a `literal` local the worker follows to
  the one literal it holds, that literal's source text.
- `doubles` edge: from a `test_double` to the production class, interface,
  function, method or module it replaces, with the confidence the worker has in
  that link. A `contains` edge ties a module to its doubles and test cases.
- `calls` edge: may carry `callable: true` when the code hands the target
  method on as a callable value rather than calling it there (PHP's
  `[$repo, 'save']`, `[Repo::class, 'save']`, `'App\Repo::save'`,
  `Closure::fromCallable()` of one of those, or `$repo->save(...)`;
  `callsAttributes` in the schema). Whatever it is handed to may call it with
  more arguments than it takes, as `array_walk()` passes a third, so a reader
  holds no count above the method's parameters against it, though a count
  below what it requires still is. Only an edge from production counts: one
  whose source node is test code (a data provider's row, an
  `assertIsCallable()`) hands nothing to the code under test. The PHP worker
  sends one, as a probable, speculative edge kept only when it resolves, for
  an array callable passed straight to a function or method call, and for a
  string callable passed to `Closure::fromCallable()` or to a PHP function
  known to take a callback (`array_map()`, `usort()`, `call_user_func()` and
  the rest); a value given to `new`, returned, yielded or assigned is none. A
  Python `calls` edge to a method may carry `unbound: true` when the call
  names the method through its class (`Repo.save(repo, x)`, `Base.save(self,
x)`), which hands the receiver to `self` as an argument: a double that
  replaces the method on the class records it, so a reader takes a matcher or
  a `side_effect` that lists it as fitting, and one argument more as not. A
  static or class method called through its class is marked too. Only an edge
  from production counts.

A fact whose attributes break the schema is dropped by the readers rather than
failing the scan.

#### Route nodes

A `route` node carries the same three attributes whichever worker emits it,
as `routeAttributes` in `schemas/scanner/v1/contribution.schema.json` states:
`framework`, `methods` (the upper-case methods it answers, as a list, `ANY` for
every method) and `path` (the path as the code declares it). The core reads only
these names, so a route that spells them otherwise matches no endpoint.

A contribution may also carry `content_hash`: the lowercase SHA-256 hex of the
raw bytes the worker read for that contribution's file, exactly as they came
off disk, before any decoding, byte-order-mark stripping or newline
normalisation. A worker that sends it declares the `content_hash` capability.

The core compares it against the hash discovery recorded for the file and
fails the scan with `KNOSSOS_SCAN_SNAPSHOT_CHANGED` when they differ, because
the facts were then parsed from content no stored hash describes. That catches
a file that changes and changes back while the scan runs, which a later re-read
cannot see.

The hash covers the bytes a contribution's own file was parsed from, and only
those. Derive that file's nodes, edges and local name resolution from exactly
those bytes: if you read the same file a second time, for example to index its
declarations for another file's imports, never use that second read for the
file's own facts. Declarations read from other files to resolve an edge's
target are outside what the hash covers; the `input_hashes` field below closes
that gap for a worker that declares it.

A worker declaring the capability attaches the hash to every contribution for
which it read bytes, including one that only reports a syntax error. It omits
the hash only when the read itself failed, and such a contribution must carry
no nodes or edges. Facts without a hash from a declaring worker are refused as
`WORKER_CONTRIBUTION_INVALID`, and that refusal degrades the worker's whole
language for the scan: none of its contributions from that scan reach the
graph. A contribution with no hash, no nodes and no edges from a declaring
worker is kept, so its diagnostics still reach the graph, but it is never
cached, and the next scan asks for that file again.

Bump your worker's version when you start declaring `content_hash`. A cache hit
is served without being verified again, and cached contributions are keyed on
the worker version, so entries your worker wrote before it hashed are only
purged by a version change.

The byte-order mark is the usual way to get this wrong: a runtime that strips
it while reading text hashes different bytes than discovery did, and every
scan of such a file fails. Hash the buffer, then decode it.

A result may also carry `input_hashes`: an object mapping every project file
the worker read while deriving that request's facts to the lowercase SHA-256
hex of the raw bytes read, or to `null` when a read was attempted and failed,
or a lookup that decides facts found nothing there (see keying reads, below).
This covers files the worker read for another file's sake, as well as the file a
contribution describes: a module index built by reading every module to
resolve one file's imports, or a type checker that loads a whole program to
check one of its files. A worker that declares the `input_hashes` capability,
separate from `content_hash` so a third-party worker is unaffected, promises
to send the field on every result.

A worker can read one path more than once within a request, for example once
to resolve an importer and again for that file's own contribution. When those
reads disagree, whether two different hashes or one read that succeeded and
one that failed, the worker must report the path as `null`. At least one of
the reads then differs from what discovery hashed or failed, and either may
have fed facts, so keeping one value would leave the other read unverified.
Reads that all produced the same hash report that hash.

The core decodes and verifies whatever `input_hashes` contains whenever a
result carries it, whether or not the worker's manifest declares the
capability, because a hash is evidence of a changed tree whoever sends it. A
malformed field is refused whether or not the capability is declared. A worker
that never sends the field is untouched by any of this, same as a worker that
never sends `content_hash`. Declaring the capability changes only one thing: an
absent field then becomes a violation the core would otherwise say nothing
about, per the next paragraph.

The core compares every path the result names against what discovery recorded,
the same as it does for `content_hash`. A path discovery does not track is
not compared with discovery: it is re-read when the scan commits, as described
below, and a dependency outside the scanned tree has no key at all. A hash that
differs from discovery's, or a `null` for a path discovery does track, fails
the scan with `KNOSSOS_SCAN_SNAPSHOT_CHANGED`, the same as a `content_hash`
mismatch, regardless of declaration. A worker that declares the
capability but omits the field, or sends one that is not an object keyed by
path, is refused as `WORKER_RESPONSE_INVALID` and degrades its language for
the scan, whether or not the request read anything: an empty result still
carries `input_hashes` as `{}`. A worker that does not declare the capability
and simply omits the field triggers none of this.

#### Attributing reads to a contribution

`input_hashes` says what a request read as a whole. A worker that also says which
file each contribution came from lets the core invalidate only the contributions
that depended on a changed file. A worker that declares the `read_attribution`
capability sends `reads` on every contribution: an object mapping each file that
contribution's facts were derived from to the lowercase SHA-256 hex of the bytes
read, or to `null` for a path probed and not found. A file that reads nothing
beyond itself sends `{}`. It may also send `reads` on the result, for reads
shared by every file of the request, such as a configuration file or a global
declaration.

The result's `reads` can outgrow the one line a result travels on, as
`input_hashes` can: everything a type checker read for a dependency's
declarations is shared by every file of the request. A `scan/input_hashes`
part (below) may carry a `reads` object beside its `input_hashes`, holding
part of the result's `reads`, and its `input_hashes` may then be `{}`. The core
merges every such part with the result's own `reads` under the rule it applies
to `input_hashes` parts: a path two of them report with different values
becomes `null`. A part may carry an `unattributed_reads` object the same way,
merged into the result's field of that name and never into `reads`.

Every entry in any `reads` must also appear in the result's `input_hashes` with
the same value; a worker reporting one that `input_hashes` does not confirm, or
omitting `reads` from a contribution after declaring the capability, is refused
as `WORKER_CONTRIBUTION_INVALID`. A worker that does not declare the capability
is treated as if every file depended on every entry of `input_hashes`, so its
contributions are invalidated by a change to any of them.

Every entry of `input_hashes` must also be named by some `reads`, on a
contribution or on the result, or by the result's `unattributed_reads`, unless
it is a file the request named, whose own bytes its contribution's
`content_hash` covers. A read named nowhere would invalidate nothing when it
changes, so an attributing worker that leaves one out is refused as
`WORKER_CONTRIBUTION_INVALID`. Put a read no single file caused, such as a
dependency's declaration another one imports, on the result.

##### The read table

The files of one program read much the same manifests and declarations, so
their `reads` maps repeat the same paths and 64-character hashes file after
file. On a large project that repetition is a quarter of the reply. When the
`accepts` list of `initialize` names `read_table`, a worker may state each
path and hash once instead:

```json
{"jsonrpc": "2.0", "method": "scan/read_table", "params": {"rows": [["package.json", "9f86…"], ["src/missing.ts", null]]}}
{"jsonrpc": "2.0", "method": "scan/contribution", "params": {"owner_key": "…", "reads_ref": [0, 1], "nodes": [], "edges": [], "diagnostics": []}}
```

Each row of a `scan/read_table` notification is a path and the SHA-256 read
there, or `null`. Rows are numbered from zero across every such notification
of the request, in the order sent, and the table ends with the request. A
contribution then carries `reads_ref`, the numbers of the rows it read, in
place of `reads`; the core rebuilds the map before it checks anything, so
every rule above applies to it unchanged. A row must be sent before the first
contribution that names it. A path read again with another value gets a new
row, and a contribution names the one it saw.

Refused as `WORKER_CONTRIBUTION_INVALID`: rows that are not a list of such
pairs, a contribution with both `reads` and `reads_ref`, a row number no
notification has sent, and a `reads_ref` naming one path through two rows with
different values. The result's `reads` and `unattributed_reads` stay maps. The
packaged TypeScript worker uses the table; the others send maps.

A worker whose programs load project files beyond the ones a request names
reads for those files too: an importer's import chain, a config's whole
`include`. Such a file has a contribution of its own in the core's cache, and
when a config lists the file, that contribution was derived in the config's
program and names what the file read there, so a request building that same
program owes nobody those reads. Report them as `unattributed_reads` on the
result, the same shape as `reads`. The core confirms each entry against
`input_hashes`, counts it as named, and stores it for no file and no group.
That is the only case. The same file loaded into another program resolves
under that program's paths, aliases and manifests, and the read that decides
where an import lands there is one its own contribution never names: keep it
on `reads`. A file no config lists is emitted by whichever config's program
reaches it first, or else by the fallback program of its own group, so no
program can claim its reads as that contribution's own: keep them on
`reads` in every program, the fallback program included. Keep on `reads` also
what every file of the request genuinely shares: a config and what it
extends, a manifest read to resolve, a global declaration, and the reads of a
file the core never discovered, since no contribution names them. The
`unattributed_reads` map can outgrow one line as `reads` can, and travels in
`scan/input_hashes` parts the same way, under its own field name.

A worker that fails on a file after naming only part of what that file read
marks the contribution `reads_partial: true`. Such a contribution, and a file
the core left out of the graph because its answer was too large, cannot name
what the file re-exports, though an importer may name only the file and rely
on it. The core therefore rebuilds such a contribution, and everything that
read it, on any change its worker's languages see. The packaged Python worker
marks a file whose collection failed. The packaged TypeScript worker does not
set it: what a failed program read that no contribution names goes on the
request's shared `reads`, and an importer names the declaration files the
checker resolved for it, not only the file it imports.

A contribution may carry a `surface`: the lowercase SHA-256 hex of everything
another file can learn from this one beyond its bytes. A
rebuilt file is a change to every file that read it, and those to their own
readers, unless its contribution was stored with a surface. The core then
rebuilds the readers of the files whose bytes changed, compares each rebuilt
file's surface with the stored one, and goes on to that file's readers only
where the two differ or the new one is missing. A worker that sends it must
therefore keep two rules: a fact that depends on a file names that file in
`reads`, even when the file was reached through another that only passes it
on, and whatever one file's facts take from another, beyond its bytes, moves
the surface. The surface must not depend on which files a request scans. A
contribution without one, or with `reads_partial`, reaches its readers
whenever it is rebuilt.

The packaged Python worker sends it: the module's id, its top-level names with
what each one refers to, and for its own functions and classes what they
return, the attributes and bases of a class, whether it declares `__init__`
and whether it is a protocol. Modules that import each other are declared
together, so each has one surface whichever of them is read first.

The packaged Python worker uses `unattributed_reads` for the reads a module
makes for itself. A module's declarations include what it re-exports, so an importer
that uses them depends on the re-exported modules too. When the module is one
of the request's `source_files` and its own scan declares it (the worker names
a module by the file an import finds, so every spelling of the import gives
the id that file's own scan gives it), its own contribution names those
modules, and the importer names only the module's file and the probes that found it: a change to a
re-exported module rebuilds the module, which rebuilds the importer when the
module's `surface` changed. The
module's reads for the re-exports go on `unattributed_reads`. A module that
discovery left out, such as one under `vendor/`, has no contribution of its
own, so its importer names what it re-exports as well. The request's `reads`
hold the probe that found no `src/__init__.py`, which decides whether `src/`
is a source root and so every module id below it; a marker that is present is
not recorded, and deleting it is a layout change the core rebuilds every
Python file for.

The packaged Rust worker reads every file of the request's `source_files` to
build its declaration index, whichever files the request names. Each
contribution names the files of every module above each name its walk looked
up, found or not, and of every module above its own, with `null` for each path
such a file could have that does not exist, plus the crate roots of the package
whose `src/` holds it. The manifests are the request's `reads`; the files read
only for the index go on `unattributed_reads`. Those reads are direct: a Rust
file's facts depend on the bytes of the files it names and on nothing those
files read in turn. For the packaged Rust worker the core takes this from its
own worker descriptors, and an owner of that worker that a scan rebuilds
reaches its readers only when its own bytes changed, not transitively. Every
name is looked up below its crate root, so editing a crate's `src/lib.rs`, or
adding its `src/main.rs` or `src/lib.rs`, rescans the whole crate. A Rust file
that does not parse keeps an attributed row with no reads: it has no facts,
so nothing but its own bytes can change it.

For a Rust target inferred from its path, such as `tests/checks.rs`, the worker
lists the roots that declare it as a module. A single declaring root determines
what `crate` names. Another root can add a declaration at any time, even when
the file previously had no parent. When a lookup consults the declaring
root or searches for a parent through `super`, the worker marks the inferred
target `reads_partial: true` so Rust input changes refresh its contribution.
The core also refreshes readers of that target because its re-exports can
change even when the file itself stays the same. Targets that never consult
their parent keep ordinary direct reads.
Explicit manifest targets keep their own roots.

A file discovery hashes for the first time reaches every owner that read it
while discovery left it out, whatever bytes that read saw: the Rust index
holds no file discovery left out, and a Python importer names what such a
module re-exports itself, so the file joining the project changes their
facts even when its bytes did not change.

No read can name a file that did not exist anywhere a worker looked, and for
some languages a new file still changes what other files mean: a script that
declares global names any file may use. A worker for such a language also
declares `added_files_affect_all`. Then a discovered file of its languages that
has no cached contribution and is new since the last scan rebuilds every
cached contribution of that worker; an edited or deleted file stays as precise
as the reads. The packaged TypeScript worker declares it. For the packaged
workers the core takes this from its own worker descriptors when it plans a
scan, before any worker has started, so that a rebuilt file still reaches its
readers in other languages; the manifest capability states the same thing to
anyone reading the handshake, and the core does not consult it.

A worker also says what each file could see without an import, whether or
not it declares `added_files_affect_all`. Each contribution then carries `program`, the key of the program its
facts were derived in (the packaged TypeScript worker uses the tsconfig path,
or `fallback:` and the directory for a file no config includes), and
`environment`, the lowercase SHA-256 hex of the global declarations that
program held: one line per file of the program that declares globally (a
script, a module that augments the global scope or another module, a UMD
global, a type library a config names), the path, a NUL and the hash
`input_hashes` carries for it (empty for `null`), sorted and joined with
newlines. The packaged TypeScript worker also adds one line per pair of files
the program describes where a call in the first hands a function of the
second an object literal to destructure into a parameter with no declared
type: a NUL, the caller's path, a NUL and the callee's path. The
callee's reads name each file that already does, so only a file that starts
to changes the digest ([TypeScript](../languages/typescript.md#dispatch-the-checker-cannot-resolve)).
Both are kept with the cached contribution. The result also carries
`environments`, an object mapping the key of every program the request built
to its digest, since a program built for a file another program emitted
labels no contribution of its own: the packaged TypeScript worker builds every
config's program whose own root files hold a requested file, whichever config
describes that file, so an edit that imports a global script into a file two
configs include reaches both. After a scan builds a program, the core
rebuilds every contribution it reused from an earlier build of that program
whose `environment` differs, or is missing, and everything that read it, in
other languages too, and repeats the comparison for every program a later
pass builds until a pass finds nothing new. A contribution derived in no
program, such as a file the worker could not scan, carries neither field. A
deleted file of such a worker rebuilds every one of its contributions, since
the program that held a deleted global may not be built again in that scan.

A file no config lists has no program of its own: whichever config's program
reaches it first through imports emits it, and a program built for the files
no config describes, whose key starts with `fallback:`, takes what none did.
Such a program emits only the files of its own group, the files that sit
under the same config or package directory: it may reach a file of another
group through an import, but that file is emitted by its own group's program,
which holds the whole group whatever the imports say, so neither the order
the groups are built in nor an import between two unlisted files decides
which program describes one. The facts of a file a config's program reached
still follow the imports of other files, which no read of its own records.
Mark such a contribution `listed: false`; leave the field out of every other
contribution, so a payload already cached keeps its bytes. Once a
scan rebuilds any contribution derived in a program a config describes, or
one derived in no program, the core rebuilds every reused contribution so
marked, and everything that read it, in other languages too. A change that
reaches only files a `fallback:` program emitted rebuilds nothing more: a
config's program is driven from its root files and their imports, which hold
no such file, and a fallback program holds its whole group whatever the
imports say. The packaged TypeScript worker marks a file no tsconfig lists
among its root files, whether a config's program reached it or the fallback
program of its group emitted it.

The packaged Python worker labels every contribution that holds facts with
the program `python` and the digest of its source roots: the bare root, then
`src/` when it holds no `__init__.py` (the src layout) and each directory the
root `pyproject.toml` says its packages live in, in the order imports search
them, one per line. A new `src/` is a source root no import could have probed,
and the digest is what makes it reach every file. A deleted `src/__init__.py`
turns `src/` into a source root, renaming every module below it, and none of
those files need have read it, so the core rebuilds every Python contribution
when it is deleted, from its own worker descriptors, as it does for an added
file of a worker that declares `added_files_affect_all`. An added one needs
no such rule: the worker read its absence, and every file of the request
shares that read. The root `pyproject.toml` is a shared read too, by its hash
or as `null` when it is absent: the core's configuration hash covers it only
while discovery records it, and a gitignored one decides the source roots all
the same, so an edit, creation or deletion of it rebuilds every Python file
either way. Any other top-level directory is no source
root, so creating or deleting one, or a package marker in it, reaches only
the files that probed it.

A program's environment must not follow the request: the packaged TypeScript
worker receives `source_files`, every discovered file of its language, and
roots a program for files no config includes on every such file of the same
package, not only the ones requested, so a test sees the globals its setup
declares whether or not the setup was requested with it, and an ordinary edit
beside such a file triggers no second pass.

One decoding limitation to know about: an object keyed only by consecutive
integers starting at `"0"` is indistinguishable on the wire from a JSON array,
and decodes to one, so it is refused as malformed rather than trusted
unverified. A worker that reads root-level project files literally named `0`,
`1`, and so on, and nothing else, in one request degrades its language for
that reason alone. In practice this only matters for a project with files
named that way.

The map can outgrow the one line a result travels on: a type checker reads its
whole program to check one file, so a request naming one file of a program of
ten thousand files reports ten thousand entries, about a megabyte, however
small the batch. A worker whose map may grow that large sends it in parts. Each
part is a `scan/input_hashes` notification sent during the request, before its
final result:

```json
{
    "jsonrpc": "2.0",
    "method": "scan/input_hashes",
    "params": {
        "input_hashes": {
            "src/a.ts": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
            "src/b.ts": null
        }
    }
}
```

A worker may send any number of parts, each an object of the same shape as the
result field and each well under the line limit; the packaged workers cap a
part at 256 KB of serialized entries. The final result
still carries `input_hashes`, holding the last part or `{}`, and for a worker
that declares the capability that field remains the marker that it finished
reporting: parts followed by a result without the field are refused as a
missing field. The core merges every part of a request with the result's field
under the same rule a worker applies to repeated reads: a path two parts, or a
part and the result, report with different values becomes `null`. Each part is
validated as the result field is, and a malformed one fails the request as
`WORKER_RESPONSE_INVALID`. Parts from a worker that does not declare the
capability are still verified.

Part frames are not counted against the request's output limit, because the
map's size follows the files a request read rather than the files it named, and
splitting the batch could not shrink it. They have a budget of their own,
64 MB per request by default (`WorkerLimits::$maxInputHashesBytes`), sized for
the largest tree a scan accepts: exceeding it fails the request as
`WORKER_RESPONSE_INVALID`, which degrades the language and is never retried as
a smaller batch. A map bounded by its batch still needs parts: the packaged PHP
worker reports little more than the files it was asked for, but a batch of 400
files with long enough paths outgrows one line, so it splits its map the same
way. The packaged Rust worker's maps follow the project's Rust files, and it
splits `input_hashes`, `reads` and `unattributed_reads` alike.

#### Keying reads in `input_hashes`

The core compares each entry with the file discovery hashed at that path, so an
entry only protects a scan when its key names the path discovery saw. Discovery
reports regular files only, never follows a symbolic link, and never descends
into a linked directory. Key your reads by these rules and a tree that is not
changing never fails a scan, while a file that changes and changes back during
one does.

- **A read that succeeded** goes under the location the kernel's lookup
  reached, as a path relative to the root, with the hash of the bytes read.
- **A read that followed links** also goes under every link it followed inside
  the root, and under each such link joined with the path components that were
  still to be walked below it. The first of those is the path as your worker
  wrote it. A joined path, and a link followed as the last component, take the
  read's value. A link followed with components still to walk below it takes
  the value the link names as itself, whichever file below it was read: `null`
  when it leads to a directory or to nothing, and the hash of the file within
  the byte cap when it leads to a file, so the walk failed below it. Leave
  out a joined path that still holds a `..`, because only the kernel's lookup
  could apply it, and leave out anything outside the root. A discovered file
  swapped for a link to another file, or a discovered directory swapped for a
  link to another directory, is then checked against its own hash. Resolve
  links component by component, the way the kernel does, applying a `..` after
  the link before it has been followed: collapsing `a/link/../b` as text names
  a different file.
- **One key, one value.** The core re-reads every key discovery did not hash
  when the scan commits, and fails a scan in which two requests report one key
  with two values. On a tree that is not changing, give each key the value its
  path has, whichever read or probe reached it: the hash of the in-root regular
  file it resolves to within the byte cap, or `null`. The packaged TypeScript
  worker reports `node_modules` reads this way. An existence probe that finds a
  file present through a link hashes that file for the link's keys, so a
  package probed through a pnpm-style link in one request and read through it
  in another reports the same values in both. A worker may instead report
  `null` under every link key, in every request, since a `null` is valid for a
  path reached through a link; the file the walk reached is still keyed and
  verified at its own location. The packaged Python worker does this.
- **A read your worker refused** (over the byte cap, or resolving outside the
  root) goes under the same keys as `null`: the facts that needed it were
  computed without it.
- **A requested file whose read failed** for a filesystem reason (it is gone,
  is not a regular file, or is over the byte cap) goes under the requested
  path as `null`, and its contribution under that path's own owner key carries
  no facts. A refusal by policy, such as an extension your worker does not
  scan, says nothing about the tree and goes unreported.
- **A requested file refused on its content**, such as an extensionless
  script whose shebang does not name your language, was routed to your worker
  because discovery read that content differently. Report it under the
  requested path with the hash of the whole file, read once more within the
  byte cap and judged again on those bytes, or as `null` when that read fails,
  is over the cap, or now names your language. A stable tree matches that
  hash, so a script your rule and discovery's happen to judge apart costs only
  its diagnostic, while a script swapped for another one and restored around
  your probe fails verification. The packaged PHP, Python and TypeScript
  workers do this.
- **A requested file that resolves to a path other than the one requested**
  (discovery never follows a link, so this can only happen when a component of
  the requested path became a link since discovery ran) may be reported either
  way: as `null`, the same as any other failed read of that path, or as the
  hash of the bytes your worker actually read from wherever the walk ended,
  keyed under the requested path. Both keep a stable tree safe. A `null` never
  matches a discovered file's hash by chance, so it always fails verification
  and the language degrades. A hash of the wrong file's bytes fails
  verification too, unless the file the link now points to holds the same
  bytes discovery hashed for the requested path, in which case the facts your
  worker computed from it are the correct facts anyway. Choose whichever your
  worker already has cheaply to hand: the packaged PHP, Python and Rust
  workers read through the link and report the hash of what they read; the
  packaged TypeScript worker does not follow it and reports `null`.
- **An existence check whose answer decides facts**, such as a module
  resolution candidate, a realpath, or a check for a package marker, goes under
  the keys of its walk as `null` when it finds nothing or finds something that
  is not a file. When it finds the file, leave the location itself to the read
  that follows, and give the walk's link keys the values a read through the
  same path would: the hash of the file within the byte cap under the joined
  paths and a link followed as the last component, and a link followed with
  components below it as above. A check that recorded `null` there while a read
  in another request recorded the hash would fail every scan of that tree. The
  alternative is `null` under the link keys for the check and for every read
  through the link, as the packaged Python worker records them: its index
  checks a module before each read, and the two disagree into `null`.
- **Reads that disagree** about one key within a request, in hash or in
  whether they succeeded, go under that key as `null`.

The core checks every path discovery hashed: the discovered source files, and
the project units beside them, the manifests and configuration files such as
`package.json`, `tsconfig.json`, `Cargo.toml`, `pyproject.toml` and
`composer.json` (a manifest discovery read but could not parse is checked too).
Record a read of one of those like any other read: the hash of its raw bytes
under the walk's keys, or `null` when the read failed or went over the cap. A
key that names a checked path with the wrong value fails every scan of that
tree. After every worker has returned, the core also re-hashes each of those
paths, units included, and fails the scan when one no longer matches.

Every other key, a path discovery did not hash, is verified when the scan
commits, after the discovered paths. A hash must still equal the SHA-256 of
the in-root file the path leads to, read within the byte cap. A `null` is valid
only while the path is absent, not a regular file, reached through a link, or
over the cap: a `null` for an in-root, readable regular file fails the scan.
So an extra `null` is not free. Report one only for a read or check that
really failed or found nothing.

#### Known limits

- A file discovery never hashed (below `node_modules`, in an ignored path, over
  the cap, or not a recognised manifest, such as an `extends` target not named
  `tsconfig*.json`) is verified at commit against a re-read, and successful
  worker reads are retained as dependency inputs for freshness. A later change
  to a recorded declaration marks the graph stale and forces cached importing
  files to be rebuilt. Failed or refused reads remain commit-only evidence,
  since they have no dependency bytes to compare.
- On a case-insensitive volume, a worker's key and discovery's path can spell
  the same file differently. The core compares paths exactly, so such a read
  is not checked against discovery's hash, only re-read at commit like any
  other undiscovered key.
- The tree can change between a worker's walk of a path and its read. The read
  is still verified: it hashes the bytes it actually got and records them under
  the walk's keys, where they disagree with discovery's hash unless they are
  the same bytes, in which case the facts are the same too. A read bounded to
  one byte past the cap never reads more than an accepted file, whatever it
  opens.

`input_hashes` is evidence for this check alone. The core strips it from the
result before folding the rest into `scanner_metadata`, so it never reaches a
scan report and is never summed into that metadata. It is compared across
requests instead: the same key reported with two values by two requests, of
one language or of different languages, fails the scan as a conflict.

Required fact properties are defined by the DTOs under
`src/Scanner/Protocol`. Paths are project-relative, source lines are one-based,
and confidence is `certain`, `probable`, or `possible`.

### `cancel`

Accepts the active scan request ID, sent verbatim so an integer id is never
stringified. It is a notification with no reply: a worker busy inside `scan` will not read the frame until that scan has finished,
so the core discards uncommitted output and terminates the process rather than
waiting for cooperation.

### `shutdown`

Requests orderly worker termination. No new requests are accepted afterward.
It has no parameters: `params` is the empty object `{}`, never a list, as in
every request.

## Trust boundary

Scanner output is untrusted until schema and limit validation succeeds. Workers
must not execute scanned source, invoke package lifecycle scripts, install
dependencies, access paths outside the supplied root, or write into the scanned
project.
