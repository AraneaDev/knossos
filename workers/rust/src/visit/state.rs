//! The state a walk carries: the [`Walk`] over one file, the [`Calls`]
//! visitor over one body, and the routes found along the way.
//!
//! Kept apart from the code that walks so every sibling module can extend
//! these types with its own `impl` blocks, while their fields stay private
//! to `visit`.

use std::cell::RefCell;
use std::collections::{BTreeMap, BTreeSet};

use super::declarations::{Declarations, FieldType};
use super::scope::{CrateModule, FileScope};
use crate::facts::Facts;
use crate::layout::Layout;
use crate::resolve::Aliases;

/// A walk in progress: the facts being built plus the names in scope.
pub(super) struct Walk<'a> {
    /// Where facts accumulate.
    pub(super) facts: &'a mut Facts,
    /// The file's module path, which owns its imports.
    pub(super) module: String,
    /// Names this file brought into scope.
    pub(super) aliases: Aliases,
    /// The modules this file's glob imports (`use a::b::*;`) bring every
    /// public name of into scope, each with the module that declares it, in
    /// the order they were written.
    pub(super) globs: Vec<(String, String)>,
    /// Glob imports as written, with their module, whether the path is
    /// absolute (`::dep::*`), and span, until every `use` in the file is
    /// known: a glob's path may start with an alias declared later in the
    /// same module.
    pub(super) pending_globs: Vec<(String, String, bool, proc_macro2::Span, bool)>,
    /// The entries of [`Walk::globs`] a private `use` wrote, visible only
    /// in its module and below it.
    pub(super) private_globs: BTreeSet<(String, String)>,
    /// Each module's own imported names, for a glob's leading alias: a `use`
    /// is scoped to the module that declares it, so sibling modules may bind
    /// one alias to different paths. `None` marks a name bound twice.
    pub(super) module_aliases: BTreeMap<(String, String), Option<String>>,
    /// Each module's `mod` declarations, by module then name, mapped to the
    /// module each loads (see [`mod_child`](super::placement::mod_child)):
    /// what a `use` inside a body of that module reaches a child through.
    /// `None` marks a name two declarations send to two modules.
    pub(super) module_children: BTreeMap<String, BTreeMap<String, Option<String>>>,
    /// The `(module, name)` of each child module every `mod` declaring it is
    /// under a `cfg`: only such a module may share its name with a gated
    /// `use` of another build's module.
    pub(super) gated_children: BTreeSet<(String, String)>,
    /// The generic type parameters in scope (`T` of `impl<T>`, `fn f<T>`,
    /// `struct S<T>`), which shadow any type of that name, each with the
    /// trait bounds it is declared with, inline or in a `where` clause. A
    /// receiver of one holds some type of its bound: a method called on it
    /// is the trait's (see [`Walk::stated_type`](super::types)).
    pub(super) type_params: BTreeMap<String, Vec<syn::Path>>,
    /// Target type of the current impl block, for resolving `Self`.
    pub(super) current_impl_target: Option<String>,
    /// The current impl block's self type as written, whose type arguments
    /// a field declared as one of the type's parameters takes.
    pub(super) current_impl_self: Option<syn::Type>,
    /// The segment a trait impl's methods are declared under below their
    /// type, `<impl Driver>` for `impl Driver for Session`, while one is
    /// walked: a trait's method is another item than an inherent method of
    /// the same name, and two traits' methods of one name are two items.
    pub(super) impl_segment: Option<String>,
    /// Frameworks the scan request asked this worker to enrich, by short name
    /// (`axum`, `actix`, `rocket`). Empty means none.
    pub(super) frameworks: &'a [String],
    /// Scan-wide declaration index, see [`Declarations`].
    pub(super) declarations: &'a Declarations,
    /// The paths [`Walk::exported`] is following re-exports of right now.
    /// The glob lookup it falls back on can ask for the same path again (a
    /// parent's `pub use child::NAME;` and the child's `use super::*;`), and
    /// that nested ask returns the path as it is instead of recursing.
    pub(super) exporting: RefCell<BTreeSet<String>>,
    /// Route facts found during the walk, flushed in [`Walk::flush_routes`].
    pub(super) routes: Vec<RouteCandidate>,
    /// Framework roles discovered for handlers in this file, applied by
    /// canonical name once the walk is complete.
    pub(super) role_marks: Vec<String>,
    /// The field types of each struct this file declares, by struct then
    /// field name, so `self.walk.facts.edge()` resolves through the fields.
    pub(super) struct_fields: BTreeMap<String, BTreeMap<String, FieldType>>,
    /// The type each function and method this file declares returns, as
    /// [`Walk::receiver_type`] states it, by canonical path: what a binding
    /// of a call's result holds (`let trie = sample_trie();`).
    pub(super) function_returns: super::declarations::FunctionReturns,
    /// The closure parameters of each function and method this file
    /// declares, by canonical path: what a closure handed to one is called
    /// with (see [`FunctionClosures`](super::declarations::FunctionClosures)).
    pub(super) function_closures: super::declarations::FunctionClosures,
    /// Where the project's crates are, which names each `mod` declaration's
    /// module (see [`mod_child`](super::placement::mod_child)).
    pub(super) layout: &'a Layout,
    /// The file's project-relative path, which the `mod` declarations in it
    /// load their files beside.
    pub(super) relative: String,
    /// Each `mod name;` whose module is not `container::name` (a binary
    /// root's or a test target's children, `#[path]`), by its container and
    /// name: a path through `name` there names that module. `None` marks a
    /// name two declarations (under different `cfg`s) send to two modules.
    pub(super) renamed_children: BTreeMap<(String, String), Option<String>>,
    /// What `crate` names in this file: the package's crate root, or for a
    /// target root (a binary in `src/bin/`, a test, an example) the file's
    /// own module unless loaded by another root (see [`Layout::crate_module`]).
    /// Thus `crate::own` in `src/bin/tool.rs` is
    /// `crate::bin::tool::own`. Its `mod helper;` loads `src/bin/helper.rs`,
    /// and `crate::helper` reaches that through the renamed declaration (see
    /// [`Declarations::renamed`]).
    pub(super) crate_module: CrateModule,
    /// The files this file's `mod` declarations load, whose own placement
    /// decided the module each declaration names.
    pub(super) placed: BTreeSet<String>,
    /// Every name a `use` makes a path of the module it is written in
    /// (`pub use`, and a private one, which descendants name through
    /// `super`), mapped to the path it imports:
    /// what the declaration index follows a re-exported path through (see
    /// [`Declarations::exported`]).
    /// `None` marks a name two `use` items bind to different paths.
    pub(super) exports: BTreeMap<String, Option<String>>,
    /// The `cfg` alternatives of a name `use` items re-export apart,
    /// every one of them gated (`#[cfg(unix)] pub use unix::open;` beside a
    /// Windows one): each path it may name, `None` once an ungated `use`
    /// binds it too. See [`ExportedNames`](super::declarations::ExportedNames).
    pub(super) export_alternatives: BTreeMap<String, Option<Vec<String>>>,
    /// The names of [`Walk::exports`] some private `use` binds.
    pub(super) private_exports: BTreeSet<String>,
    /// The names of [`Walk::exports`] some visible `use` binds.
    pub(super) public_exports: BTreeSet<String>,
    /// The names of [`Walk::exports`] a `mod` of the same name shares, which
    /// only a value can: see [`Declarations::add_value_exports`](super::declarations::Declarations::add_value_exports).
    pub(super) value_exports: BTreeSet<String>,
    /// Every path this file declares (see
    /// [`declaration_paths`](super::declarations::declaration_paths)), which
    /// confirms a type the file names unqualified in its own module whether
    /// or not the index answers for the file.
    pub(super) own_declarations: BTreeSet<String>,
    /// The types this file's inherent `impl` blocks are for, which places a
    /// type a macro declares (`named_enum!(ErrorCode { .. })` beside `impl
    /// ErrorCode { .. }`) where the declarations do not.
    pub(super) implemented_types: BTreeSet<String>,
    /// The trait impls of the file, in source order, each
    /// `{type, trait, …}` as [`Walk::note_trait_impl`] records it.
    pub(super) trait_impls: Vec<serde_json::Value>,
    /// The type each alias this file declares names, resolved as the file's
    /// imports place it, by the alias's canonical path: `type Alias = Policy;`
    /// in a module, and an impl's associated type, `type Out = Engine;`,
    /// under the impl's type. A receiver typed by the alias is typed by what
    /// it names.
    pub(super) type_aliases: BTreeMap<String, String>,
}

/// A `syn` visitor that emits a `calls` edge for every resolvable call
/// expression it walks through.
///
/// Kept as a small, separate `Visit` implementation (rather than inline
/// closures in [`Walk::walk_body`]) so the call-resolution logic stays a
/// single, shallow method, [`Calls::visit_call`] in `calls.rs`, instead of
/// growing the cognitive complexity of a larger function.
pub(super) struct Calls<'a, 'b> {
    /// The walk collecting facts.
    pub(super) walk: &'a mut Walk<'b>,
    /// Full `rust:<kind>:<canonical>` reference of the function or method
    /// whose body this is; the source of every `calls` edge emitted while
    /// walking it.
    pub(super) enclosing: String,
    /// The module `enclosing` is declared in — never an `impl` block's type
    /// path, since free functions and modules, the only things an
    /// unqualified call can name, live in module scope. Passed to
    /// [`Walk::path_target`] as the container an unqualified or relative
    /// path resolves against.
    pub(super) container: String,
    /// Local names whose type the source states, mapped to that type's
    /// canonical path: `self`, typed parameters, and `let` bindings that are
    /// annotated or constructed through a path. What a method call on one of
    /// them resolves through.
    pub(super) receivers: BTreeMap<String, String>,
    /// Every name the body binds: parameters, `let`s, closure parameters and
    /// match arms. Such a name used as a value is the variable, not the
    /// function of its file that shares it. Per body and not per scope: a
    /// body that uses one name for both is rarer than the lookup is worth.
    pub(super) locals: BTreeSet<String>,
    /// The type arguments a signature writes for a receiver it types, with
    /// that receiver's type: what a field declared as a type parameter of
    /// the receiver's struct holds (see `FieldType::Param`). Read only while
    /// the receiver still has that type.
    pub(super) receiver_arguments: BTreeMap<String, (String, Vec<Option<String>>)>,
    /// The type of the value the `match` whose arm is about to be walked
    /// matches, for the arm's pattern to bind against.
    pub(super) scrutinee: Option<String>,
    /// The types the call whose closure argument is about to be walked
    /// hands that closure's parameters, in order: what an adapter yields
    /// (`values.iter().any(|v| ..)`), or what the callee's declaration
    /// states (`impl FnOnce(&mut Self, &str)`).
    pub(super) closure_inputs: Option<Vec<Option<String>>>,
    /// How many `cfg` alternatives of a binding the walk is replaying the
    /// rest of a block for besides the first (see
    /// [`Calls::visit_statements`]): what a replay records once already is
    /// not recorded again, and nesting stops at a few.
    pub(super) replaying: u8,
    /// The route prefixes of the `nest(...)` and `scope(...)` calls whose
    /// arguments are being walked, outermost first: a route declared inside
    /// one is served under all of them.
    pub(super) prefixes: Vec<String>,
    /// What the `push` each untyped `Vec` binding awaits has told of its
    /// element, by the placeholder the binding holds among `receivers`
    /// (see [`Calls::await_push`]). Kept outside `receivers`, so a `push`
    /// in a loop or a block still types the `Vec` after it.
    pub(super) pushed: BTreeMap<String, Pushed>,
}

/// One route fact discovered while walking, emitted after the walk.
///
/// Unlike ordinary nodes, a route's handler may be declared later in the file
/// than the routing call that names it (Rust is order-agnostic), so routes are
/// deferred until the whole file's declarations are known.
pub(super) struct RouteCandidate {
    /// Semantic framework name (`axum`, `actix`, `rocket`) for the node's
    /// `framework` attribute.
    pub(super) framework: &'static str,
    /// HTTP method, uppercase.
    pub(super) method: String,
    /// The path as written, when it is a static literal.
    pub(super) path: String,
    /// Handler's resolved canonical path, or the container-relative guess
    /// when nothing resolved it.
    pub(super) handler: String,
    /// Whether `handler` is that guess — needs the same-file declarations to
    /// confirm it, like a call target.
    pub(super) handler_unconfirmed: bool,
    /// The function whose body builds the router a call route is declared
    /// on, as a `rust:function:` reference: another function's `nest(...)`
    /// mounts it under a prefix. `None` for an attribute route.
    pub(super) router: Option<String>,
    /// Where the routing statement is, for evidence.
    pub(super) span: proc_macro2::Span,
}

/// What the `push` a binding awaits has told of its element so far.
pub(super) enum Pushed {
    /// The `push` has not been walked yet.
    Awaiting,
    /// The `Vec`'s type, its element as the `push` states it.
    Holds(String),
    /// The `push` states no type, or a replay of it another.
    Unknown,
}

impl Walk<'_> {
    /// Move the finished walk's resolution state out (see [`FileScope`]).
    pub(super) fn take_scope(&mut self) -> FileScope {
        FileScope {
            module_aliases: std::mem::take(&mut self.module_aliases),
            globs: std::mem::take(&mut self.globs),
            crate_module: std::mem::take(&mut self.crate_module),
            declared: self.own_declarations.clone(),
        }
    }
}
