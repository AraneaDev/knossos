//! The project as one file sees it: where a path lives once crate roots,
//! moved modules, re-exports and glob imports are followed.

use std::cell::RefCell;
use std::collections::BTreeSet;

use super::declarations::Declarations;
use super::placement::mod_child;
use super::scope::CrateModule;
use crate::layout::Layout;

/// One file's place in the project, and the declarations of every other
/// file it may name.
pub(super) struct Project<'a> {
    /// The file's module path, which owns its imports.
    pub(super) module: String,
    /// The file's project-relative path, which the `mod` declarations in it
    /// load their files beside.
    pub(super) relative: String,
    /// What `crate` names in this file: the package's crate root, or for a
    /// target root (a binary in `src/bin/`, a test, an example) the file's
    /// own module unless loaded by another root (see [`Layout::crate_module`]).
    /// Thus `crate::own` in `src/bin/tool.rs` is
    /// `crate::bin::tool::own`. Its `mod helper;` loads `src/bin/helper.rs`,
    /// and `crate::helper` reaches that through the renamed declaration (see
    /// [`Declarations::renamed`]).
    pub(super) crate_module: CrateModule,
    /// Where the project's crates are, which names each `mod` declaration's
    /// module (see [`mod_child`]).
    pub(super) layout: &'a Layout,
    /// Scan-wide declaration index, see [`Declarations`].
    pub(super) declarations: &'a Declarations,
    /// The paths [`Project::exported`] is following re-exports of right now.
    /// The glob lookup it falls back on can ask for the same path again (a
    /// parent's `pub use child::NAME;` and the child's `use super::*;`), and
    /// that nested ask returns the path as it is instead of recursing.
    pub(super) exporting: RefCell<BTreeSet<String>>,
    /// The re-exports a glob lookup is following right now, each by the
    /// name it binds: see [`Project::through_export`].
    following: RefCell<BTreeSet<String>>,
}

impl<'a> Project<'a> {
    /// The project as the file `relative`, placed in `module`, sees it.
    pub(super) fn new(
        relative: &str,
        module: &str,
        declarations: &'a Declarations,
        layout: &'a Layout,
    ) -> Self {
        Self {
            module: module.to_owned(),
            relative: relative.to_owned(),
            crate_module: layout.crate_module(relative, module).into(),
            layout,
            declarations,
            exporting: RefCell::new(BTreeSet::new()),
            following: RefCell::new(BTreeSet::new()),
        }
    }

    /// The module a `mod` item of `container` declares, and the file it
    /// loads, if any (see [`mod_child`]).
    pub(super) fn child(&self, container: &str, node: &syn::ItemMod) -> (String, Option<String>) {
        mod_child(&self.relative, &self.module, container, node, self.layout)
    }
}

impl Project<'_> {
    /// [`Project::exported`], once per `cfg` alternative a re-export of `path`
    /// or a module above it names (see
    /// [`Declarations::exported_alternatives`](super::declarations::Declarations::exported_alternatives)).
    pub(super) fn exported_all(&self, path: String) -> Vec<String> {
        if !self.in_project(&path) {
            return vec![path];
        }
        let alternatives = self.declarations.exported_alternatives(&path);
        if alternatives.is_empty() {
            return vec![self.exported(path)];
        }
        alternatives
            .into_iter()
            .filter_map(|alternative| self.renamed(alternative))
            .map(|alternative| self.exported(alternative))
            .collect()
    }

    /// A path inside the project, followed through every visible `use` that
    /// re-exports it or a module above it (see
    /// [`Declarations::exported`](super::declarations::Declarations::exported)),
    /// to the path the graph declares the item at: `crate::visit::go` under
    /// `pub use cfg::go;` is `crate::visit::cfg::go`. A chain of re-exports
    /// is followed to its end, within a bound a cycle cannot outrun. A path
    /// outside the project, or one nothing re-exports, is returned unchanged.
    ///
    /// A path whose re-exports are already being followed further up the
    /// stack is returned unchanged too: the glob lookup below asks for it
    /// again when a child glob-imports the parent re-exporting the child's
    /// item, and the outer walk finishes it.
    pub(super) fn exported(&self, path: String) -> String {
        if !self.exporting.borrow_mut().insert(path.clone()) {
            return path;
        }
        let followed = self.follow_exports(path.clone());
        self.exporting.borrow_mut().remove(&path);

        followed
    }

    /// `container` as a `super` counts up from it: at the path its module
    /// is declared at. A module a binary root declares (`mod events;` in
    /// `src/main.rs`, loaded as `crate::events`) and every module below it
    /// are declared below the binary root, `crate::main::events`, rather
    /// than where the graph places them. The nearest ancestor so declared
    /// decides; with none, the container is itself.
    pub(super) fn super_base(&self, container: &str) -> String {
        self.crate_module.record_lookup();
        let mut prefix = container;
        loop {
            if let Some(declared) = self.layout.declared_at.get(prefix) {
                return format!("{declared}{}", &container[prefix.len()..]);
            }
            match prefix.rsplit_once("::") {
                Some((parent, _)) => prefix = parent,
                None => return container.to_owned(),
            }
        }
    }

    /// The module a `self`- or `super`-rooted `path` written in `container`
    /// counts from: `super` from where the module is declared (see
    /// [`Project::super_base`]), `self` from where the graph places it.
    pub(super) fn relative_base(&self, container: &str, path: &str) -> String {
        if path == "super" || path.starts_with("super::") {
            self.super_base(container)
        } else {
            container.to_owned()
        }
    }

    /// The name this file's crate root has in the graph: `crate` for the
    /// package at the project root, the crate's own name for a workspace
    /// member (see `module_path_in_crate`).
    pub(super) fn crate_root(&self) -> &str {
        self.module.split("::").next().unwrap_or("crate")
    }

    /// A path as written, with its root as the graph names it: `crate` is
    /// this file's crate root (a target root's own module, see
    /// [`Project::crate_module`]), and a project library's crate
    /// name its root (see [`Project::library_path`]).
    pub(super) fn anchor_crate(&self, path: &str) -> String {
        if path == "crate" {
            return self.crate_module.get().to_owned();
        }
        match path.strip_prefix("crate::") {
            Some(rest) => format!("{}::{rest}", self.crate_module.get()),
            None => self.library_path(path).unwrap_or_else(|| path.to_owned()),
        }
    }

    /// A path inside the project, rewritten through every `mod` declaration
    /// of the project that loads a module other than its declared path (see
    /// [`Declarations::renamed`](super::declarations::Declarations::renamed)); `None` when
    /// one of those is ambiguous.
    /// A path outside the project is returned unchanged and asks nothing.
    pub(super) fn renamed(&self, path: String) -> Option<String> {
        if !self.in_project(&path) {
            return Some(path);
        }
        match self.declarations.renamed(&path) {
            Some(placed) => placed,
            None => Some(path),
        }
    }

    /// [`Project::exported`] for a path not already being followed.
    fn follow_exports(&self, path: String) -> String {
        /// Re-exports followed for one path at most.
        const MAX_HOPS: usize = 8;
        // `Declarations::exported` never rewrites a path through a prefix
        // whose re-export targets something below it, so a path cannot grow
        // by matching one re-export again; the visited set and the bound
        // end a cycle of re-exports.
        let mut current = path;
        let mut visited = std::collections::BTreeSet::new();
        for _ in 0..MAX_HOPS {
            if !self.in_project(&current) || !visited.insert(current.clone()) {
                break;
            }
            let (next, globbed) = match self.declarations.exported(&current) {
                Some(next) => (next, false),
                None => match self.through_glob_imports(&current) {
                    Some(next) => (next, true),
                    None => break,
                },
            };
            match self.renamed(next) {
                // A glob leading back to a path this walk re-exported is a
                // child's `use super::*;` meeting the parent's `pub use
                // child::NAME;`: the child declares the item (a const or a
                // static, which the index leaves out), so it stays here.
                Some(next) if globbed && visited.contains(&next) => break,
                Some(next) if next != current => current = next,
                _ => break,
            }
        }

        current
    }

    /// Whether `path` is rooted in this project: at this file's crate root,
    /// its target root's crate, or a workspace member's crate.
    pub(super) fn in_project(&self, path: &str) -> bool {
        let head = path.split("::").next().unwrap_or(path);
        head == self.crate_root()
            || self.layout.is_project_root(head)
            || head == self.crate_module.get().split("::").next().unwrap_or("")
    }

    /// A path headed by the crate name of one of the project's libraries,
    /// rewritten onto that library's root in the graph: `my_demo::run` in
    /// `src/main.rs`, `tests/` or `examples/` is `crate::run`, the node the
    /// library's own file declares. A head that is this file's own crate root
    /// is left alone, since it already is a graph root.
    pub(super) fn library_path(&self, path: &str) -> Option<String> {
        let head = path.split("::").next().unwrap_or(path);
        if head == self.crate_root() {
            return None;
        }

        self.layout.library_path(path)
    }
}

impl Project<'_> {
    /// `path` rewritten through the glob imports of a module it goes
    /// through, when that module neither declares nor re-exports the name
    /// below it: `crate::v2::Profile` under `pub use types::*;` in
    /// `crate::v2` is `crate::v2::types::Profile`, and `super::digest` in a
    /// child of a module with `use super::*;` reaches what the grandparent
    /// declares. The module is the longest prefix of `path` with glob
    /// imports; a name its sources provide apart resolves to nothing, as in
    /// [`Project::through_globs`]. `None` when `path` is declared as written, or
    /// nothing provides it.
    pub(super) fn through_glob_imports(&self, path: &str) -> Option<String> {
        if self.declarations.get(path).is_some() {
            return None;
        }
        let mut module = path;
        while let Some((prefix, _)) = module.rsplit_once("::") {
            module = prefix;
            // A private glob is seen only by the module that writes it and
            // the ones below.
            let inside = self.module == module || self.module.starts_with(&format!("{module}::"));
            let sources: Vec<String> = self
                .declarations
                .globs_of(module)
                .iter()
                .filter(|(_, private)| !private || inside)
                .map(|(source, _)| source.clone())
                .collect();
            if sources.is_empty() {
                continue;
            }
            let rest = &path[module.len() + 2..];
            let head = rest.split("::").next().unwrap_or(rest);
            if self
                .declarations
                .get(&format!("{module}::{head}"))
                .is_some()
            {
                return None;
            }
            return match self.through_globs(module, &sources, rest) {
                Globbed::One(target) if target != path => Some(target),
                _ => None,
            };
        }

        None
    }

    /// What an unqualified `rendered` path names through glob imports from
    /// `sources`, asked of the whole index.
    ///
    /// A source provides the path when exactly one file declares the whole
    /// path there, when a file declares its head there, or when a visible
    /// `use` there re-exports its head (followed to where it is declared).
    /// A source the index knows as a type (`use Kind::*;`) is skipped: it
    /// brings in variants, which are not indexed, and never the type's
    /// associated functions. One target is the answer. Several different
    /// ones are ambiguous, as Rust holds two globs naming one item apart,
    /// so none of them is guessed. A source providing nothing by that name,
    /// such as one that does not declare `Vec`, adds nothing, so a standard
    /// name never becomes a made-up path inside the source. Each source is
    /// taken through the project's renamed `mod` declarations first, which
    /// a source recorded before the index was known has not been.
    ///
    /// A source's private `use` (`use super::Profile;` in a child) is
    /// visible, and so brought in, only when `importer`, the module writing
    /// the glob, sits inside the source (`use super::*;`): a parent's
    /// `pub use child::*;` does not import what the child itself imports
    /// privately.
    pub(super) fn through_globs(
        &self,
        importer: &str,
        sources: &[String],
        rendered: &str,
    ) -> Globbed {
        self.through_globs_within(importer, sources, rendered, 0)
    }

    /// [`Project::through_globs`] `depth` globs away from the module that
    /// wrote the first one. A source that provides the name neither as a
    /// declaration nor as a `use` provides it when its own glob imports do
    /// (`pub use types::*;` in a module a child imports with `use
    /// super::*;`), a private glob only to an importer inside the source.
    pub(super) fn through_globs_within(
        &self,
        importer: &str,
        sources: &[String],
        rendered: &str,
        depth: usize,
    ) -> Globbed {
        /// Globs followed from one name at most, which a cycle of glob
        /// imports cannot outrun.
        const MAX_GLOB_DEPTH: usize = 4;
        let head = rendered.split("::").next().unwrap_or(rendered);
        let mut found: Option<String> = None;
        for source in sources {
            let Some(source) = self.renamed(source.clone()) else {
                continue;
            };
            if self.declarations.get(&source).is_some() {
                continue;
            }
            let full = format!("{source}::{rendered}");
            let named = format!("{source}::{head}");
            let provided = match self.declarations.get(&full) {
                Some(1) => Some(full.clone()),
                Some(_) => return Globbed::Ambiguous,
                None if named == full => None,
                None => match self.declarations.get(&named) {
                    Some(1) => Some(full.clone()),
                    Some(_) => return Globbed::Ambiguous,
                    None => None,
                },
            };
            let hidden = self.declarations.is_private_export(&named)
                && !importer.starts_with(&format!("{source}::"));
            let provided = match provided {
                Some(provided) => provided,
                None if hidden => continue,
                None => match self.declarations.export_of(&named) {
                    Some(Some(_)) => match self.through_export(named, full) {
                        Some(provided) => provided,
                        None => continue,
                    },
                    Some(None) => return Globbed::Ambiguous,
                    None if depth < MAX_GLOB_DEPTH => {
                        let nested: Vec<String> = self
                            .declarations
                            .globs_of(&source)
                            .iter()
                            .filter(|(_, private)| {
                                !private || importer.starts_with(&format!("{source}::"))
                            })
                            .map(|(nested, _)| nested.clone())
                            .collect();
                        match self.through_globs_within(importer, &nested, rendered, depth + 1) {
                            Globbed::One(provided) => provided,
                            Globbed::Ambiguous => return Globbed::Ambiguous,
                            Globbed::Absent => continue,
                        }
                    }
                    None => continue,
                },
            };
            match &found {
                Some(known) if *known != provided => return Globbed::Ambiguous,
                _ => found = Some(provided),
            }
        }

        found.map_or(Globbed::Absent, Globbed::One)
    }

    /// `path` followed through the re-export of `name`, its prefix, that a
    /// glob source holds. `None` while that same re-export is being followed
    /// already: a module that shares its name with an item it declares
    /// (`mod peek;` with `pub use peek::peek;` behind a glob) leads back to
    /// it with a path one segment longer each time, so the glob provides
    /// nothing there.
    fn through_export(&self, name: String, path: String) -> Option<String> {
        if !self.following.borrow_mut().insert(name.clone()) {
            return None;
        }
        let provided = self.exported(path);
        self.following.borrow_mut().remove(&name);

        Some(provided)
    }
}

/// What glob imports bring in under one name (see [`Project::through_globs`]).
pub(super) enum Globbed {
    /// No source provides it.
    Absent,
    /// Every source that provides it names this path.
    One(String),
    /// Sources provide it as different items.
    Ambiguous,
}
