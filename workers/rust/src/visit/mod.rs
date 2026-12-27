//! Walking one parsed file into nodes and containment edges.
//!
//! Items are walked with an explicit container stack rather than
//! `syn::visit::Visit`, because every node needs the canonical path of its
//! parent and a visitor's callbacks do not carry one.

use std::collections::{BTreeMap, BTreeSet};

use syn::spanned::Spanned;
use syn::{Item, TraitItem};

use crate::facts::{reference, Facts};
use crate::layout::Layout;
use crate::resolve::ident_name;

mod bindings;
mod block_uses;
mod body;
mod calls;
mod cfg;
mod closures;
mod declaration_paths;
mod declarations;
mod exports;
mod field_facts;
mod fields;
mod generated;
mod generated_mock;
mod impls;
mod item_types;
mod labels;
mod launches;
mod macros;
mod members;
mod optional_fields;
mod paths;
mod placement;
mod project;
mod pushes;
mod receivers;
mod router_calls;
mod routes;
mod scope;
mod scope_leaves;
mod serde_case;
mod signatures;
mod state;
mod types;
mod uses;

use calls::is_foreign_export;
pub use cfg::include_sites;
use cfg::{cfg_predicate, is_cfg_test_support, item_attrs};
pub use cfg::{
    collect_test_modules, is_test_module_path, is_test_support_module_path, ModuleGates,
};
pub(crate) use cfg::{is_cfg_test, is_test_attribute};
pub use declaration_paths::{declaration_paths, declared_renames, indexed_item_paths, trait_paths};
pub use declarations::{
    Declarations, ExportAlternatives, ExportedNames, FieldType, FunctionClosures, FunctionReturns,
    GlobImports, StructFields, TypeAliases, ANY_PACKAGE,
};
use exports::Exports;
use generated::collect_generated_mocks;
pub use generated::generated_mocks;
pub use generated_mock::{GeneratedMock, AUTOMOCK, MOCK_MACRO};
use impls::{collect_impl_methods, ImplBlock};
use item_types::{collect_implemented_types, collect_type_aliases};
use members::Members;
use paths::Names;
#[cfg(doc)]
use placement::mod_child;
pub use placement::mod_declarations;
use project::Project;
use routes::Routes;
pub(crate) use scope::FileScope;
use signatures::{flush_trait_impls, record_associated, record_generics, record_signature};
use state::Walk;
use types::Types;
use uses::UseReader;

/// Walk every item in a parsed file, attributing each to `module`, and
/// return the files its `mod` declarations load (see [`mod_child`]) with the
/// names the file brought into scope (see [`FileScope`]).
pub fn walk(
    facts: &mut Facts,
    module: &str,
    file: &syn::File,
    frameworks: &[String],
    declarations: &Declarations,
    test_modules: &ModuleGates,
    layout: &Layout,
) -> (BTreeSet<String>, FileScope) {
    // A file that IS an out-of-line test module is test code in its entirety,
    // and so is anything nested below it, so the scope opens around the whole
    // walk rather than around a single item.
    let file_is_test =
        is_test_module_path(module, test_modules) || layout.in_test_target(facts.relative());
    if file_is_test {
        facts.enter_test_scope();
    }
    let file_gate = facts.enter_cfg_scope(test_modules.gate_of_file(facts.relative(), module));
    let file_support = facts.enter_support_scope(is_test_support_module_path(module, test_modules));
    let mut names = Names::new(
        Project::new(facts.relative(), module, declarations, layout),
        declaration_paths(module, &file.items),
    );
    let placed = UseReader::read_file(facts, &mut names, &mut Exports::default(), &file.items);
    let mut walker = Walk::new(facts, Types::new(names), frameworks);
    collect_implemented_types(&mut walker.types, module, &file.items);
    walker.types.names.resolve_globs(walker.facts);
    collect_type_aliases(&mut walker.types, module, &file.items);
    walker
        .members
        .collect_struct_fields(&mut walker.types, module, &file.items);
    walker
        .members
        .collect_function_returns(&mut walker.types, module, &file.items);
    walker.walk_items(module, "module", &file.items);
    field_facts::attach(walker.facts, module, &file.items);
    walker.routes.flush(walker.facts);
    flush_trait_impls(walker.facts, module, walker.trait_impls);
    let scope = walker.types.names.take_scope();
    facts.exit_support_scope(file_support);
    facts.exit_cfg_scope(file_gate);
    if file_is_test {
        facts.exit_test_scope();
    }

    (placed, scope)
}

/// What one file tells the declaration index beyond the paths it declares:
/// the names its `use` items re-export and the field types of its
/// structs, each resolved through the file's own imports as its walk would
/// resolve them, before any other file is known. See [`ExportedNames`] and
/// [`StructFields`].
#[must_use]
pub fn index_facts(relative: &str, module: &str, items: &[Item], layout: &Layout) -> IndexFacts {
    // Nothing here is emitted: the facts and the empty index only satisfy
    // the walk's resolution, which falls back on neither for a path the
    // file roots or imports.
    let mut facts = Facts::new(relative);
    let declarations = Declarations::new();
    let mut names = Names::new(
        Project::new(relative, module, &declarations, layout),
        declaration_paths(module, items),
    );
    let mut exports = Exports::default();
    UseReader::read_file(&mut facts, &mut names, &mut exports, items);
    let mut walker = Walk::new(&mut facts, Types::new(names), &[]);
    collect_implemented_types(&mut walker.types, module, items);
    // The glob sources a field type may come through, as this file alone
    // places them; which one provides a name is asked at lookup.
    walker.types.names.resolve_globs(walker.facts);
    collect_type_aliases(&mut walker.types, module, items);
    walker
        .members
        .collect_struct_fields(&mut walker.types, module, items);
    walker
        .members
        .collect_function_returns(&mut walker.types, module, items);

    // Each module-level alias, as this file's own imports resolve the type
    // it names; an impl's associated type is only ever named from its impl.
    let aliases = std::mem::take(&mut walker.types.type_aliases);

    let mut impl_methods = BTreeSet::new();
    let mut gated_impl_methods = BTreeSet::new();
    collect_impl_methods(
        &walker.types,
        module,
        items,
        false,
        &mut impl_methods,
        &mut gated_impl_methods,
    );
    let mut generated_mocks = BTreeMap::new();
    collect_generated_mocks(
        &walker.types.names,
        module,
        items,
        false,
        &mut generated_mocks,
    );
    let mut globs = GlobImports::new();
    for (container, source) in std::mem::take(&mut walker.types.names.globs) {
        let private = walker
            .types
            .names
            .private_globs
            .contains(&(container.clone(), source.clone()));
        globs.entry(container).or_default().push((source, private));
    }

    let (traits, opaque_modules) = trait_paths(module, items);

    IndexFacts {
        traits,
        opaque_modules,
        impl_methods,
        gated_impl_methods,
        private_exports: exports.only_private(),
        value_exports: std::mem::take(&mut walker.types.names.value_exports),
        export_alternatives: exports.take_alternatives(),
        exports: exports.bound,
        fields: std::mem::take(&mut walker.members.fields),
        returns: std::mem::take(&mut walker.members.returns),
        closures: std::mem::take(&mut walker.members.closures),
        aliases,
        globs,
        generated_mocks,
    }
}

/// What [`index_facts`] reads from one file for the declaration index.
#[derive(Clone, Debug, Default)]
pub struct IndexFacts {
    /// The path of every trait the file declares, see [`trait_paths`].
    pub traits: BTreeSet<String>,
    /// The modules of the file where a macro stands where an item may, see
    /// [`trait_paths`].
    pub opaque_modules: BTreeSet<String>,
    /// The path of every method the file's `impl` blocks declare, under the
    /// type the file's own imports resolve the block's to (`impl
    /// BrokerState` beside `use super::BrokerState;` declares its methods on
    /// the parent's type, not on one of the file's module).
    pub impl_methods: BTreeSet<String>,
    /// The ones a `cfg` gates, its own, its block's, or an enclosing inline
    /// module's.
    pub gated_impl_methods: BTreeSet<String>,
    /// See [`ExportedNames`].
    pub exports: ExportedNames,
    /// The names of `exports` only a private `use` binds, which a glob
    /// brings in only below the module (see `Walk::through_globs`).
    pub private_exports: BTreeSet<String>,
    /// The names of `exports` that name a value beside a module of the same
    /// name, re-exported as that path alone.
    pub value_exports: BTreeSet<String>,
    /// See [`StructFields`].
    pub fields: StructFields,
    /// See [`FunctionReturns`].
    pub returns: FunctionReturns,
    /// See [`FunctionClosures`].
    pub closures: FunctionClosures,
    /// See [`TypeAliases`].
    pub aliases: TypeAliases,
    /// See [`ExportAlternatives`].
    pub export_alternatives: ExportAlternatives,
    /// See [`GlobImports`].
    pub globs: GlobImports,
    /// The mocks the file generates, see [`GeneratedMock`].
    pub generated_mocks: BTreeMap<String, GeneratedMock>,
}

/// What a trait's or an `impl` block's functions are members of.
struct Owner<'n> {
    /// The canonical path they are declared below.
    path: &'n str,
    /// The node kind of that path.
    kind: &'static str,
    /// The segment a trait impl's methods are declared under below their
    /// type, `<impl Driver>` for `impl Driver for Session`: a trait's method
    /// is another item than an inherent method of the same name, and two
    /// traits' methods of one name are two items.
    segment: Option<&'n str>,
    /// An `impl` block's self type as written, whose type arguments a field
    /// declared as one of the type's parameters takes.
    self_type: Option<&'n syn::Type>,
}

/// One function of a trait or an `impl` block.
struct Member<'n> {
    /// Its attributes.
    attrs: &'n [syn::Attribute],
    /// Its signature.
    signature: &'n syn::Signature,
    /// An inherent method's visibility, `None` for a trait's item or a trait
    /// impl's.
    visibility: Option<&'n syn::Visibility>,
    /// Its body, when it has one.
    block: Option<&'n syn::Block>,
    /// Where it is, for evidence.
    span: proc_macro2::Span,
}

impl<'a> Walk<'a> {
    /// A walk of a file whose `use` items are read, with nothing of its
    /// items collected yet.
    fn new(facts: &'a mut Facts, types: Types<'a>, frameworks: &'a [String]) -> Self {
        Walk {
            facts,
            types,
            members: Members::default(),
            routes: Routes::new(frameworks),
            trait_impls: Vec::new(),
        }
    }
}

impl Walk<'_> {
    /// Walk one item list whose declarations belong to `container`.
    ///
    /// `container_kind` is the node kind of `container` itself (`module`, `class`,
    /// or `interface`), needed to build the `contains` edge's source reference —
    /// an edge endpoint carries a node kind that isn't always the edge's own kind.
    ///
    /// An item compiled only under `test` (`#[cfg(test)] fn helper()`) is
    /// test code with everything it declares; a module opens that scope in
    /// [`Walk::walk_mod`], so it is not opened twice here.
    fn walk_items(&mut self, container: &str, container_kind: &str, items: &[Item]) {
        for item in items {
            let is_test = !matches!(item, Item::Mod(_)) && is_cfg_test(item_attrs(item));
            if is_test {
                self.facts.enter_test_scope();
            }
            let gated = self.facts.enter_cfg_scope(cfg_predicate(item_attrs(item)));
            let support = self
                .facts
                .enter_support_scope(is_cfg_test_support(item_attrs(item)));
            self.walk_item(container, container_kind, item);
            self.facts.exit_support_scope(support);
            self.facts.exit_cfg_scope(gated);
            if is_test {
                self.facts.exit_test_scope();
            }
        }
    }

    /// Walk one item, emitting its node and recursing into anything it holds.
    fn walk_item(&mut self, container: &str, container_kind: &str, item: &Item) {
        match item {
            Item::Struct(node) => {
                let canonical = self.declare(
                    container,
                    container_kind,
                    &ident_name(&node.ident),
                    "class",
                    item.span(),
                );
                record_generics(self.facts, &canonical, &node.generics);
                self.walk_type_declaration(
                    &reference("class", &canonical),
                    container,
                    &node.attrs,
                    &[&node.fields],
                    &[],
                );
            }
            Item::Enum(node) => {
                let canonical = self.declare(
                    container,
                    container_kind,
                    &ident_name(&node.ident),
                    "class",
                    item.span(),
                );
                record_generics(self.facts, &canonical, &node.generics);
                // An enum carries `cases` only when it derives Deserialize: mark it either way.
                self.facts
                    .node_attribute(&canonical, "rust_item", "enum".into());
                let fields: Vec<&syn::Fields> = node.variants.iter().map(|v| &v.fields).collect();
                let variant_attrs: Vec<&[syn::Attribute]> =
                    node.variants.iter().map(|v| v.attrs.as_slice()).collect();
                self.walk_type_declaration(
                    &reference("class", &canonical),
                    container,
                    &node.attrs,
                    &fields,
                    &variant_attrs,
                );
            }
            Item::Const(node) if container_kind == "module" => {
                self.walk_module_value(container, &node.ty, &node.expr);
            }
            Item::Static(node) if container_kind == "module" => {
                self.walk_module_value(container, &node.ty, &node.expr);
            }
            Item::Union(node) => {
                let canonical = self.declare(
                    container,
                    container_kind,
                    &ident_name(&node.ident),
                    "class",
                    item.span(),
                );
                self.facts
                    .node_attribute(&canonical, "rust_item", "union".into());
            }
            Item::Fn(node) => self.walk_fn(container, container_kind, node, item.span()),
            Item::Trait(node) => self.walk_trait(container, container_kind, node, item.span()),
            Item::Impl(node) => ImplBlock {
                container,
                container_kind,
                node,
                span: item.span(),
            }
            .walk(self),
            Item::Mod(node) => self.walk_mod(container, container_kind, node, item.span()),
            Item::Macro(node) if node.mac.path.is_ident("macro_rules") => {
                self.walk_macro_rules(container, container_kind, &node.mac.tokens);
            }
            Item::Macro(node) if container_kind == "module" => {
                // What the invocation expands to (`impl Shape for Options`)
                // is not seen, and may be all that makes the module used.
                self.facts
                    .node_attribute(container, "item_macros", true.into());
                self.walk_module_macro(container, &node.mac);
            }
            _ => {}
        }
    }

    /// Walk a free function: its node, its markers as a test, an entry point
    /// or a foreign export, its attribute routes, and its body.
    fn walk_fn(
        &mut self,
        container: &str,
        container_kind: &str,
        node: &syn::ItemFn,
        span: proc_macro2::Span,
    ) {
        let name = ident_name(&node.sig.ident);
        // A harness-invoked test has no caller in the graph, the same
        // way a cfg(test) module has none.
        let is_test = is_test_attribute(&node.attrs);
        if is_test {
            self.facts.enter_test_scope();
        }
        let canonical = self.declare(container, container_kind, &name, "function", span);
        record_signature(self.facts, &canonical, &node.sig, Some(&node.vis));
        // A crate-root `fn main` is what the runtime invokes — nothing
        // calls or imports it, so without the executable mark the
        // whole entry point reads as dead code.
        if container == self.types.names.project.module && name == "main" {
            self.facts.mark_executable();
            // Only this one is what a Cargo example, test or bench runs: a
            // `main` in an inline `mod` is an ordinary function.
            self.facts
                .node_attribute(&canonical, "root_main", serde_json::Value::Bool(true));
        }
        // Exported to a foreign caller: the host embedding the library
        // calls it by its symbol, and nothing in Rust ever does.
        if is_foreign_export(node) {
            self.facts
                .node_attribute(&canonical, "runtime_invoked", serde_json::Value::Bool(true));
        }
        self.routes
            .read_attributes(self.facts, &canonical, &node.attrs);
        let outer = self.types.enter_type_params(&node.sig.generics);
        // The declared return type, which a call on the result resolves
        // through in the core (`method_of_return`), as a method's does.
        if let syn::ReturnType::Type(_, returned) = &node.sig.output {
            if let Some(returned) = self
                .types
                .receiver_type(container, returned)
                .and_then(|returned| types::class_of(&returned).map(str::to_owned))
            {
                self.facts.speculative_edge(
                    "returns",
                    &reference("function", &canonical),
                    &reference("class", &returned),
                    node.sig.output.span(),
                );
            }
        }
        self.walk_body(
            &reference("function", &canonical),
            container,
            None,
            &node.sig,
            &node.block,
        );
        self.types.type_params = outer;
        if is_test {
            self.facts.exit_test_scope();
        }
    }

    /// Walk a trait: its node, the supertraits it extends, and each method it
    /// declares, with the default body when it has one.
    fn walk_trait(
        &mut self,
        container: &str,
        container_kind: &str,
        node: &syn::ItemTrait,
        span: proc_macro2::Span,
    ) {
        let canonical = self.declare(
            container,
            container_kind,
            &ident_name(&node.ident),
            "interface",
            span,
        );
        record_generics(self.facts, &canonical, &node.generics);
        record_associated(self.facts, &canonical, &node.items);
        // A supertrait bound (`trait Named: Display`) names a trait the
        // declared trait extends. Only a plain trait bound is handled;
        // a lifetime bound (`trait Named: 'static`) names no node.
        for supertrait in &node.supertraits {
            if let syn::TypeParamBound::Trait(bound) = supertrait {
                if let Some(target) = self.types.names.path_target(container, &bound.path) {
                    self.facts.edge(
                        "extends",
                        &reference("interface", &canonical),
                        &reference("interface", &target),
                        "probable",
                        span,
                    );
                }
            }
        }
        let outer = self.types.enter_type_params(&node.generics);
        let owner = Owner {
            path: &canonical,
            kind: "interface",
            segment: None,
            self_type: None,
        };
        for member in &node.items {
            if let TraitItem::Fn(method) = member {
                // A trait method with no default body has no block to
                // walk: `default` is `None` for a signature-only member.
                self.walk_member_fn(
                    container,
                    &owner,
                    &Member {
                        attrs: &method.attrs,
                        signature: &method.sig,
                        visibility: None,
                        block: method.default.as_ref(),
                        span: member.span(),
                    },
                    |_, _| {},
                );
            }
        }
        self.types.type_params = outer;
    }

    /// Walk one `mod` item.
    ///
    /// `mod foo { .. }` (inline content) declares the module here: it gets a node
    /// plus the `contains` edge from `container`, and its items are walked under
    /// it. `mod foo;` (no content) is only a *reference* to a module declared in
    /// another file — the file itself emits that module's node from its own
    /// `crate::visit::walk` call, so declaring a second node here would duplicate
    /// it under a different evidence path and trip
    /// `reconciler.duplicate_symbol_evidence` on virtually every multi-file crate.
    /// Only the `contains` edge is emitted for that case, and nothing is walked;
    /// its target is the module the loaded file is placed in (see [`mod_child`]).
    fn walk_mod(
        &mut self,
        container: &str,
        container_kind: &str,
        node: &syn::ItemMod,
        span: proc_macro2::Span,
    ) {
        let (canonical, _) = self.types.names.project.child(container, node);
        // The whole subtree compiles only under cfg(test), so the mark covers
        // the module node and every item it holds, helpers included.
        let is_test = is_cfg_test(&node.attrs);
        if is_test {
            self.facts.enter_test_scope();
        }
        if let Some((_, items)) = &node.content {
            self.facts
                .node("module", &canonical, &ident_name(&node.ident), span, span);
            self.walk_items(&canonical, "module", items);
        }
        if is_test {
            self.facts.exit_test_scope();
        }
        self.facts.edge(
            "contains",
            &reference(container_kind, container),
            &reference("module", &canonical),
            "certain",
            span,
        );
    }

    /// Declare one trait or impl method under `owner` and walk its body, when
    /// it has one. A member compiled only for tests is test code, as a free
    /// function is (see `Walk::walk_items`), so the whole member sits in a
    /// test scope. `annotate` adds the facts only one kind of member carries,
    /// given the method's canonical path, between declaring it and walking
    /// its body.
    fn walk_member_fn(
        &mut self,
        container: &str,
        owner: &Owner<'_>,
        member: &Member<'_>,
        annotate: impl FnOnce(&mut Self, &str),
    ) {
        let is_test = is_cfg_test(member.attrs);
        self.facts.enter_test_scope_if(is_test);
        let gated = self.facts.enter_cfg_scope(cfg_predicate(member.attrs));
        let support = self
            .facts
            .enter_support_scope(is_cfg_test_support(member.attrs));
        let name = ident_name(&member.signature.ident);
        let method_canonical = match owner.segment {
            // A trait impl's method, called as `Type::method` or through a
            // value of the type: that path still reaches it when no
            // inherent method of the name exists.
            Some(segment) => {
                self.facts
                    .alias(&reference("method", &format!("{}::{name}", owner.path)));
                self.declare_as(
                    owner.path,
                    owner.kind,
                    &format!("{segment}::{name}"),
                    &name,
                    "method",
                    member.span,
                )
            }
            None => self.declare(owner.path, owner.kind, &name, "method", member.span),
        };
        record_signature(
            self.facts,
            &method_canonical,
            member.signature,
            member.visibility,
        );
        let outer = self.types.enter_type_params(&member.signature.generics);
        annotate(self, &method_canonical);
        if let Some(block) = member.block {
            self.walk_body(
                &reference("method", &method_canonical),
                container,
                owner.self_type,
                member.signature,
                block,
            );
        }
        self.types.type_params = outer;
        self.facts.exit_support_scope(support);
        self.facts.exit_cfg_scope(gated);
        self.facts.exit_test_scope_if(is_test);
    }

    /// Emit one node plus the `contains` edge from its container, returning its
    /// bare (unprefixed) canonical path.
    ///
    /// A method separates from its container with `::` like every other Rust path,
    /// so the canonical name a reader sees is the one they would type. The
    /// returned path is what a caller passes back in as the next `container`, so
    /// it stays unprefixed — only `Facts::node` and the edge endpoints built here
    /// carry the `rust:<kind>:` reference prefix the core requires.
    fn declare(
        &mut self,
        container: &str,
        container_kind: &str,
        name: &str,
        kind: &str,
        span: proc_macro2::Span,
    ) -> String {
        self.declare_as(container, container_kind, name, name, kind, span)
    }

    /// [`Walk::declare`] for a node whose path below its container is not
    /// its display name: `<impl Driver>::receive` is shown as `receive`.
    fn declare_as(
        &mut self,
        container: &str,
        container_kind: &str,
        below: &str,
        display: &str,
        kind: &str,
        span: proc_macro2::Span,
    ) -> String {
        let canonical = format!("{container}::{below}");
        self.facts.node(kind, &canonical, display, span, span);
        self.facts.edge(
            "contains",
            &reference(container_kind, container),
            &reference(kind, &canonical),
            "certain",
            span,
        );

        canonical
    }
}

#[cfg(test)]
mod tests;
