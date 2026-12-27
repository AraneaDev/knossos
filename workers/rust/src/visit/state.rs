//! The state the walk over one file carries.
//!
//! Kept apart from the code that walks so every sibling module can extend
//! these types with its own `impl` blocks, while their fields stay private
//! to `visit`.

use super::members::Members;
use super::routes::Routes;
use super::types::Types;
use crate::facts::Facts;

/// A walk in progress: the facts being built plus the names in scope.
pub(super) struct Walk<'a> {
    /// Where facts accumulate.
    pub(super) facts: &'a mut Facts,
    /// What the types written in the file name.
    pub(super) types: Types<'a>,
    /// What its fields and functions state.
    pub(super) members: Members,
    /// The routes found along the way.
    pub(super) routes: Routes<'a>,
    /// The trait impls of the file, in source order, each
    /// `{type, trait, …}` as [`super::impls::ImplBlock::declare_trait_impl`] records it.
    pub(super) trait_impls: Vec<serde_json::Value>,
}

impl<'a> Walk<'a> {
    /// A walk of a file whose `use` items are read, with nothing of its
    /// items collected yet.
    pub(super) fn new(facts: &'a mut Facts, types: Types<'a>, frameworks: &'a [String]) -> Self {
        Walk {
            facts,
            types,
            members: Members::default(),
            routes: Routes::new(frameworks),
            trait_impls: Vec::new(),
        }
    }
}

/// What a trait's or an `impl` block's functions are members of.
pub(super) struct Owner<'n> {
    /// The canonical path they are declared below.
    pub(super) path: &'n str,
    /// The node kind of that path.
    pub(super) kind: &'static str,
    /// The segment a trait impl's methods are declared under below their
    /// type, `<impl Driver>` for `impl Driver for Session`: a trait's method
    /// is another item than an inherent method of the same name, and two
    /// traits' methods of one name are two items.
    pub(super) segment: Option<&'n str>,
    /// An `impl` block's self type as written, whose type arguments a field
    /// declared as one of the type's parameters takes.
    pub(super) self_type: Option<&'n syn::Type>,
}

/// One function of a trait or an `impl` block.
pub(super) struct Member<'n> {
    /// Its attributes.
    pub(super) attrs: &'n [syn::Attribute],
    /// Its signature.
    pub(super) signature: &'n syn::Signature,
    /// An inherent method's visibility, `None` for a trait's item or a trait
    /// impl's.
    pub(super) visibility: Option<&'n syn::Visibility>,
    /// Its body, when it has one.
    pub(super) block: Option<&'n syn::Block>,
    /// Where it is, for evidence.
    pub(super) span: proc_macro2::Span,
}
