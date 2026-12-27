//! The crate-wide declaration index every walk resolves names against.
//!
//! Each file contributes the paths it declares and the `mod` declarations
//! that place a module somewhere other than its declared path; a walk then
//! asks the index whether a name it could not resolve locally is declared
//! exactly once in the project.

use std::cell::RefCell;
use std::collections::{BTreeMap, BTreeSet};

use super::declaration_paths::merge_rename;
use super::generated_mock::GeneratedMock;

mod closures;
mod traits;

/// The types a function's closure parameters are called with, by the
/// parameter's position among its inputs (`self` first, for a method): the
/// inputs of the `Fn`, `FnMut` or `FnOnce` bound its declaration states
/// (`impl FnOnce(&mut Self, &str)`, `F: Fn(&Item)`, `&dyn Fn(&Item)`), as
/// `super::types::Types::receiver_type` states each, None for one it cannot.
pub type ClosureInputs = BTreeMap<usize, Vec<Option<String>>>;

/// The [`ClosureInputs`] of each function and method of one file, by
/// canonical path, resolved through the file's own imports: empty for one
/// that states none, which another file's declaration of the path with some
/// disagrees with; `None` for a path the file declares twice with different
/// ones.
pub type FunctionClosures = BTreeMap<String, Option<ClosureInputs>>;

/// Canonical name of every top-level and inline-module declaration of the
/// project's Rust files, mapped to how many files declared it. The crate-wide
/// view that lets an `impl` block attach to a type declared in another file
/// and a child-module call resolve to its real target. A count above one means
/// the name is ambiguous across the project and must not be trusted.
///
/// Every name looked up is remembered, found or not, until
/// [`Declarations::take_lookups`] hands the set over: a walk's answer depends
/// on each name it asked about, so the files that could declare those names
/// are the ones its facts were read from.
#[derive(Debug, Default)]
pub struct Declarations {
    /// Canonical name to the number of files declaring it.
    counts: BTreeMap<String, usize>,
    /// The names every file declaring them so far declares under a `cfg`
    /// other than `test`: `cfg` alternatives, of which one build compiles
    /// one, so they count as one declaration.
    gated_only: BTreeSet<String>,
    /// Every name asked about since the last [`Declarations::take_lookups`].
    lookups: RefCell<BTreeSet<String>>,
    /// Every file an answer depended on since the last
    /// [`Declarations::take_file_reads`], by its path rather than a module.
    file_reads: RefCell<BTreeSet<String>>,
    /// Each `(file, macro)` whose frozen answer has put its reads in
    /// `lookups` and `file_reads` since either was last taken: asked
    /// again, it would only insert them again (see
    /// [`Declarations::may_shadow_macro`]).
    macro_reads_recorded: RefCell<BTreeSet<(String, String)>>,
    /// Each `mod name;` whose module is not the path it is declared at
    /// (`#[path]`, a binary root's children), by that declared path; `None`
    /// when two declarations send one path to two modules. See
    /// [`declared_renames`](super::declared_renames).
    renames: BTreeMap<String, Option<String>>,
    /// Each name a `use` makes a path of its module, mapped to the
    /// path it imports; `None` when two files map one name apart. See
    /// [`ExportedNames`].
    exports: BTreeMap<String, Option<String>>,
    /// The field types of every struct, by struct then field; `None` for a
    /// struct two files declare, whose fields cannot be told apart. See
    /// [`StructFields`].
    fields: BTreeMap<String, Option<BTreeMap<String, FieldType>>>,
    /// The type every module-level alias names; `None` for a path two files
    /// alias apart. See [`TypeAliases`].
    aliases: BTreeMap<String, Option<String>>,
    /// The type every function and method returns; `None` for a path two
    /// files declare apart. See [`FunctionReturns`].
    returns: BTreeMap<String, Option<String>>,
    /// The closure parameters of every function and method that takes one;
    /// `None` for a path two files declare apart. See [`FunctionClosures`].
    closures: FunctionClosures,
    /// The `cfg` alternatives of each name `use` items re-export
    /// apart, every one gated; see [`ExportAlternatives`].
    export_alternatives: BTreeMap<String, Option<Vec<String>>>,
    /// The modules each module's glob imports import from, see
    /// [`GlobImports`].
    globs: BTreeMap<String, Vec<(String, bool)>>,
    /// The names of `exports` only a private `use` binds.
    private_exports: BTreeSet<String>,
    /// The names of `exports` a `mod` of the same name shares, see
    /// [`Declarations::add_value_exports`].
    value_exports: BTreeSet<String>,
    /// What may shadow a standard macro in each package, by its key (see
    /// [`Declarations::add_macro_shadows`]); see
    /// [`Declarations::may_shadow_macro`].
    macro_shadows: BTreeMap<String, MacroShadows>,
    /// The package key of every file added to `macro_shadows`.
    macro_keys: BTreeMap<String, String>,
    /// Every mock a generator makes, by its canonical path; `None` for a
    /// path two files generate apart. Apart from `counts`: a generated
    /// name is no declaration (see [`Declarations::generated_mock`]).
    generated: BTreeMap<String, Option<GeneratedMock>>,
    /// The project's traits, see [`traits`].
    traits: traits::TraitIndex,
}

/// The package key of a file no package can be shown to own: what it
/// brings in may reach any package, and any package's may reach it.
pub const ANY_PACKAGE: &str = "*";

/// What the files of one package bring in that may shadow a standard macro.
#[derive(Debug, Default)]
struct MacroShadows {
    /// The module of every file of the package, and every module a `mod`
    /// declaration of one names, whether or not its file exists.
    modules: BTreeSet<String>,
    /// Every file of the package, wherever it sits: one a `#[path]` places
    /// outside the module tree is in no module's files.
    files: BTreeSet<String>,
    /// Every `macro_rules!` name, and every leaf or rename of a `use`, any
    /// file of the package defines or binds.
    names: BTreeSet<String>,
    /// Whether some file opens the package to another crate's macros by any
    /// name (`#[macro_use] extern crate`, `extern crate … as core`).
    opens_all: bool,
}

/// The modules each module of one file imports every name of with a glob
/// (`pub use types::*;`, `use super::*;`), by the importing module, in the
/// order written, as the file's own imports place them. A path through the
/// importing module (`crate::v2::Profile`, `super::digest`) names what a
/// source provides when the module itself does not. Each source says whether
/// a private `use` imports it, which only the module and those below it see.
pub type GlobImports = BTreeMap<String, Vec<(String, bool)>>;

/// The names one file's `use` items re-export apart under `cfg`
/// alternatives (`#[cfg(unix)] pub use unix::open;` beside a Windows one),
/// each with every path it may name: [`ExportedNames`] binds such a name to
/// nothing, since no one path is certain, while code written through it
/// reaches whichever compiles.
pub type ExportAlternatives = BTreeMap<String, Vec<String>>;

/// The names one file's `use` items (`pub use cfg::collect;`,
/// `pub(crate) use self::a as b;`, and a private `use unix as platform;`,
/// which the module's descendants can name as `super::platform`) add to the
/// module they are written in, by that path, mapped to the path each
/// imports, as the file's own imports resolve it. A glob re-export names
/// nothing and is not here.
///
/// `None` marks a name two `use` items of the file bind to different paths:
/// which one is meant is unknown, unless every one is a `cfg` alternative
/// (see [`ExportAlternatives`]).
pub type ExportedNames = BTreeMap<String, Option<String>>;

/// The declared type of each named field of one file's structs, by the
/// struct's canonical path then field name, resolved through the file's own
/// imports: what a method call through `self.field` in another file's
/// `impl` block resolves through.
pub type StructFields = BTreeMap<String, BTreeMap<String, FieldType>>;

/// The type each module-level `type` alias of one file names, by the alias's
/// canonical path, resolved through the file's own imports: what a receiver
/// another file types by the alias holds. An alias whose type the file
/// cannot resolve is not here.
pub type TypeAliases = BTreeMap<String, String>;

/// The type each function and method of one file returns, by its canonical
/// path, as `super::types::Types::receiver_type` states it through the file's own imports:
/// what a binding of a call's result holds in another file
/// (`let store = report::open_existing(root)?;`). A function whose return
/// type the file cannot resolve is not here; a path the file declares twice
/// with different return types (an inherent method and a trait's of one
/// name, or two `#[cfg]` variants) returns `None`, no one type.
pub type FunctionReturns = BTreeMap<String, Option<String>>;

/// The declared type of one struct field, as far as its own file can tell.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum FieldType {
    /// The path the file's own imports, declarations or rooted paths
    /// resolve the type to, marked when a smart pointer holds it (see
    /// `super::types::Types::receiver_type`).
    Resolved(String),
    /// A type named by one bare segment that the file neither declares nor
    /// imports by name, so only its glob imports can bring it in. Which
    /// glob source provides it is known only once every file is indexed, so
    /// the name is resolved through `sources`, the modules the globs of the
    /// struct's module import from, when the field is looked up.
    Globbed {
        /// The name as written.
        name: String,
        /// The marks of the smart pointers and collections holding the
        /// type, as `super::types::Types::receiver_type` writes them.
        marks: String,
        /// The modules the globs import from, in the order written.
        sources: Vec<String>,
    },
    /// One of the struct's own type parameters, by its position among
    /// them, seen through `&` (`environment: &'a mut E` of
    /// `Context<'a, E, F>` is position 0): a receiver of the struct holds
    /// what its type argument there is.
    Param(usize),
}

impl Declarations {
    /// An empty index.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// How many files declare `name`, remembering that it was asked about.
    pub fn get(&self, name: &str) -> Option<&usize> {
        self.lookups.borrow_mut().insert(name.to_owned());
        self.counts.get(name)
    }

    /// Add what the file `relative` may shadow a standard macro with to the
    /// package `key` (the owning manifest's directory, or [`ANY_PACKAGE`]):
    /// `modules`, its own module and those its `mod` declarations name, the
    /// `macro_rules!` names it defines and the names its `use` items bind
    /// (`names`), and whether it opens the package to another crate's
    /// macros by any name (`opens_all`).
    pub fn add_macro_shadows(
        &mut self,
        relative: &str,
        key: &str,
        modules: &BTreeSet<String>,
        names: &BTreeSet<String>,
        opens_all: bool,
    ) {
        self.macro_keys.insert(relative.to_owned(), key.to_owned());
        let shadows = self.macro_shadows.entry(key.to_owned()).or_default();
        shadows.files.insert(relative.to_owned());
        shadows.modules.extend(modules.iter().cloned());
        shadows.names.extend(names.iter().cloned());
        shadows.opens_all |= opens_all;
    }

    /// Whether the macro `name`, written bare in the file `relative`, may be
    /// other than the standard one: some file of its package, or one no
    /// package owns, defines a `macro_rules!` of that name, binds it with a
    /// `use`, or opens the package to another crate's macros. A file no
    /// package owns asks every package.
    ///
    /// Any of those files may start to, so when the answer is no, the
    /// module of every one is remembered as a lookup, and its files are
    /// read, and so is every one of those files by its own path (see
    /// [`Declarations::take_file_reads`]), since a `#[path]` may place it
    /// where no module's files are. A yes is not: when it goes stale, the
    /// name only stays unknown.
    pub fn may_shadow_macro(&self, relative: &str, name: &str) -> bool {
        let key = self
            .macro_keys
            .get(relative)
            .map_or(ANY_PACKAGE, String::as_str);
        let asked: Vec<&MacroShadows> = self
            .macro_shadows
            .iter()
            .filter(|(other, _)| key == ANY_PACKAGE || *other == key || *other == ANY_PACKAGE)
            .map(|(_, shadows)| shadows)
            .collect();
        let shadowed = asked
            .iter()
            .any(|shadows| shadows.opens_all || shadows.names.contains(name));
        // A file asks of one macro name once per call of it; its reads are
        // the same each time, and a package's are every module and file of
        // it, so they are recorded once until they are taken.
        if !shadowed
            && self
                .macro_reads_recorded
                .borrow_mut()
                .insert((relative.to_owned(), name.to_owned()))
        {
            let mut lookups = self.lookups.borrow_mut();
            for module in asked.iter().flat_map(|shadows| &shadows.modules) {
                lookups.insert(format!("{module}::{name}!"));
            }
            let mut files = self.file_reads.borrow_mut();
            files.extend(
                asked
                    .iter()
                    .flat_map(|shadows| shadows.files.iter().cloned()),
            );
        }
        shadowed
    }

    /// Every file an answer depended on since the last call, by its path,
    /// leaving the set empty: the files [`Declarations::take_lookups`]
    /// cannot name through a module.
    pub fn take_file_reads(&self) -> BTreeSet<String> {
        self.macro_reads_recorded.borrow_mut().clear();
        std::mem::take(&mut *self.file_reads.borrow_mut())
    }

    /// Record one file's generated mocks (see [`GeneratedMock`]); a path
    /// two files generate apart is no one mock.
    pub fn add_generated_mocks(&mut self, mocks: &BTreeMap<String, GeneratedMock>) {
        for (path, mock) in mocks {
            let merged = match self.generated.get(path) {
                Some(known) if known.as_ref() != Some(mock) => None,
                _ => Some(mock.clone()),
            };
            self.generated.insert(path.clone(), merged);
        }
    }

    /// The mock a generator makes at `path`, remembering that `path` was
    /// asked about: the generating file sits in a module above it, so an
    /// edit there (removing `#[automock]`) reaches the asking file.
    pub fn generated_mock(&self, path: &str) -> Option<&GeneratedMock> {
        self.lookups.borrow_mut().insert(path.to_owned());
        self.generated.get(path)?.as_ref()
    }

    /// Whether some file declares `name`, without remembering the question.
    ///
    /// Only for a reader of the walk's own edges (`crate::test_facts`): the
    /// walk asked about each target it emitted, so the files that could
    /// declare it are already among the file's reads, and asking again here
    /// must not change them.
    #[must_use]
    pub fn declares_quietly(&self, name: &str) -> bool {
        self.counts.contains_key(name)
    }

    /// Count one file's declarations, of which the ones in `gated` (see
    /// [`indexed_item_paths`](super::indexed_item_paths)), or all of them when the file itself is
    /// (`file_gated`), compile only under a `cfg`. A name every declaring
    /// file gates is one declaration in several `cfg` alternatives, and
    /// counts once.
    pub fn add_gated_file(
        &mut self,
        paths: &BTreeSet<String>,
        gated: &BTreeSet<String>,
        file_gated: bool,
    ) {
        for path in paths {
            let is_gated = file_gated || gated.contains(path);
            match self.counts.get_mut(path) {
                None => {
                    self.counts.insert(path.clone(), 1);
                    if is_gated {
                        self.gated_only.insert(path.clone());
                    }
                }
                Some(_) if is_gated && self.gated_only.contains(path) => {}
                Some(count) => {
                    *count += 1;
                    self.gated_only.remove(path);
                }
            }
        }
    }

    /// Record one file's renamed `mod` declarations, as [`declared_renames`](super::declared_renames)
    /// returned them; a path two declarations send apart resolves to nothing.
    pub fn add_renames(&mut self, renames: &BTreeMap<String, Option<String>>) {
        for (declared, placed) in renames {
            merge_rename(&mut self.renames, declared, placed.clone());
        }
    }

    /// Record one file's re-exported names, as
    /// [`index_facts`](super::index_facts) returned them; a name two files
    /// map apart resolves to nothing.
    pub fn add_exports(&mut self, exports: &ExportedNames) {
        for (name, target) in exports {
            merge_rename(&mut self.exports, name, target.clone());
        }
    }

    /// Record one file's struct field types, as
    /// [`index_facts`](super::index_facts) returned them. A struct another
    /// file declares too keeps no fields: which declaration a receiver holds
    /// is unknown.
    pub fn add_fields(&mut self, fields: &StructFields) {
        for (owner, types) in fields {
            match self.fields.get(owner) {
                Some(_) => {
                    self.fields.insert(owner.clone(), None);
                }
                None => {
                    self.fields.insert(owner.clone(), Some(types.clone()));
                }
            }
        }
    }

    /// `path` with its longest prefix that a `use` re-exports
    /// rewritten onto the path that `use` imports, once: `crate::visit::go`
    /// under `pub use cfg::go;` in `crate::visit` is `crate::visit::cfg::go`.
    /// `None` when no prefix is re-exported, or when the one that is maps
    /// apart. The path is remembered as a lookup: the re-exporting file sits
    /// in a module above it.
    ///
    /// A re-export whose target lies below the re-exported name itself
    /// (`pub use parse::parse;` beside `mod parse;`) binds that name only
    /// in the namespace of the item it imports, a function here, so a
    /// longer path through it (`crate::x::parse::helper`) goes through the
    /// module and is not rewritten. Rewriting it would also match again on
    /// the result, growing the path on every hop.
    pub fn exported(&self, path: &str) -> Option<String> {
        self.lookups.borrow_mut().insert(path.to_owned());
        let (prefix, target) = std::iter::successors(Some(path), |prefix| {
            prefix.rsplit_once("::").map(|(head, _)| head)
        })
        .find_map(|prefix| {
            let target = self.exports.get(prefix)?;
            // A value beside a module of its name (`use proto::catalog;` and
            // `mod catalog;`) is re-exported as that path alone: a longer
            // one goes through the module.
            if prefix.len() < path.len() && self.value_exports.contains(prefix) {
                return None;
            }
            let through_module = prefix.len() < path.len()
                && target
                    .as_deref()
                    .is_some_and(|target| target.starts_with(&format!("{prefix}::")));
            (!through_module).then_some((prefix, target))
        })?;

        target
            .as_ref()
            .map(|target| format!("{target}{}", &path[prefix.len()..]))
    }

    /// Record the names of one file's `use` bindings that only a private
    /// `use` makes, visible in their module and below it alone.
    pub fn add_private_exports(&mut self, names: &BTreeSet<String>) {
        self.private_exports.extend(names.iter().cloned());
    }

    /// Whether only a private `use` binds `name`, see
    /// [`Declarations::add_private_exports`].
    #[must_use]
    pub fn is_private_export(&self, name: &str) -> bool {
        self.private_exports.contains(name)
    }

    /// Record the names a file's `use` items bind beside a `mod` of that
    /// name: only a function or a constant can share a module's name, so
    /// each re-exports its exact path and is no prefix of others.
    pub fn add_value_exports(&mut self, names: &BTreeSet<String>) {
        self.value_exports.extend(names.iter().cloned());
    }

    /// Record one file's glob imports, see [`GlobImports`].
    pub fn add_globs(&mut self, globs: &GlobImports) {
        for (module, sources) in globs {
            let known = self.globs.entry(module.clone()).or_default();
            for source in sources {
                if !known.contains(source) {
                    known.push(source.clone());
                }
            }
        }
    }

    /// The modules `module`'s glob imports import from, see
    /// [`GlobImports`]. Remembered as a lookup of `module`'s own path below
    /// it is the caller's: the importing file sits in `module`.
    #[must_use]
    pub fn globs_of(&self, module: &str) -> &[(String, bool)] {
        self.globs.get(module).map_or(&[], Vec::as_slice)
    }

    /// Record one file's re-export alternatives, see [`ExportAlternatives`];
    /// a name two files re-export apart has none.
    pub fn add_export_alternatives(&mut self, alternatives: &ExportAlternatives) {
        for (name, paths) in alternatives {
            let merged = match self.export_alternatives.get(name) {
                Some(known) if known.as_ref() != Some(paths) => None,
                _ => Some(paths.clone()),
            };
            self.export_alternatives.insert(name.clone(), merged);
        }
    }

    /// `path` rewritten through the `cfg` alternatives its longest prefix is
    /// re-exported as (see [`ExportAlternatives`]), one path per
    /// alternative; none when no prefix is. Remembered as a lookup, like
    /// [`Declarations::exported`].
    pub fn exported_alternatives(&self, path: &str) -> Vec<String> {
        self.lookups.borrow_mut().insert(path.to_owned());
        std::iter::successors(Some(path), |prefix| {
            prefix.rsplit_once("::").map(|(head, _)| head)
        })
        .find_map(|prefix| {
            // A value beside a module of its name: see `Declarations::exported`.
            if prefix.len() < path.len() && self.value_exports.contains(prefix) {
                return None;
            }
            let alternatives = self.export_alternatives.get(prefix)?.as_ref()?;
            Some(
                alternatives
                    .iter()
                    .map(|target| format!("{target}{}", &path[prefix.len()..]))
                    .collect(),
            )
        })
        .unwrap_or_default()
    }

    /// What a `use` binds the path `name` to, exactly: `Some(None)`
    /// when two of them bind it apart, `None` when none binds it. Remembered
    /// as a lookup, like [`Declarations::exported`].
    #[allow(clippy::option_option)]
    pub fn export_of(&self, name: &str) -> Option<Option<String>> {
        self.lookups.borrow_mut().insert(name.to_owned());
        self.exports.get(name).cloned()
    }

    /// Record one file's type aliases, as [`index_facts`](super::index_facts)
    /// returned them. A path another file aliases too names no one type.
    pub fn add_aliases(&mut self, aliases: &TypeAliases) {
        for (alias, target) in aliases {
            let known = self.aliases.get(alias).cloned();
            self.aliases.insert(
                alias.clone(),
                match known {
                    Some(earlier) if earlier.as_deref() != Some(target.as_str()) => None,
                    _ => Some(target.clone()),
                },
            );
        }
    }

    /// Record one file's function return types, as
    /// [`index_facts`](super::index_facts) returned them. A path another
    /// file declares a different return type at returns no one type.
    pub fn add_returns(&mut self, returns: &FunctionReturns) {
        for (function, returned) in returns {
            let known = self.returns.get(function).cloned();
            self.returns.insert(
                function.clone(),
                match known {
                    Some(earlier) if earlier != *returned => None,
                    _ => returned.clone(),
                },
            );
        }
    }

    /// The type the function at `path` returns, as its own file resolved
    /// it, remembering that `path` was asked about.
    pub fn return_of(&self, path: &str) -> Option<String> {
        self.lookups.borrow_mut().insert(path.to_owned());
        self.returns.get(path)?.clone()
    }

    /// The type the alias at `path` names, as its own file resolved it,
    /// remembering that `path` was asked about.
    pub fn alias_of(&self, path: &str) -> Option<String> {
        self.lookups.borrow_mut().insert(path.to_owned());
        self.aliases.get(path)?.clone()
    }

    /// The declared type of `owner`'s field `field`, as the struct's own
    /// file resolved it, remembering that `owner` was asked about: the file
    /// declaring it sits in a module above it.
    pub fn field_type(&self, owner: &str, field: &str) -> Option<FieldType> {
        self.lookups.borrow_mut().insert(owner.to_owned());
        self.fields.get(owner)?.as_ref()?.get(field).cloned()
    }

    /// `path` with its longest prefix that a `mod` declaration renamed
    /// rewritten onto the module that declaration loads, repeatedly, so
    /// `crate::a::x` under `#[path = "impl_a.rs"] mod a;` is
    /// `crate::impl_a::x`. `Some(None)` when a prefix is ambiguous, `None`
    /// when no prefix was renamed. Every path asked about is remembered as a
    /// lookup: the declaring file sits in a module above it.
    #[allow(clippy::option_option)]
    pub fn renamed(&self, path: &str) -> Option<Option<String>> {
        let mut current = path.to_owned();
        let mut changed = false;
        for _ in 0..=path.matches("::").count() {
            self.lookups.borrow_mut().insert(current.clone());
            let found = std::iter::successors(Some(current.as_str()), |prefix| {
                prefix.rsplit_once("::").map(|(head, _)| head)
            })
            .find_map(|prefix| Some((prefix.len(), self.renames.get(prefix)?)));
            match found {
                Some((_, None)) => return Some(None),
                Some((length, Some(placed))) => {
                    current = format!("{placed}{}", &current[length..]);
                    changed = true;
                }
                None => break,
            }
        }

        changed.then_some(Some(current))
    }

    /// Every name asked about since the last call, leaving the set empty.
    pub fn take_lookups(&self) -> BTreeSet<String> {
        self.macro_reads_recorded.borrow_mut().clear();
        std::mem::take(&mut *self.lookups.borrow_mut())
    }
}
