//! Walking one parsed file into nodes and containment edges.

use std::collections::{BTreeMap, BTreeSet};

use syn::Item;

use crate::facts::Facts;
use crate::layout::Layout;

mod bindings;
mod block_uses;
mod bodies;
mod body;
mod calls;
mod cfg;
mod declaration_paths;
mod declarations;
mod exports;
mod expressions;
mod field_facts;
mod fields;
mod generated;
mod generated_mock;
mod impls;
mod item_types;
mod items;
mod labels;
mod launches;
mod locals;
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

pub use cfg::include_sites;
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
use impls::collect_impl_methods;
use item_types::{collect_implemented_types, collect_type_aliases};
use paths::Names;
pub use placement::mod_declarations;
use project::Project;
pub(crate) use scope::FileScope;
use signatures::flush_trait_impls;
use state::Walk;
use types::Types;
use uses::UseReader;

/// Walk every item in a parsed file, attributing each to `module`, and
/// return the files its `mod` declarations load (see [`mod_child`](placement::mod_child)) with the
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
    /// brings in only below the module (see `Project::through_globs`).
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

#[cfg(test)]
mod tests;
