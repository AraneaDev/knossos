//! Resolving the paths a file writes to the canonical paths the graph uses.
//!
//! A path is taken through this file's imports and glob imports, the
//! `crate`, `self`, `super` and `Self` roots, the `mod` declarations that
//! place a module elsewhere, and finally the crate-wide declaration index.
//! An answer that rests on a guess says so, so a caller can demand that
//! this file confirms it. The file's own `use` lines are read here first,
//! since they are what every later path resolves through.

use std::collections::{BTreeMap, BTreeSet};

use super::project::{Globbed, Project};
use super::scope::FileScope;
use crate::resolve::{ident_name, is_root, rebase, Aliases};

/// What each name written in one file means: its imports, its modules, and
/// what `Self` stands for.
pub(super) struct Names<'a> {
    /// The file's place in the project.
    pub(super) project: Project<'a>,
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
    /// Each `mod name;` whose module is not `container::name` (a binary
    /// root's or a test target's children, `#[path]`), by its container and
    /// name: a path through `name` there names that module. `None` marks a
    /// name two declarations (under different `cfg`s) send to two modules.
    pub(super) renamed_children: BTreeMap<(String, String), Option<String>>,
    /// The names of [`Walk::exports`] a `mod` of the same name shares, which
    /// only a value can: see [`Declarations::add_value_exports`](super::declarations::Declarations::add_value_exports).
    pub(super) value_exports: BTreeSet<String>,
    /// Every path this file declares (see
    /// [`declaration_paths`](super::declarations::declaration_paths)), which
    /// confirms a type the file names unqualified in its own module whether
    /// or not the index answers for the file.
    pub(super) own_declarations: BTreeSet<String>,
    /// Target type of the current impl block, for resolving `Self`.
    pub(super) self_type: Option<String>,
}

impl<'a> Names<'a> {
    /// The names of a file nothing of which is read yet.
    pub(super) fn new(project: Project<'a>, own_declarations: BTreeSet<String>) -> Self {
        Self {
            project,
            aliases: Default::default(),
            globs: Default::default(),
            pending_globs: Default::default(),
            private_globs: Default::default(),
            module_aliases: Default::default(),
            module_children: Default::default(),
            gated_children: Default::default(),
            renamed_children: Default::default(),
            value_exports: Default::default(),
            own_declarations,
            self_type: None,
        }
    }
}

impl Names<'_> {
    /// The canonical target a syntactic path names, resolved through `use`.
    ///
    /// A path rooted at `::` or `crate` is absolute and taken as written. A path
    /// rooted at `self` or `super` is relative to `container` and is rebased
    /// through [`rebase`] — `self::foo` in `crate::net` names `crate::net::foo`,
    /// and `super::foo` in `crate::net::http` names `crate::net::foo`. A bare or
    /// aliased head is expanded through the import map. Anything the map cannot
    /// place is attributed to `container`, which is where an unqualified name
    /// declared in the same file lives — unless the head names an alias that
    /// was imported ambiguously (two different `use` lines bound the same
    /// local name to two different full paths). That case is not "unknown";
    /// it is known and poisoned, and guessing a target for it would silently
    /// prefer one of the two conflicting imports over the other with no
    /// basis for the choice, so it returns `None` instead of falling through
    /// to the container guess — see `Aliases::is_ambiguous`.
    ///
    /// Returns `None` for an empty path, or for a `super` chain longer than
    /// `container` has segments to give up — see [`rebase`].
    pub(super) fn path_target(&self, container: &str, path: &syn::Path) -> Option<String> {
        self.resolve_path(container, path).map(|(target, _)| target)
    }

    /// [`Walk::path_target`], plus whether the answer still has to be confirmed
    /// against this file's own declarations before an edge is built from it.
    ///
    /// The second element is `true` in two cases. One is the container-relative
    /// fallback: the path was neither rooted (`crate`, `::`, `self`, `super`)
    /// nor expandable through the import map, so the target was assembled by
    /// assuming the name is declared alongside the code that writes it.
    ///
    /// The other is a path of exactly *one* segment that reaches a rooted
    /// branch, which never means what it renders as. `syn` puts a
    /// `leading_colon` on the bare `default` of `<Widget>::default()`, because
    /// the qualified self takes position 0 and the trait is absent, so the path
    /// reads as the absolute `::default`. A lone `self`, the callee of a call
    /// through an `Fn` receiver (`self()`), rebases onto the *enclosing module*
    /// rather than naming anything inside it. Trusting either produced a target
    /// no declaration can match: the literal one-word name `default`, or a
    /// `rust:function:` reference to a path that names a module, which the
    /// reconciler materialises as an external twin of a real node. Multi-segment
    /// rooted paths (`crate::helper`, `::a::b`, `self::go`, `super::go`) mean
    /// exactly what they say and stay trusted.
    ///
    /// A single segment the *import map* expands stays trusted too: `use
    /// a::b::go;` followed by `go()` names `a::b::go` because a `use` line in
    /// this same file said so.
    ///
    /// Callers that can afford an unconfirmed answer (an `impl` self type, which
    /// only ever attaches methods to a path this same file also declares) take
    /// [`Walk::path_target`] and ignore the flag. A `calls` edge cannot: its
    /// target reaches the reconciler as-is, and an unconfirmed target that names
    /// nothing becomes a fabricated external node. See
    /// [`Calls::visit_call`](super::state::Calls::visit_call).
    ///
    /// A path a visible `use` re-exports (`crate::visit::go` under `pub use
    /// cfg::go;`) names the item it imports, which is where the graph
    /// declares it (see [`Walk::exported`]).
    pub(super) fn resolve_path(&self, container: &str, path: &syn::Path) -> Option<(String, bool)> {
        self.resolve_written(container, path)
            .map(|(target, unconfirmed)| (self.project.exported(target), unconfirmed))
    }

    /// Every target [`Walk::resolve_path`] gives `path` across its `cfg`
    /// alternatives: once per alternative a `use` binds its head to
    /// (`platform::flush()` under `use unix as platform;` and
    /// `use windows as platform;`), and once per alternative a re-export it
    /// is written through names (`crate::fs::open` under a gated
    /// `pub use unix::open;` and a Windows one). Only one compiles in any
    /// build, so an edge to each is what the code means; a path with no
    /// alternatives gives what `resolve_path` does.
    pub(super) fn resolve_paths(&self, container: &str, path: &syn::Path) -> Vec<(String, bool)> {
        let head = path
            .segments
            .first()
            .map(|segment| ident_name(&segment.ident))
            .unwrap_or_default();
        // A name that is a value beside a module of the same name (see
        // `resolve_written`) is no path's head, in any build: a longer path
        // goes through the module, not the `cfg` alternatives of the value.
        let through_value =
            path.segments.len() > 1 && self.value_exports.contains(&format!("{container}::{head}"));
        let alternatives = if path.leading_colon.is_none() && !through_value {
            self.aliases.alternatives(&head)
        } else {
            Vec::new()
        };
        let written: Vec<(String, bool)> = if alternatives.is_empty() {
            self.resolve_written(container, path).into_iter().collect()
        } else {
            alternatives
                .iter()
                .filter_map(|alternative| {
                    self.aliases.choose(&head, alternative);
                    let target = self.resolve_written(container, path);
                    self.aliases.unchoose();
                    target
                })
                .collect()
        };
        let mut targets: Vec<(String, bool)> = Vec::new();
        for (target, unconfirmed) in written {
            for exported in self.project.exported_all(target) {
                if !targets.iter().any(|(known, _)| *known == exported) {
                    targets.push((exported, unconfirmed));
                }
            }
        }

        targets
    }

    /// [`Walk::resolve_path`] before re-exports are followed: the path as
    /// the file's imports, roots and `mod` declarations place it.
    pub(super) fn resolve_written(
        &self,
        container: &str,
        path: &syn::Path,
    ) -> Option<(String, bool)> {
        let rendered = path
            .segments
            .iter()
            .map(|segment| ident_name(&segment.ident))
            .collect::<Vec<_>>()
            .join("::");
        if rendered.is_empty() {
            return None;
        }
        let single_segment = path.segments.len() == 1;
        if path.leading_colon.is_some() {
            return match self.project.library_path(&rendered) {
                Some(library) => self.project.renamed(library),
                None => Some(rendered),
            }
            .map(|target| (target, single_segment));
        }
        if rendered == "crate" || rendered.starts_with("crate::") {
            return self
                .project
                .renamed(self.project.anchor_crate(&rendered))
                .map(|target| (target, single_segment));
        }
        if rendered == "Self" || rendered.starts_with("Self::") {
            if let Some(target) = &self.self_type {
                return Some((rendered.replacen("Self", target, 1), single_segment));
            }
        }
        if rendered == "self"
            || rendered.starts_with("self::")
            || rendered == "super"
            || rendered.starts_with("super::")
        {
            return rebase(&self.project.relative_base(container, &rendered), &rendered)
                .and_then(|target| self.project.renamed(target))
                .map(|target| (target, single_segment));
        }
        if let Some(answer) = self.through_renamed_child(container, &rendered) {
            return answer;
        }
        if let Some(answer) = self.through_child_module(container, &rendered) {
            return answer;
        }
        // A path that goes on past a name the module declares a `mod` by
        // starts at that module when its own ungated `use` binds the same
        // name: only a function or a constant can share it, in the other
        // namespace. A block's `use` of the name binds over both.
        if let Some((head, rest)) = rendered.split_once("::") {
            let value = self.value_exports.contains(&format!("{container}::{head}"));
            let module_level = self.aliases.resolve(head)
                == self
                    .module_aliases
                    .get(&(container.to_owned(), head.to_owned()))
                    .cloned()
                    .flatten();
            if value && module_level {
                return self
                    .project
                    .renamed(format!("{container}::{head}::{rest}"))
                    .map(|target| (target, false));
            }
        }
        if let Some(expanded) = self.aliases.expand(&rendered) {
            return Some((expanded, false));
        }
        if let Some(library) = self.project.library_path(&rendered) {
            return self
                .project
                .renamed(library)
                .map(|target| (target, single_segment));
        }
        let head = rendered.split("::").next().unwrap_or(&rendered);
        if self.aliases.is_ambiguous(head) {
            return None;
        }

        // The crate-wide declaration index: an unimported name can still be
        // placed when exactly one file of the project declares it at an
        // address the path could mean. Candidates are tried in Rust scoping
        // order: the enclosing module first, then what its glob imports
        // bring in, then the crate root, then the path as written. So
        // `sign::any_supported_type` from the crate root resolves to the
        // child-module function, and a same-file name to its own container.
        // Unlike the container-relative fallback below, an index hit is
        // trusted outright: the node it names exists in the graph, even when
        // the declaring file is not this one.
        let own = format!("{container}::{rendered}");
        match self.project.declarations.get(&own) {
            Some(1) => return Some((own, false)),
            // Ambiguous across files: guessing would silently prefer one
            // declaration over another, so the scoping winner must not
            // fall through to a weaker candidate.
            Some(_) => return None,
            None => {}
        }
        // A path below a child module that the module only re-exports
        // (`visit::go()` beside `mod visit;`, where `visit` has `pub use
        // impls::go;`) is declared nowhere at that address. Followed to the
        // one declaration the re-export names, it is as certain as a name
        // the index holds, and must not become a guess this file has to
        // confirm: the declaring file is another one.
        if !single_segment {
            let through = self.project.exported(own.clone());
            if through != own && matches!(self.project.declarations.get(&through), Some(1)) {
                return Some((own, false));
            }
        }
        // A type the module declares itself shadows any a glob brings in,
        // so a path below it (`Widget::new`) stays in the module, to be
        // confirmed by this file like any other guess there.
        if !single_segment {
            let head = rendered.split("::").next().unwrap_or(&rendered);
            let own_head = format!("{container}::{head}");
            if self.own_declarations.contains(&own_head)
                || self.project.declarations.get(&own_head).is_some()
            {
                return Some((own, true));
            }
        }
        match self
            .project
            .through_globs(container, &self.glob_sources(container), &rendered)
        {
            Globbed::One(target) => return Some((target, false)),
            Globbed::Ambiguous => return None,
            Globbed::Absent => {}
        }
        // A prelude trait is in scope everywhere, while a crate-root item
        // of that name is in scope only in the crate root: past the module's
        // own declarations and its globs, the prelude wins.
        if !(single_segment && standard_trait(&rendered).is_some()) {
            for candidate in self.index_candidates(container, &rendered) {
                match self.project.declarations.get(&candidate) {
                    Some(1) => return Some((candidate, false)),
                    Some(_) => return None,
                    None => {}
                }
            }
        }

        // A standard trait named bare that nothing in scope declares or
        // imports is the standard library's: `impl From<u8> for Str` in
        // `crate::util` implements `std::convert::From`, never a
        // `crate::util::From` the fallback below would guess.
        if single_segment {
            if let Some(standard) = standard_trait(&rendered) {
                return Some((standard.to_owned(), false));
            }
        }

        Some((format!("{container}::{rendered}"), true))
    }

    /// A path whose head is a `mod name;` of `container` that names a module
    /// other than `container::name` (see [`Walk::renamed_children`]), placed
    /// in that module and answered by the declaration index as any other
    /// child-module path is: one declaration is trusted, several resolve to
    /// nothing, none leaves the target to be confirmed by this file. `None`
    /// for any other path.
    #[allow(clippy::option_option)]
    fn through_renamed_child(
        &self,
        container: &str,
        rendered: &str,
    ) -> Option<Option<(String, bool)>> {
        let (head, rest) = rendered.split_once("::")?;
        let Some(child) = self
            .renamed_children
            .get(&(container.to_owned(), head.to_owned()))?
        else {
            return Some(None);
        };
        let target = format!("{child}::{rest}");

        Some(match self.project.declarations.get(&target) {
            Some(1) => Some((target, false)),
            Some(_) => None,
            None => {
                let exported = self.project.exported(target.clone());
                let confirmed =
                    exported != target && self.project.declarations.get(&exported) == Some(&1);
                Some((target, !confirmed))
            }
        })
    }

    /// A multi-segment path whose head is both an import and a child module
    /// the import reaches into: `parse::helper()` beside `mod parse;` and
    /// `pub use parse::parse;` names the module's `helper`, since only a
    /// module has items below it. `None` for any other path.
    #[allow(clippy::option_option)]
    fn through_child_module(
        &self,
        container: &str,
        rendered: &str,
    ) -> Option<Option<(String, bool)>> {
        let (head, rest) = rendered.split_once("::")?;
        let module = format!("{container}::{head}");
        let imported = self.aliases.expand(head)?;
        if !imported.starts_with(&format!("{module}::")) {
            return None;
        }

        Some(
            self.project
                .renamed(format!("{module}::{rest}"))
                .map(|target| (target, false)),
        )
    }

    /// The paths past the enclosing module and its globs that an
    /// unqualified `rendered` path could name, in scoping order: the crate
    /// root, then the path as written.
    fn index_candidates(&self, container: &str, rendered: &str) -> Vec<String> {
        let mut candidates = Vec::with_capacity(2);
        if container != self.project.crate_root() {
            candidates.push(format!("{}::{rendered}", self.project.crate_root()));
        }
        if rendered != format!("{container}::{rendered}") {
            candidates.push(rendered.to_owned());
        }

        candidates
    }

    /// Move the finished walk's resolution state out (see [`FileScope`]).
    pub(super) fn take_scope(&mut self) -> FileScope {
        FileScope {
            module_aliases: std::mem::take(&mut self.module_aliases),
            globs: std::mem::take(&mut self.globs),
            crate_module: std::mem::take(&mut self.project.crate_module),
            declared: self.own_declarations.clone(),
        }
    }

    /// The modules the glob imports `container` itself declares import
    /// from, in the order written: only those bring names into it.
    pub(super) fn glob_sources(&self, container: &str) -> Vec<String> {
        self.globs
            .iter()
            .filter(|(declared_in, _)| declared_in == container)
            .map(|(_, glob)| glob.clone())
            .collect()
    }

    /// The path one `use` leaf written in `container` imports, before
    /// re-exports are followed: through a `mod` of `container` (`children`,
    /// unless the path is rooted at `::`), the `crate`, `self` and `super`
    /// roots and the project's renamed `mod` declarations. `None` when a
    /// child or a rename is ambiguous, or a `super` chain runs out.
    pub(super) fn imported_path(
        &self,
        container: &str,
        children: &BTreeMap<String, Option<String>>,
        unrooted: bool,
        written: &str,
    ) -> Option<String> {
        let written = match through_child(children, unrooted, written) {
            Some(Some(written)) => written,
            Some(None) => return None,
            None => written.to_owned(),
        };
        if let Some(through) = self.through_rooted_glob(container, children, unrooted, &written) {
            return self.project.renamed(through);
        }

        let anchored = self.project.anchor_crate(&written);
        rebase(&self.project.relative_base(container, &anchored), &anchored)
            .and_then(|full| self.project.renamed(full))
    }

    /// A `use` path whose first segment only a glob import of `container`
    /// brings into scope, rewritten through it: `use process::run;` under
    /// `use super::*;`, where the parent has `use super::process;`. Only a
    /// glob rooted at `self`, `super` or `crate` is read, which needs no
    /// other `use` of the file to place. `None` when the head is rooted, a
    /// child or this module's own item, or no such glob provides it.
    pub(super) fn through_rooted_glob(
        &self,
        container: &str,
        children: &BTreeMap<String, Option<String>>,
        unrooted: bool,
        written: &str,
    ) -> Option<String> {
        let (head, rest) = match written.split_once("::") {
            Some((head, rest)) => (head, Some(rest)),
            None => (written, None),
        };
        if !unrooted
            || is_root(head)
            || children.contains_key(head)
            || self
                .own_declarations
                .contains(&format!("{container}::{head}"))
        {
            return None;
        }
        let mut sources: Vec<String> = self
            .pending_globs
            .iter()
            .filter(|(declared_in, glob, absolute, _, _)| {
                declared_in == container
                    && !absolute
                    && is_root(glob.split("::").next().unwrap_or(glob))
            })
            .filter_map(|(_, glob, _, _, _)| {
                let anchored = self.project.anchor_crate(glob);
                rebase(&self.project.relative_base(container, &anchored), &anchored)
                    .and_then(|full| self.project.renamed(full))
            })
            .collect();
        sources.extend(self.glob_sources(container));
        sources.dedup();
        if sources.is_empty() {
            return None;
        }
        match self.project.through_globs(container, &sources, head) {
            Globbed::One(target) => Some(match rest {
                Some(rest) => format!("{target}::{rest}"),
                None => target,
            }),
            Globbed::Absent | Globbed::Ambiguous => None,
        }
    }
}

/// A `use` path whose head names a `mod` of the module it is written in,
/// rewritten onto that module's path (see [`mod_child`]); `Some(None)` when
/// two declarations of that name load different modules, `None` for any
/// other path. A leading `::` (`unrooted` false) always names a crate.
#[allow(clippy::option_option)]
pub(super) fn through_child(
    children: &BTreeMap<String, Option<String>>,
    unrooted: bool,
    path: &str,
) -> Option<Option<String>> {
    if !unrooted {
        return None;
    }
    let (head, rest) = match path.split_once("::") {
        Some((head, rest)) => (head, Some(rest)),
        None => (path, None),
    };
    let child = children.get(head)?;

    Some(child.as_ref().map(|child| match rest {
        Some(rest) => format!("{child}::{rest}"),
        None => child.clone(),
    }))
}

/// The standard library path of a trait the Rust 2021 prelude brings into
/// every module, by its bare name. A trait outside the prelude (`Display`,
/// `Hash`) is in scope only through an import, which resolves it.
pub(super) fn standard_trait(name: &str) -> Option<&'static str> {
    Some(match name {
        "AsMut" => "std::convert::AsMut",
        "AsRef" => "std::convert::AsRef",
        "From" => "std::convert::From",
        "Into" => "std::convert::Into",
        "TryFrom" => "std::convert::TryFrom",
        "TryInto" => "std::convert::TryInto",
        "Clone" => "std::clone::Clone",
        "Copy" => "std::marker::Copy",
        "Send" => "std::marker::Send",
        "Sized" => "std::marker::Sized",
        "Sync" => "std::marker::Sync",
        "Unpin" => "std::marker::Unpin",
        "Default" => "std::default::Default",
        "Eq" => "std::cmp::Eq",
        "Ord" => "std::cmp::Ord",
        "PartialEq" => "std::cmp::PartialEq",
        "PartialOrd" => "std::cmp::PartialOrd",
        "DoubleEndedIterator" => "std::iter::DoubleEndedIterator",
        "ExactSizeIterator" => "std::iter::ExactSizeIterator",
        "Extend" => "std::iter::Extend",
        "FromIterator" => "std::iter::FromIterator",
        "IntoIterator" => "std::iter::IntoIterator",
        "Iterator" => "std::iter::Iterator",
        "Drop" => "std::ops::Drop",
        "Fn" => "std::ops::Fn",
        "FnMut" => "std::ops::FnMut",
        "FnOnce" => "std::ops::FnOnce",
        "ToOwned" => "std::borrow::ToOwned",
        "ToString" => "std::string::ToString",
        _ => return None,
    })
}
