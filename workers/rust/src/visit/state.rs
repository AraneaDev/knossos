//! The state a walk carries: the [`Walk`] over one file, the [`Calls`]
//! visitor over one body, and the routes found along the way.
//!
//! Kept apart from the code that walks so every sibling module can extend
//! these types with its own `impl` blocks, while their fields stay private
//! to `visit`.

use std::collections::{BTreeMap, BTreeSet};

use super::declarations::FieldType;
use super::paths::Names;
use super::routes::Routes;
use crate::facts::Facts;

/// A walk in progress: the facts being built plus the names in scope.
pub(super) struct Walk<'a> {
    /// Where facts accumulate.
    pub(super) facts: &'a mut Facts,
    /// The generic type parameters in scope (`T` of `impl<T>`, `fn f<T>`,
    /// `struct S<T>`), which shadow any type of that name, each with the
    /// trait bounds it is declared with, inline or in a `where` clause. A
    /// receiver of one holds some type of its bound: a method called on it
    /// is the trait's (see [`Walk::stated_type`](super::types)).
    pub(super) type_params: BTreeMap<String, Vec<syn::Path>>,
    /// The current impl block's self type as written, whose type arguments
    /// a field declared as one of the type's parameters takes.
    pub(super) current_impl_self: Option<syn::Type>,
    /// The segment a trait impl's methods are declared under below their
    /// type, `<impl Driver>` for `impl Driver for Session`, while one is
    /// walked: a trait's method is another item than an inherent method of
    /// the same name, and two traits' methods of one name are two items.
    pub(super) impl_segment: Option<String>,
    /// What every name written in the file means.
    pub(super) names: Names<'a>,
    /// The routes found along the way.
    pub(super) routes: Routes<'a>,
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

/// What the `push` a binding awaits has told of its element so far.
pub(super) enum Pushed {
    /// The `push` has not been walked yet.
    Awaiting,
    /// The `Vec`'s type, its element as the `push` states it.
    Holds(String),
    /// The `push` states no type, or a replay of it another.
    Unknown,
}
