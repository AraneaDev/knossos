//! `impl` blocks: the type each is for, the trait it implements, and the
//! methods, associated types and `implements` edges it declares.

use std::collections::BTreeSet;

use syn::spanned::Spanned;
use syn::{ImplItem, Item, Type};

use super::calls::is_wasm_bindgen;
use super::cfg::{cfg_predicate, item_attrs};
use super::items::{Member, Owner};
use super::labels::{path_label, type_label};
use super::signatures::{record_impl_trait, trait_impl_entry};
use super::state::Walk;
use super::types::{class_of, Types};

use crate::facts::reference;
use crate::resolve::{ident_name, is_standard_type};

/// One `impl` block, where it is written.
pub(super) struct ImplBlock<'n> {
    /// The path of the module that writes it.
    pub(super) container: &'n str,
    /// The node kind of `container`.
    pub(super) container_kind: &'n str,
    /// The block.
    pub(super) node: &'n syn::ItemImpl,
    /// Where it is, for evidence.
    pub(super) span: proc_macro2::Span,
}

impl ImplBlock<'_> {
    /// Walk an `impl` block's methods onto the type it implements, with the
    /// `implements` edge of a trait impl.
    pub(super) fn walk(&self, walk: &mut Walk<'_>) {
        // `impl OwnedChild` where `OwnedChild` is `#[cfg(unix)] pub use
        // unix::OwnedChild;` beside a Windows one: the block adds to
        // whichever compiles, so it is walked once per alternative.
        let head = match self.node.self_ty.as_ref() {
            Type::Path(path) if path.qself.is_none() && path.path.leading_colon.is_none() => path
                .path
                .segments
                .first()
                .map(|segment| ident_name(&segment.ident)),
            _ => None,
        };
        let alternatives = head
            .as_deref()
            .map(|head| walk.types.names.aliases.alternatives(head))
            .unwrap_or_default();
        if let (Some(head), false) = (head, alternatives.is_empty()) {
            for alternative in alternatives {
                walk.types.names.aliases.choose(&head, &alternative);
                self.walk_as_read(walk);
                walk.types.names.aliases.unchoose();
            }
            return;
        }
        self.walk_as_read(walk);
    }

    /// [`ImplBlock::walk`] for one reading of the block's type.
    fn walk_as_read(&self, walk: &mut Walk<'_>) {
        let Some(target) = self.target(walk) else {
            return;
        };
        // The impl target may live in another file. Its `implements`
        // and `contains` edges use it as their SOURCE, and a source
        // the contribution never declared is normally filtered in
        // `Facts::finish`; the crate-wide index vouching for it keeps
        // those edges instead of orphaning the methods. The index is
        // the only acceptable vouching: it holds only files the core
        // discovered and this worker parsed, so a vouch also
        // guarantees the declaring file has a contribution, in this
        // request or cached, whose node will resolve. A target the
        // index cannot place stays unvouched and the edges ride out
        // the old drop, because a `contains` edge whose source names
        // nothing would make reconciliation throw.
        if walk.types.names.project.declarations.get(&target).copied() == Some(1) {
            walk.facts
                .external_unless_declared(&reference("class", &target));
        }
        let old_target = walk.types.names.self_type.replace(target.clone());
        self.record_associated_types(walk, &target);
        self.record_implements(walk, &target);
        self.walk_methods(walk, &target);
        walk.types.names.self_type = old_target;
    }

    /// The canonical path an `impl` block's members attach to, or `None` for
    /// an inherent impl that names no type.
    ///
    /// An `impl` block is not a node: it declares members of a type that is
    /// declared elsewhere, possibly in another file. Its methods are attached
    /// to the type's canonical path so both halves of a split definition land
    /// on the same node. When that type was not declared in this file,
    /// `Facts::finish` drops the resulting `contains` edge (its source was
    /// never emitted as a node here) while the method nodes themselves still
    /// stand.
    fn target(&self, walk: &mut Walk<'_>) -> Option<String> {
        let target = match (
            walk.types.type_path(self.container, &self.node.self_ty),
            &self.node.trait_,
        ) {
            (Some(target), _) => target,
            // `impl<M: Matcher> Matcher for &M`: a blanket impl over a type
            // parameter, or a reference or tuple, names no type to attach to.
            // The block still implements the trait, so it becomes the
            // container, as an impl for a foreign type does below.
            (None, Some((trait_path, _))) => {
                let type_name = type_label(&self.node.self_ty);
                self.declare_trait_impl(walk, trait_path, &type_name)
            }
            (None, None) => return None,
        };
        // A type from outside this crate can only take a trait impl
        // (the orphan rule), and its path is a name the project does
        // not own: attaching methods there declared `std::sync::Arc::x`
        // with nothing tying them to the trait they implement. The
        // block itself is the project's, so it becomes the container.
        // So is a primitive or prelude type named bare that nothing in
        // scope declares or imports (`impl PartialEq<u8> for String`,
        // `impl Shout for str`), which the enclosing-module guess would
        // otherwise make a type of this module.
        let root = walk.types.names.project.crate_root().to_owned();
        let unplaced = match self.node.self_ty.as_ref() {
            Type::Path(path) if path.qself.is_none() && path.path.leading_colon.is_none() => {
                path.path.segments.len() == 1
                    && is_standard_type(&ident_name(&path.path.segments[0].ident))
                    && walk.types.stated_type(self.container, &path.path).is_none()
            }
            _ => false,
        };
        Some(match &self.node.trait_ {
            Some((trait_path, _))
                if unplaced || (target != root && !target.starts_with(&format!("{root}::"))) =>
            {
                let type_name = target.rsplit("::").next().unwrap_or(&target).to_owned();
                self.declare_trait_impl(walk, trait_path, &type_name)
            }
            _ => target,
        })
    }

    /// Declare the `<impl Trait for Type>` class that contains the members of
    /// an impl block with no project type to attach them to.
    fn declare_trait_impl(
        &self,
        walk: &mut Walk<'_>,
        trait_path: &syn::Path,
        type_name: &str,
    ) -> String {
        let trait_name = trait_path
            .segments
            .last()
            .map(|segment| ident_name(&segment.ident))
            .unwrap_or_default();
        let canonical = walk.declare(
            self.container,
            self.container_kind,
            &format!("<impl {trait_name} for {type_name}>"),
            "class",
            self.span,
        );
        // The block is used wherever a bound on its trait is met
        // (`fn read<T: NativeValue>(..)` called with a `u32`), which leaves
        // no edge to it: it fulfils the trait, as its methods do.
        walk.facts
            .node_attribute(&canonical, "trait_impl", serde_json::Value::Bool(true));
        canonical
    }

    /// Record each associated type of an impl block as an alias of the type it
    /// names, so a path through `Target::Assoc` resolves to it.
    fn record_associated_types(&self, walk: &mut Walk<'_>, target: &str) {
        for member in &self.node.items {
            if let ImplItem::Type(associated) = member {
                if let Some(named) = walk.types.receiver_type(self.container, &associated.ty) {
                    walk.types.type_aliases.insert(
                        format!("{target}::{}", ident_name(&associated.ident)),
                        named,
                    );
                }
            }
        }
    }

    /// Emit the `implements` edge of a trait impl.
    ///
    /// `impl Trait for Type` names both endpoints explicitly, so the edge is
    /// `certain`. The trait name is resolved the same way any other path is,
    /// through `use` and the `self`/`super`/`crate` prefixes.
    fn record_implements(&self, walk: &mut Walk<'_>, target: &str) {
        if let Some((trait_path, _)) = &self.node.trait_ {
            if let Some(interface) = walk.types.names.path_target(self.container, trait_path) {
                walk.facts.edge(
                    "implements",
                    &reference("class", target),
                    &reference("interface", &interface),
                    "certain",
                    self.span,
                );
            }
        }
    }

    /// Declare and walk the methods of an impl block under `target`, with the
    /// facts only impl methods carry: the declared return type, `overrides`
    /// for a trait impl, and `runtime_invoked` for what the runtime calls.
    fn walk_methods(&self, walk: &mut Walk<'_>, target: &str) {
        // `impl Drop for T` is the one trait whose method the runtime
        // calls: nothing in the graph names `drop`, so it reads as
        // unreferenced however heavily the type is used. Marked here,
        // on the trait rather than on the method name, so an ordinary
        // inherent method that happens to be called `drop` keeps its
        // reference check.
        let drop_impl = self.node.trait_.as_ref().is_some_and(|(path, _)| {
            path.segments
                .last()
                .is_some_and(|segment| segment.ident == "Drop")
        });
        // `#[wasm_bindgen] impl T`: JavaScript calls what the bindings
        // export, the public methods and the constructor, and nothing
        // in Rust has to.
        let exported_impl = self.node.attrs.iter().any(is_wasm_bindgen);
        walk.trait_impls.extend(trait_impl_entry(target, self.node));
        let outer = walk.types.enter_type_params(&self.node.generics);
        // A block [`ImplBlock::target`] declared for a trait impl with no
        // project type (`<impl Matcher for &M>`) already names the impl.
        let segment = match &self.node.trait_ {
            Some((trait_path, _)) if !target.ends_with('>') => {
                Some(format!("<impl {}>", path_label(trait_path)))
            }
            _ => None,
        };
        let owner = Owner {
            path: target,
            kind: "class",
            segment: segment.as_deref(),
            self_type: Some(&self.node.self_ty),
        };
        for member in &self.node.items {
            if let ImplItem::Fn(method) = member {
                let name = ident_name(&method.sig.ident);
                walk.walk_member_fn(
                    self.container,
                    &owner,
                    &Member {
                        attrs: &method.attrs,
                        signature: &method.sig,
                        // A trait impl's method is as public as the trait.
                        visibility: self.node.trait_.is_none().then_some(&method.vis),
                        block: Some(&method.block),
                        span: member.span(),
                    },
                    |walk, method_canonical| {
                        // The declared return type, which is what a call on the
                        // result resolves through in the core (`method_of_return`).
                        // Speculative: `String` or `Vec<T>` names nothing here.
                        if let syn::ReturnType::Type(_, returned) = &method.sig.output {
                            if let Some(returned) = walk
                                .types
                                .receiver_type(self.container, returned)
                                .and_then(|returned| class_of(&returned).map(str::to_owned))
                            {
                                walk.facts.speculative_edge(
                                    "returns",
                                    &reference("method", method_canonical),
                                    &reference("class", &returned),
                                    method.sig.output.span(),
                                );
                            }
                        }
                        // Every method of a trait impl fulfils a member the
                        // trait declares, and is reached through the trait,
                        // which may be a dependency's (`Default`, a visitor)
                        // whose members the graph cannot see.
                        if let Some((trait_path, _)) = &self.node.trait_ {
                            walk.facts.node_attribute(
                                method_canonical,
                                "overrides",
                                serde_json::Value::Bool(true),
                            );
                            record_impl_trait(walk.facts, method_canonical, trait_path, self.node);
                        }
                        if (drop_impl && name == "drop")
                            || (exported_impl && matches!(method.vis, syn::Visibility::Public(_)))
                        {
                            walk.facts.node_attribute(
                                method_canonical,
                                "runtime_invoked",
                                serde_json::Value::Bool(true),
                            );
                        }
                    },
                );
            }
        }
        walk.types.type_params = outer;
    }
}

/// Record the path of every method the `impl` blocks of `items`
/// (inline modules included) declare, as [`ImplBlock::walk`] would
/// declare it, in `out`, and the `cfg`-gated ones in `gated`. A block
/// whose type the file cannot place inside the project, or that only a
/// trait impl for a standard type is, declares nothing to the index.
pub(super) fn collect_impl_methods(
    types: &Types<'_>,
    container: &str,
    items: &[Item],
    under_cfg: bool,
    out: &mut BTreeSet<String>,
    gated: &mut BTreeSet<String>,
) {
    for item in items {
        let item_gated = under_cfg || cfg_predicate(item_attrs(item)).is_some();
        match item {
            Item::Impl(node) => {
                let Some(target) = index_impl_target(types, container, node) else {
                    continue;
                };
                for member in &node.items {
                    if let ImplItem::Fn(method) = member {
                        let path = format!("{target}::{}", ident_name(&method.sig.ident));
                        if item_gated || cfg_predicate(&method.attrs).is_some() {
                            gated.insert(path.clone());
                        }
                        out.insert(path);
                    }
                }
            }
            Item::Mod(node) => {
                if let Some((_, inner)) = &node.content {
                    let nested = format!("{container}::{}", ident_name(&node.ident));
                    collect_impl_methods(types, &nested, inner, item_gated, out, gated);
                }
            }
            _ => {}
        }
    }
}

/// The type an `impl` block's methods are indexed under: its self type
/// as the file's imports place it, within the project. A trait impl for
/// a primitive or prelude type named bare is a block of its own (see
/// [`ImplBlock::target`]) and indexed nowhere; so is a blanket impl.
fn index_impl_target(types: &Types<'_>, container: &str, node: &syn::ItemImpl) -> Option<String> {
    let target = types.type_path(container, &node.self_ty)?;
    if !types.names.project.in_project(&target) {
        return None;
    }
    if node.trait_.is_some() {
        if let Type::Path(path) = node.self_ty.as_ref() {
            if path.path.segments.len() == 1
                && is_standard_type(&ident_name(&path.path.segments[0].ident))
                && types.stated_type(container, &path.path).is_none()
            {
                return None;
            }
        }
    }
    Some(target)
}
