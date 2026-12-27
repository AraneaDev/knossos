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
