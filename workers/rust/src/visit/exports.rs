//! The names a file's `use` items make paths of its modules.

use std::collections::{BTreeMap, BTreeSet};

/// The re-exports of one file, each by the path of the name it binds.
#[derive(Default)]
pub(super) struct Exports {
    /// Every name a `use` makes a path of the module it is written in
    /// (`pub use`, and a private one, which descendants name through
    /// `super`), mapped to the path it imports:
    /// what the declaration index follows a re-exported path through (see
    /// [`Declarations::exported`](super::declarations::Declarations::exported)).
    /// `None` marks a name two `use` items bind to different paths.
    pub(super) bound: BTreeMap<String, Option<String>>,
    /// The `cfg` alternatives of a name `use` items re-export apart,
    /// every one of them gated (`#[cfg(unix)] pub use unix::open;` beside a
    /// Windows one): each path it may name, `None` once an ungated `use`
    /// binds it too. See [`ExportedNames`](super::declarations::ExportedNames).
    alternatives: BTreeMap<String, Option<Vec<String>>>,
    /// The names of [`Exports::bound`] some private `use` binds.
    private: BTreeSet<String>,
    /// The names of [`Exports::bound`] some visible `use` binds.
    public: BTreeSet<String>,
}

impl Exports {
    /// Record that a `use` binds `name` to `full`; `gated` when that path is
    /// one `cfg` alternative of the name, `private` when the `use` is.
    pub(super) fn bind(&mut self, name: &str, full: &str, gated: bool, private: bool) {
        if private {
            self.private.insert(name.to_owned());
        } else {
            self.public.insert(name.to_owned());
        }
        let alternatives = self
            .alternatives
            .entry(name.to_owned())
            .or_insert_with(|| Some(Vec::new()));
        match alternatives {
            Some(known) if gated => {
                if !known.iter().any(|path| path == full) {
                    known.push(full.to_owned());
                }
            }
            _ => *alternatives = None,
        }
        match self.bound.get(name) {
            Some(Some(existing)) if existing != full => {
                self.bound.insert(name.to_owned(), None);
            }
            Some(_) => {}
            None => {
                self.bound.insert(name.to_owned(), Some(full.to_owned()));
            }
        }
    }

    /// Record that a `use` binds `name`, which its module declares an item
    /// by too: which of the two compiles is unknown, so the name re-exports
    /// nothing. Under a `cfg` of its own (`gated`), the `use` is the item
    /// other builds compile in place of the one declared here
    /// (`#[cfg(windows)] pub use native::scan;` beside a Linux `fn scan`):
    /// the name stands for both, each a caller of it reaches.
    pub(super) fn bind_beside_item(&mut self, name: String, full: String, gated: bool) {
        if gated {
            let alternatives = self
                .alternatives
                .entry(name.clone())
                .or_insert_with(|| Some(vec![name.clone()]));
            if let Some(known) = alternatives {
                if !known.contains(&full) {
                    known.push(full);
                }
            }
        }
        self.bound.insert(name, None);
    }

    /// The names more than one `cfg` alternative stands for, with the paths.
    pub(super) fn take_alternatives(&mut self) -> BTreeMap<String, Vec<String>> {
        std::mem::take(&mut self.alternatives)
            .into_iter()
            .filter_map(|(name, paths)| Some((name, paths.filter(|paths| paths.len() > 1)?)))
            .collect()
    }

    /// The names only a private `use` binds.
    pub(super) fn only_private(&self) -> BTreeSet<String> {
        self.private.difference(&self.public).cloned().collect()
    }
}
