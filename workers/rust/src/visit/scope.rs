//! The names a walked file brings into scope, kept past its walk for the
//! readers that run after it (see `crate::test_facts`).

use std::cell::Cell;
use std::collections::BTreeMap;

use super::state::Walk;

/// The root used for name resolution, with a record of whether the
/// declaring module mattered to this walk or the later test-fact pass.
#[derive(Debug, Default)]
pub(crate) struct CrateModule {
    /// What `crate` names in this file.
    module: String,
    /// Whether a lookup used the root or searched for a parent.
    consulted: Cell<bool>,
}

impl From<String> for CrateModule {
    fn from(module: String) -> Self {
        Self {
            module,
            consulted: Cell::new(false),
        }
    }
}

impl CrateModule {
    /// Read the root and record the dependency even if resolution later fails.
    pub(crate) fn get(&self) -> &str {
        self.record_lookup();
        &self.module
    }

    /// A `super` lookup depends on the declaring module too.
    pub(super) fn record_lookup(&self) {
        self.consulted.set(true);
    }

    /// Whether changing the declaring root can affect this file's facts.
    pub(crate) fn was_consulted(&self) -> bool {
        self.consulted.get()
    }
}

/// The resolution state a file's walk built: each module's imported names
/// and its glob imports, as the walk placed them. Handed on so a later
/// reader resolves a name the way the walk did, rather than through a second
/// resolver that could drift from it.
#[derive(Debug, Default)]
pub struct FileScope {
    /// Each module's own imported names, by module then name, mapped to the
    /// path imported; `None` marks a name bound twice (see
    /// `Walk::module_aliases`).
    pub(crate) module_aliases: BTreeMap<(String, String), Option<String>>,
    /// The modules each module's glob imports bring every name of into
    /// scope, as `(importing module, source module)` pairs in the order
    /// written (see `Walk::globs`).
    pub(crate) globs: Vec<(String, String)>,
    /// The module `crate::` names and whether resolution consulted it.
    /// See `Walk::crate_module` for target roots.
    pub(crate) crate_module: CrateModule,
    /// Every path the file declares an item at (see
    /// `crate::visit::declaration_paths`): a name a module declares
    /// itself beats one a glob brings in.
    pub(crate) declared: std::collections::BTreeSet<String>,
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
