//! Where the `use` leaves of one scope are placed, when one leaf's path may
//! start from a name another leaf of the same scope binds.

use std::collections::{BTreeMap, BTreeSet};

use super::project::Project;
use crate::resolve::{is_root, UseLeaf};

impl Project<'_> {
    /// Where each `use` leaf of one scope (a module's items, or a block's)
    /// imports from, given with whether its path is unrooted.
    ///
    /// Since the 2018 edition a path's first segment may be any name in
    /// scope, another `use` of the same scope included, whichever line
    /// comes first: `use m::W;` beside `use crate::m;` names `crate::m::W`.
    /// A leaf whose unrooted head another leaf of the scope binds is
    /// expanded through what that leaf imports, once that is known, so the
    /// leaves are placed in a fixpoint bounded by their number. Every other
    /// leaf is placed by `place`. A leaf whose own path starts from the name
    /// it binds (`alloc` in `use alloc::alloc::{alloc, dealloc};`) binds no
    /// other leaf's head: that head is the outer name its own path starts
    /// from. A head two leaves bind apart, or a chain of leaves that never
    /// settles, places nothing.
    ///
    /// Each leaf is placed at no path, at one, or, when the head it starts
    /// from is bound apart only by `use` items `gated` marks as gated by a
    /// `cfg`, at one path per alternative binding.
    ///
    /// A head the scope declares a `mod` by (`children`) is that module when
    /// the path goes on past it and the leaf binding the same name is not
    /// under a `cfg`: a module and an imported function can share a name,
    /// being in different namespaces, and `catalog::CatalogScope` beside
    /// `mod catalog;` and `use proto::catalog;` starts at the module. A gated
    /// one beside a `mod` that is gated too (`gated_children`) is the module
    /// other builds compile instead (`#[cfg(windows)] pub use crate::windows
    /// as platform;` beside `#[cfg(unix)] mod platform;`) and still binds;
    /// beside an unconditional `mod` it can only be a value. A block passes
    /// no `children`: its `use` items bind over the enclosing module's names.
    pub(super) fn place_scope_leaves(
        &self,
        leaves: &[(UseLeaf, bool)],
        gated: &[bool],
        children: &BTreeMap<String, Option<String>>,
        gated_children: &BTreeSet<String>,
        mut place: impl FnMut(&UseLeaf, bool) -> Option<String>,
    ) -> Vec<Vec<String>> {
        let binders: Vec<Vec<usize>> = leaves
            .iter()
            .enumerate()
            .map(|(index, (leaf, unrooted))| {
                let head = leaf.full.split("::").next().unwrap_or(&leaf.full);
                if !unrooted || is_root(head) {
                    return Vec::new();
                }
                let through_module = leaf.full.contains("::") && children.contains_key(head);
                let alternative_module = gated_children.contains(head);
                leaves
                    .iter()
                    .enumerate()
                    .filter(|(other, (binder, _))| {
                        *other != index
                            && binder.alias == head
                            && binder.full.split("::").next() != Some(head)
                            && (!through_module || (gated[*other] && alternative_module))
                    })
                    .map(|(other, _)| other)
                    .collect()
            })
            .collect();
        let mut placed: Vec<Option<Vec<String>>> = leaves
            .iter()
            .zip(&binders)
            .map(|((leaf, unrooted), binders)| {
                binders
                    .is_empty()
                    .then(|| place(leaf, *unrooted).into_iter().collect())
            })
            .collect();
        for _ in 0..leaves.len() {
            let mut progress = false;
            for index in 0..leaves.len() {
                if placed[index].is_some()
                    || binders[index]
                        .iter()
                        .any(|&binder| placed[binder].is_none())
                {
                    continue;
                }
                let mut meanings: Vec<String> = Vec::new();
                let mut unplaced = false;
                for &binder in &binders[index] {
                    let binder_placed = placed[binder].clone().unwrap_or_default();
                    unplaced |= binder_placed.is_empty();
                    for full in binder_placed {
                        let full = self.exported(full);
                        if !meanings.contains(&full) {
                            meanings.push(full);
                        }
                    }
                }
                // Binders that agree bind one meaning; binders that differ
                // bind none, unless every one of them is a `cfg` alternative.
                let alternatives = binders[index].iter().all(|&binder| gated[binder]);
                let bound: Vec<String> = match meanings.len() {
                    _ if unplaced => Vec::new(),
                    1 => meanings,
                    _ if alternatives => meanings,
                    _ => Vec::new(),
                };
                let full = &leaves[index].0.full;
                placed[index] = Some(
                    bound
                        .into_iter()
                        .filter_map(|bound| {
                            self.renamed(match full.split_once("::") {
                                Some((_, rest)) => format!("{bound}::{rest}"),
                                None => bound,
                            })
                        })
                        .collect(),
                );
                progress = true;
            }
            if !progress {
                break;
            }
        }

        placed.into_iter().map(Option::unwrap_or_default).collect()
    }
}
