//! The names a body binds, as far as the source states their types.

use std::collections::BTreeMap;

/// Leads the placeholder that stands among the receivers for a binding
/// awaiting its `push`; no receiver type starts with it.
pub(super) const PUSH_MARK: char = '~';

/// The types of the names bound at one point of a body.
#[derive(Default)]
pub(super) struct Bindings {
    /// Local names whose type the source states, mapped to that type's
    /// canonical path: `self`, typed parameters, and `let` bindings that are
    /// annotated or constructed through a path. What a method call on one of
    /// them resolves through.
    pub(super) receivers: BTreeMap<String, String>,
    /// The type arguments a signature writes for a receiver it types, with
    /// that receiver's type: what a field declared as a type parameter of
    /// the receiver's struct holds (see `FieldType::Param`). Read only while
    /// the receiver still has that type.
    pub(super) arguments: BTreeMap<String, (String, Vec<Option<String>>)>,
    /// What the `push` each untyped `Vec` binding awaits has told of its
    /// element, by the placeholder the binding holds among `receivers`
    /// (see [`Bindings::await_push`]). Kept outside `receivers`, so a `push`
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

impl Bindings {
    /// The type a local's binding holds: what the source states, or for a
    /// `Vec` awaiting its `push`, what that `push` gave it, once walked.
    pub(super) fn bound_type(&self, name: &str) -> Option<String> {
        let bound = self.receivers.get(name)?;
        if !bound.starts_with(PUSH_MARK) {
            return Some(bound.clone());
        }
        match self.pushed.get(bound)? {
            Pushed::Holds(held) => Some(held.clone()),
            Pushed::Awaiting | Pushed::Unknown => None,
        }
    }
}
