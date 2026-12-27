//! A file's `use` lines, read before anything else: each name they bind,
//! where it is placed, and the `imports` edges they leave.

use std::collections::{BTreeMap, BTreeSet};

use syn::spanned::Spanned;
use syn::Item;

use super::cfg::cfg_predicate;
use super::exports::Exports;
use super::paths::{through_child, Names};
use crate::facts::{reference, Facts};
use crate::resolve::{
    flatten_use, glob_prefixes, ident_name, is_root, parent_module, rebase, UseLeaf,
};

/// Reads the `use` items of a file, module by module.
pub(super) struct UseReader<'r, 'a> {
    /// Where the `imports` edges go.
    facts: &'r mut Facts,
    /// What the names the `use` items bind come to mean.
    names: &'r mut Names<'a>,
    /// What they re-export.
    exports: &'r mut Exports,
    /// The files this file's `mod` declarations load, whose own placement
    /// decided the module each declaration names.
    placed: BTreeSet<String>,
}

impl<'r, 'a> UseReader<'r, 'a> {
    /// Read every `use` of a file's `items`, inline modules included, and
    /// return the files its `mod` declarations load.
    pub(super) fn read_file(
        facts: &'r mut Facts,
        names: &'r mut Names<'a>,
        exports: &'r mut Exports,
        items: &[Item],
    ) -> BTreeSet<String> {
        let container = names.project.module.clone();
        let mut reader = UseReader {
            facts,
            names,
            exports,
            placed: BTreeSet::new(),
        };
        reader.read(&container, items);

        reader.placed
    }

    /// Record every `use` in this item list, emitting one `imports` edge each.
    ///
    /// Imports are collected before declarations are walked, because a call in
    /// the first function may name something imported at the bottom of the file.
    ///
    /// `container` only drives recursion into nested `mod` blocks — it builds
    /// the canonical path passed to a further-nested `read` call — and
    /// never the edge source, which is always `self.names.project.module`, the file's own
    /// module, regardless of how deep the `use` line is nested.
    ///
    /// A nested `mod` block's `use` lines are still collected into the same
    /// file-wide alias map. That is wider than Rust's own scoping, which would
    /// hide them from the outer module, and it is the deliberate trade: this
    /// worker resolves names to emit edges, and a name that resolves in the
    /// file it appears in produces a true edge whichever block declared it.
    /// That flatness has a cost the map itself owns up to: two different `use`
    /// lines in different modules that import different full paths under the
    /// same local name collide. See `Aliases::insert_gated` for how that collision
    /// is handled without ever emitting a silently wrong edge.
    ///
    /// `flatten_use` renders a `self`- or `super`-rooted leaf literally
    /// (`self::foo`, `super::foo`); [`rebase`] resolves that against
    /// `container`, the module the `use` line actually appears in, before the
    /// leaf becomes an edge target or an alias. A leaf `rebase` cannot place —
    /// a `super` chain longer than `container` has segments to give up —
    /// contributes neither an edge nor an alias.
    ///
    /// The edge points at the MODULE the imported name lives in, not at the
    /// name itself: `use a::b::C;` emits `imports` to `rust:module:a::b`, and
    /// `C` goes into the alias map, exactly as `visit_ImportFrom` in
    /// `workers/python/bin/knossos_python/collector.py` splits the two. A `use`
    /// overwhelmingly names a struct, trait, or function, whose real node kind
    /// is `class`, `interface`, or `function`, so targeting
    /// `rust:module:a::b::C` resolved against nothing and made the reconciler
    /// synthesise an external module that shadowed the very symbol the file had
    /// already declared. The module is a node the graph genuinely holds. Two
    /// shapes need no truncation: a single-segment `use foo;` already names a
    /// module (see [`parent_module`]), and a `self` leaf already names its
    /// prefix module (see [`crate::resolve::UseLeaf::names_module`]).
    ///
    /// Several symbols imported from the same module each produce an edge to
    /// that module; the core collapses them to one per kind, source, target
    /// and owner, so a module importing from the same place on ten separate
    /// lines still stores one row.
    fn read(&mut self, container: &str, items: &[Item]) {
        let children = self.read_children(container, items);
        let written = written_leaves(items);
        for item in items {
            match item {
                Item::Use(node) => self.set_aside_globs(container, &children.modules, node),
                Item::Mod(node) => {
                    if let Some((_, inner)) = &node.content {
                        let nested = format!("{container}::{}", ident_name(&node.ident));
                        self.read(&nested, inner);
                    }
                }
                _ => {}
            }
        }
        let placed = self.place(container, &children, &written);
        let source = reference("module", &self.names.project.module);
        for (leaf, alternatives) in written.into_iter().zip(placed) {
            // A leaf placed through a name `cfg` alternatives bind
            // (`pub use platform::open;`) binds each of their paths.
            let gated = alternatives.len() > 1 || leaf.gated;
            for full in alternatives {
                let binding = Binding {
                    leaf: leaf.leaf.clone(),
                    full,
                    gated,
                    private: leaf.private,
                };
                self.bind(container, &source, leaf.span, binding);
            }
        }
    }

    /// The child modules `container` declares, recorded for every later
    /// path through one.
    ///
    /// `use policy::Policy;` beside `mod policy;` names that child module:
    /// since the 2018 edition a path's first segment may be any name in
    /// scope, and a module declared here is one. Left as written, the path
    /// read as an external crate's.
    fn read_children(&mut self, container: &str, items: &[Item]) -> Children {
        let mut modules: BTreeMap<String, Option<String>> = BTreeMap::new();
        let mut ungated: BTreeSet<String> = BTreeSet::new();
        for item in items {
            let Item::Mod(node) = item else {
                continue;
            };
            let (child, file) = self.names.project.child(container, node);
            self.placed.extend(file);
            let name = ident_name(&node.ident);
            if cfg_predicate(&node.attrs).is_none() {
                ungated.insert(name.clone());
            }
            match modules.get(&name) {
                Some(Some(existing)) if *existing != child => {
                    modules.insert(name, None);
                }
                Some(_) => {}
                None => {
                    modules.insert(name, Some(child));
                }
            }
        }
        for (name, child) in &modules {
            if child.as_deref() != Some(format!("{container}::{name}").as_str()) {
                self.names
                    .renamed_children
                    .insert((container.to_owned(), name.clone()), child.clone());
            }
        }
        let gated: BTreeSet<String> = modules
            .keys()
            .filter(|name| !ungated.contains(*name))
            .cloned()
            .collect();
        for name in &gated {
            self.names
                .gated_children
                .insert((container.to_owned(), name.clone()));
        }
        self.names
            .module_children
            .insert(container.to_owned(), modules.clone());

        Children { modules, gated }
    }

    /// Set the glob imports of one `use` aside until every alias in the
    /// file is known (see [`Names::resolve_globs`]).
    fn set_aside_globs(
        &mut self,
        container: &str,
        children: &BTreeMap<String, Option<String>>,
        node: &syn::ItemUse,
    ) {
        let unrooted = node.leading_colon.is_none();
        let mut globs = Vec::new();
        glob_prefixes(&node.tree, "", &mut globs);
        for glob in globs {
            let written = match through_child(children, unrooted, &glob) {
                Some(Some(written)) => written,
                Some(None) => continue,
                None => glob,
            };
            self.names.pending_globs.push((
                container.to_owned(),
                written,
                !unrooted,
                node.span(),
                matches!(node.vis, syn::Visibility::Inherited),
            ));
        }
    }

    /// Where each leaf written in `container` imports from (see
    /// [`Project::place_scope_leaves`](super::project::Project::place_scope_leaves)).
    fn place(
        &self,
        container: &str,
        children: &Children,
        written: &[WrittenLeaf],
    ) -> Vec<Vec<String>> {
        let leaves: Vec<(UseLeaf, bool)> = written
            .iter()
            .map(|written| (written.leaf.clone(), written.unrooted))
            .collect();
        let gated: Vec<bool> = written.iter().map(|written| written.gated).collect();
        let names = &*self.names;
        names.project.place_scope_leaves(
            &leaves,
            &gated,
            &children.modules,
            &children.gated,
            |leaf, unrooted| {
                let head = leaf.full.split("::").next().unwrap_or(&leaf.full);
                let own = format!("{container}::{head}");
                if unrooted
                    && !is_root(head)
                    && !children.modules.contains_key(head)
                    && names.own_declarations.contains(&own)
                {
                    return names.project.renamed(format!("{container}::{}", leaf.full));
                }
                names.imported_path(container, &children.modules, unrooted, &leaf.full)
            },
        )
    }

    /// Record one module-level `use` leaf `container` imports `full` by:
    /// its `imports` edge, its re-export when the `use` is visible, and the
    /// name it binds.
    fn bind(&mut self, container: &str, source: &str, span: proc_macro2::Span, binding: Binding) {
        let Binding {
            leaf,
            full,
            gated,
            private,
        } = binding;
        let module = if leaf.names_module {
            full.clone()
        } else {
            parent_module(&full).to_owned()
        };
        // The import names the module the source wrote; the alias, what that
        // name is declared as. A leaf naming an item of `container` itself
        // (`pub use LazyCell as LazyLock;`) imports no other module.
        if module != container {
            import(self.facts, source, &module, span);
        }
        // A trait's methods can only be called where it is in scope, so a
        // `use` of one (`as _` included) is what uses it, even when the
        // calls resolve to nothing the graph holds: an extension trait on
        // another crate's type.
        if !leaf.names_module {
            let trait_path = self.names.project.exported(full.clone());
            if self.names.project.declarations.is_trait(&trait_path) {
                let endpoint = reference("interface", &trait_path);
                self.facts
                    .speculative_edge("references", source, &endpoint, span);
            }
        }
        // A name `container` declares an item by as well as imports belongs
        // to `#[cfg]` alternatives (`pub use LazyCell as LazyLock;` beside a
        // `struct LazyLock` under another `cfg`): which one compiles is
        // unknown, so the name re-exports nothing and keeps naming the item
        // declared here.
        let name = format!("{container}::{}", leaf.alias);
        if self.names.own_declarations.contains(&name) {
            self.exports.bind_beside_item(name, full, gated);
            return;
        }
        // A name `container` declares a `mod` by as well as imports is two
        // names in two namespaces: the import can only be a function or a
        // constant (`use proto::catalog;` beside `mod catalog;`). It names
        // that path alone; a longer one goes through the module.
        let alternative_module = gated
            && self
                .names
                .gated_children
                .contains(&(container.to_owned(), leaf.alias.clone()));
        if !alternative_module
            && self
                .names
                .module_children
                .get(container)
                .is_some_and(|children| children.contains_key(&leaf.alias))
        {
            self.names.value_exports.insert(name.clone());
        }
        // A private `use` is a path too, from the module's descendants:
        // `use super::platform;` in a child names what the parent's own
        // `use unix as platform;` imports. Compiling code only goes through
        // one where it is visible, so every binding is recorded.
        if leaf.alias != "_" {
            self.exports.bind(&name, &full, gated, private);
        }
        let full = self.names.project.exported(full);
        let key = (container.to_owned(), leaf.alias.clone());
        match self.names.module_aliases.get(&key) {
            Some(Some(existing)) if existing != &full => {
                self.names.module_aliases.insert(key, None);
            }
            Some(_) => {}
            None => {
                self.names.module_aliases.insert(key, Some(full.clone()));
            }
        }
        self.names.aliases.insert_gated(leaf.alias, full, gated);
    }
}

impl Names<'_> {
    /// Resolve the glob imports [`UseReader::read`] set aside, now that
    /// every alias in the file is known: `use parts::*;` beside
    /// `use crate::left as parts;` imports from `crate::left`, whichever line
    /// comes first.
    pub(super) fn resolve_globs(&mut self, facts: &mut Facts) {
        let source = reference("module", &self.project.module);
        for (container, written, absolute, span, private) in std::mem::take(&mut self.pending_globs)
        {
            // `::dep::*` names the external crate whatever the file calls
            // `dep`; otherwise a leading alias is one this module declares.
            let expanded = if absolute {
                written
            } else {
                let (head, rest) = written.split_once("::").unwrap_or((written.as_str(), ""));
                match self
                    .module_aliases
                    .get(&(container.clone(), head.to_owned()))
                {
                    Some(Some(full)) if rest.is_empty() => full.clone(),
                    Some(Some(full)) => format!("{full}::{rest}"),
                    // `use Kind::*;` beside `enum Kind` names this module's.
                    None if !is_root(head)
                        && self
                            .own_declarations
                            .contains(&format!("{container}::{head}")) =>
                    {
                        format!("{container}::{written}")
                    }
                    _ => written.clone(),
                }
            };
            let Some(full) = rebase(&container, &self.project.anchor_crate(&expanded))
                .and_then(|full| self.project.renamed(full))
            else {
                continue;
            };
            import(facts, &source, &full, span);
            let glob = (container, full);
            if private {
                self.private_globs.insert(glob.clone());
            }
            if !self.globs.contains(&glob) {
                self.globs.push(glob);
            }
        }
    }
}

/// The modules one module declares by `mod`.
struct Children {
    /// The module each name loads, `None` for a name two declarations send
    /// to two modules.
    modules: BTreeMap<String, Option<String>>,
    /// The names every `mod` of which is under a `cfg`: only beside one of
    /// those may a gated `use` of the name be another build's module.
    gated: BTreeSet<String>,
}

/// One leaf of a `use` item, as written.
struct WrittenLeaf {
    /// The leaf.
    leaf: UseLeaf,
    /// Whether its path has no leading `::`.
    unrooted: bool,
    /// Whether a `cfg` gates its `use`.
    gated: bool,
    /// Whether its `use` is private.
    private: bool,
    /// Where its item is, for evidence.
    span: proc_macro2::Span,
}

/// Every leaf the `use` and `extern crate` items among `items` bind.
///
/// `pub extern crate grep_searcher as searcher;` binds and re-exports the
/// crate as `use ::grep_searcher as searcher;` would, which is how a facade
/// crate exposes its parts. Each is read as that `use`, before the others.
fn written_leaves(items: &[Item]) -> Vec<WrittenLeaf> {
    let mut written = Vec::new();
    for item in items {
        if let Item::ExternCrate(node) = item {
            if let Some(node) = extern_crate_use(node) {
                push_leaves(&node, item.span(), &mut written);
            }
        }
    }
    for item in items {
        if let Item::Use(node) = item {
            push_leaves(node, item.span(), &mut written);
        }
    }

    written
}

/// Add the leaves of one `use` to `written`.
fn push_leaves(node: &syn::ItemUse, span: proc_macro2::Span, written: &mut Vec<WrittenLeaf>) {
    let mut leaves = Vec::new();
    flatten_use(&node.tree, "", &mut leaves);
    written.extend(leaves.into_iter().map(|leaf| WrittenLeaf {
        leaf,
        unrooted: node.leading_colon.is_none(),
        gated: cfg_predicate(&node.attrs).is_some(),
        private: matches!(node.vis, syn::Visibility::Inherited),
        span,
    }));
}

/// The edge a `use` leaves from `source` to the scope it imports from.
///
/// A scope whose last segment is UpperCamelCase is a type, not a module:
/// `use crate::errors::Error::Io;` and `use Error::*;` take variants or
/// associated items of `Error`, so they reference the type (speculative,
/// struct or trait being unknown) instead of importing a module the graph
/// would invent.
pub(super) fn import(facts: &mut Facts, source: &str, scope: &str, span: proc_macro2::Span) {
    let last = scope.rsplit("::").next().unwrap_or(scope);
    if scope.contains("::") && last.starts_with(char::is_uppercase) {
        for kind in ["class", "interface"] {
            facts.speculative_edge("references", source, &reference(kind, scope), span);
        }
        return;
    }
    facts.edge(
        "imports",
        source,
        &reference("module", scope),
        "certain",
        span,
    );
}

/// One path a module-level `use` leaf binds its name to.
pub(super) struct Binding {
    /// The leaf as written.
    leaf: UseLeaf,
    /// The path it imports.
    full: String,
    /// Whether that path is one `cfg` alternative of the name: the `use`
    /// itself is gated, or it is written through a name gated `use` items
    /// bind apart.
    gated: bool,
    /// Whether the `use` is private, visible only in its module and the
    /// modules below it.
    private: bool,
}

/// The rooted `use` an `extern crate` item is equivalent to:
/// `extern crate a as b;` is `use ::a as b;`, `extern crate a;` is `use ::a;`.
/// `extern crate self as name;` names this crate, which no rooted path can,
/// so it is left out.
pub(super) fn extern_crate_use(node: &syn::ItemExternCrate) -> Option<syn::ItemUse> {
    if node.ident == "self" {
        return None;
    }
    let tree = match &node.rename {
        Some((as_token, rename)) => syn::UseTree::Rename(syn::UseRename {
            ident: node.ident.clone(),
            as_token: *as_token,
            rename: rename.clone(),
        }),
        None => syn::UseTree::Name(syn::UseName {
            ident: node.ident.clone(),
        }),
    };
    Some(syn::ItemUse {
        attrs: node.attrs.clone(),
        vis: node.vis.clone(),
        use_token: syn::token::Use::default(),
        leading_colon: Some(syn::token::PathSep::default()),
        tree,
        semi_token: node.semi_token,
    })
}
