//! Where a Rust file sits in the project's crates, and which files could hold
//! the declarations of a module.
//!
//! [`Layout::module_of`] places a file in a module by its path, and
//! [`Layout::child_file`] finds the file a `mod` declaration loads, whose
//! module the declaration then names. [`module_files`] is the inverse: a file's module
//! path follows from where it sits, so the files that could declare a name in
//! a module are the files that would sit at that module's path. A walk that
//! asked the declaration index about a name depends on every one of them,
//! whether it exists or not: an edit to one, its deletion, or a file added at
//! one of those paths can change the answer.

mod custom_targets;

use std::collections::{BTreeMap, BTreeSet};

use crate::resolve::module_path_in_crate;

/// A Cargo package that names its crate: the directory its manifest sits in
/// (empty for the project root, otherwise ending in `/`) and the crate name as
/// Rust code spells it (`core_lib` for a package named `core-lib`).
pub type Package = (String, String);

/// The files a crate's `src/` keeps for a module `rest` segments below its
/// root, relative to `src` itself. The convention pops a trailing `mod`, so
/// both land on the same module.
const MODULE_FILES: [&str; 2] = [".rs", "/mod.rs"];

/// The files a crate's `src/` keeps for its root module.
const ROOT_FILES: [&str; 3] = ["src/lib.rs", "src/main.rs", "src/mod.rs"];

/// The Cargo target directories outside `src/` whose files are crate roots of
/// their own (integration tests, examples, benchmarks). Only a directory chain
/// through one of them is a module the declaration index answers for: Rust
/// reaches no other file outside `src/` without `#[path]`.
const TARGET_DIRECTORIES: [&str; 3] = ["tests", "examples", "benches"];

/// What the request's manifests say about the project's crates.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Layout {
    /// Each crate root that exists, with its package's name: `src/lib.rs`, or
    /// `src/main.rs` beside or instead of it, below a manifest that names its
    /// package.
    pub crates: Vec<(String, String)>,
    /// Every manifest that names its package, by directory (empty for the
    /// project root, otherwise ending in `/`) and the crate name as Rust code
    /// spells it, whether or not its roots exist.
    pub packages: Vec<Package>,
    /// The name code writes for each package's library (`[lib] name`, else
    /// the package name with dashes as underscores), mapped to the root its
    /// modules have in the graph: `crate` for the package at the project
    /// root, the package's crate name for a workspace member.
    pub libraries: BTreeMap<String, String>,
    /// The project-relative file of every target a manifest declares with
    /// a `path` (`[[bin]]`, `[[example]]`, `[[bench]]`, `[[test]]`): a crate
    /// root of its own wherever it sits, entered by Cargo.
    pub targets: BTreeSet<String>,
    /// The files of [`Layout::targets`] a `[[test]]` table declares: built
    /// only as tests, wherever they sit. See [`Layout::in_test_target`].
    pub test_targets: BTreeSet<String>,
    /// Each file a `#[path]` declaration loads, and each file below one,
    /// mapped to the module the declaration names: `src/net.rs`'s
    /// `#[cfg(test)] #[path = "net_tests.rs"] mod tests;` places
    /// `src/net_tests.rs` in `crate::net::tests`, not in a `crate::net_tests`
    /// its path spells. `cfg` alternatives (`#[cfg(unix)] #[path = "unix.rs"]
    /// mod native;` beside a Windows one) place two files in one module.
    /// Custom Cargo targets also register their reachable paths here.
    /// Read from the project's files by [`Layout::place_path_modules`].
    pub placements: BTreeMap<String, String>,
    /// The files a `#[path]` declaration loads, which keep the files their
    /// own `mod` declarations load beside them, as a `mod.rs` does.
    pub path_loaded: BTreeSet<String>,
    /// The directory of every package whose manifest depends on the real
    /// `pretty_assertions` under that name: no `package =` rename, and a
    /// workspace's dependency of it, when inherited, none either (G5-07).
    pub pretty_assertions: BTreeSet<String>,
    /// Each module a crate root's `mod name;` loads from a file whose path
    /// places it elsewhere, mapped to the path the declaration names it at:
    /// a binary root's `mod events;` loads `src/events.rs` as
    /// `crate::events`, declared as `crate::main::events`, which is where a
    /// `super` in it counts from. Read by [`Layout::place_path_modules`].
    pub declared_at: BTreeMap<String, String>,
    /// Files that look like standalone Cargo targets by convention but
    /// another root loads with `mod`, plus children of custom targets.
    /// For custom targets two distinct parents suffice to rule out a unique root.
    pub target_parents: BTreeMap<String, BTreeSet<String>>,
}

/// One bodiless `mod name;` a file declares: what [`Layout::place_path_modules`]
/// needs to know where it sends the file it loads.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ModDeclaration {
    /// The inline `mod x { .. }` blocks it sits in, outermost first.
    pub inline: Vec<String>,
    /// The module's name.
    pub name: String,
    /// The declaration's `#[path = ".."]`, when it has one.
    pub path: Option<String>,
}

/// How deep a chain of `#[path]`-placed files [`Layout::place_path_modules`]
/// follows: a file below one placed file is placed in the next round.
const MAX_PLACEMENT_DEPTH: usize = 16;

impl Layout {
    /// One file's module path.
    ///
    /// A file under a workspace member's `src/` is rooted at that crate's name,
    /// the deepest member claiming it winning; anything else is rooted at
    /// `crate` (see [`module_path_in_crate`]). A binary root is disambiguated
    /// only when the same package also has a library root.
    #[must_use]
    pub fn module_of(&self, relative: &str) -> String {
        if let Some(placed) = self.placements.get(relative) {
            return placed.clone();
        }
        let has_library = |directory: &str| {
            self.crates
                .iter()
                .any(|(root_file, _)| root_file == &format!("{directory}src/lib.rs"))
        };
        let member = self
            .crates
            .iter()
            .filter_map(|(root_file, name)| {
                let directory = root_file
                    .strip_suffix("src/lib.rs")
                    .or_else(|| root_file.strip_suffix("src/main.rs"))?;
                (!directory.is_empty() && relative.starts_with(&format!("{directory}src/")))
                    .then_some((directory, name))
            })
            .max_by_key(|(directory, _)| directory.len());
        match member {
            Some((directory, name)) => {
                let inner = &relative[directory.len()..];
                module_path_in_crate(
                    inner,
                    &name.replace('-', "_"),
                    has_library(directory) && inner == "src/main.rs",
                )
            }
            None => module_path_in_crate(
                relative,
                "crate",
                has_library("") && relative == "src/main.rs",
            ),
        }
    }

    /// Whether `relative` is the file of a `[[test]]` target outside
    /// `tests/` (`path = "src/special_test.rs"`) or a file below it, which
    /// its `mod` items load (`src/special_test/support.rs`): code Cargo
    /// builds only as that test, as it builds a file under `tests/`.
    pub fn in_test_target(&self, relative: &str) -> bool {
        self.test_targets.iter().any(|target| {
            relative == target
                || target
                    .strip_suffix(".rs")
                    .is_some_and(|stem| relative.starts_with(&format!("{stem}/")))
        })
    }

    /// The project-relative file a `mod name;` declaration in `declaring`
    /// loads, following Rust's own rules, or `None` when `#[path]` leaves the
    /// project or names no file a relative path can spell.
    ///
    /// `inline` is the chain of inline `mod x { .. }` blocks the declaration
    /// sits in, and `path` the declaration's `#[path = ".."]`. A crate root
    /// and a `mod.rs` keep their children beside them (`src/main.rs`'s
    /// `mod cli;` is `src/cli.rs`, `tests/it.rs`'s `mod common;` is
    /// `tests/common.rs`); any other file keeps them in a directory named
    /// after it (`src/net.rs`'s `mod http;` is `src/net/http.rs`). `#[path]`
    /// on a declaration outside inline blocks is relative to the declaring
    /// file's directory; inside them it starts where the blocks' directory
    /// would.
    #[must_use]
    pub fn child_file(
        &self,
        declaring: &str,
        inline: &[String],
        name: &str,
        path: Option<&str>,
    ) -> Option<String> {
        let (directory, file) = declaring.rsplit_once('/').unwrap_or(("", declaring));
        let mut segments: Vec<&str> = directory.split('/').filter(|s| !s.is_empty()).collect();
        let stem = file.strip_suffix(".rs").unwrap_or(file);
        let keeps_beside = file == "mod.rs"
            || self.is_crate_root(declaring)
            || self.path_loaded.contains(declaring);
        if !(keeps_beside || path.is_some() && inline.is_empty()) {
            segments.push(stem);
        }
        if path.is_none() || !inline.is_empty() {
            segments.extend(inline.iter().map(String::as_str));
        }
        let leaf = format!("{name}.rs");
        let target = path.unwrap_or(&leaf);
        if target.starts_with('/') || target.contains(['\\', '\0']) {
            return None;
        }
        for part in target.split('/') {
            match part {
                "" | "." => {}
                ".." => {
                    segments.pop()?;
                }
                part => segments.push(part),
            }
        }

        (!segments.is_empty()).then(|| segments.join("/"))
    }

    /// Whether Cargo compiles `relative` as a crate root: a package's
    /// `src/lib.rs`, `src/main.rs` or `build.rs`, a binary in `src/bin/`, or
    /// a target under `tests/`, `examples/` or `benches/`, each either a
    /// single file or a directory with a `main.rs`. Decided by the path alone,
    /// relative to the deepest package directory holding it.
    #[must_use]
    pub fn is_crate_root(&self, relative: &str) -> bool {
        self.is_package_root(relative) || self.is_target_root(relative)
    }

    /// Whether `relative` is a package's `src/lib.rs` or `src/main.rs`, the
    /// roots `crate` names (see [`module_path_in_crate`]).
    #[must_use]
    pub fn is_package_root(&self, relative: &str) -> bool {
        matches!(
            self.package_inner(relative).as_slice(),
            ["src", "lib.rs" | "main.rs"]
        )
    }

    /// Whether `relative` is the root of a crate other than the package's
    /// library or main binary: `build.rs`, a binary in `src/bin/`, a target
    /// under `tests/`, `examples/` or `benches/`, or one a manifest declares
    /// by its `path` (see [`Layout::targets`]). Its `crate::x`
    /// names the module its `mod x;` loads beside it.
    #[must_use]
    pub fn is_target_root(&self, relative: &str) -> bool {
        if self.targets.contains(relative) {
            return true;
        }
        match self.package_inner(relative).as_slice() {
            ["build.rs"] | ["src", "bin", _, "main.rs"] => true,
            ["src", "bin", file] => file.ends_with(".rs"),
            [target, file] => TARGET_DIRECTORIES.contains(target) && file.ends_with(".rs"),
            [target, _, "main.rs"] => TARGET_DIRECTORIES.contains(target),
            _ => false,
        }
    }

    /// Whether `relative` belongs to a package whose manifest sits where
    /// another package's crates keep their modules: below its `src/`
    /// (`src/fixtures/inner/Cargo.toml` in the package at the root). A plain
    /// `mod` of the outer crate may compile the file too, so which package
    /// it is of cannot be shown (G5-04). A workspace member beside its
    /// root's `src/` is not, nor is one under its `examples/`, `benches/` or
    /// `tests/` (the sqlx layout): Cargo compiles a single file or a
    /// directory's `main.rs` there, never `examples/foo/src/*.rs`.
    #[must_use]
    pub fn in_nested_package(&self, relative: &str) -> bool {
        let Some(own) = self
            .packages
            .iter()
            .map(|(directory, _)| directory.as_str())
            .filter(|directory| relative.starts_with(directory))
            .max_by_key(|directory| directory.len())
        else {
            return false;
        };
        self.packages.iter().any(|(outer, _)| {
            // The package itself leaves no `src/` to strip, so it is not
            // its own outer package.
            own.strip_prefix(outer.as_str())
                .is_some_and(|inner| inner.starts_with("src/"))
        })
    }

    /// The segments of `relative` below the deepest package directory that
    /// holds it, the project root when none does.
    fn package_inner<'p>(&self, relative: &'p str) -> Vec<&'p str> {
        let directory = self
            .packages
            .iter()
            .map(|(directory, _)| directory.as_str())
            .filter(|directory| relative.starts_with(directory))
            .max_by_key(|directory| directory.len())
            .unwrap_or("");
        relative[directory.len()..].split('/').collect()
    }

    /// A path whose leading segment names one of the project's libraries,
    /// rewritten onto the root its modules have in the graph (see
    /// [`Layout::libraries`]): `my_demo::run` written in `src/main.rs` or
    /// `tests/` is `crate::run`. `None` for any other path.
    #[must_use]
    pub fn library_path(&self, path: &str) -> Option<String> {
        let (head, rest) = match path.split_once("::") {
            Some((head, rest)) => (head, Some(rest)),
            None => (path, None),
        };
        let root = self.libraries.get(head)?;

        Some(match rest {
            Some(rest) => format!("{root}::{rest}"),
            None => root.clone(),
        })
    }

    /// Whether a path's head is one of this project's crate roots in the
    /// graph: `crate`, or a workspace member's crate name.
    #[must_use]
    pub fn is_project_root(&self, head: &str) -> bool {
        head == "crate"
            || self
                .packages
                .iter()
                .any(|(directory, name)| !directory.is_empty() && name == head)
    }

    /// Every path a file placed in `module` could have, see [`module_files`],
    /// and every file a `#[path]` declaration places there (see
    /// [`Layout::placements`]).
    #[must_use]
    pub fn module_files(&self, module: &str) -> Vec<String> {
        let mut files = module_files(module, &self.packages);
        files.extend(
            self.placements
                .iter()
                .filter(|(_, placed)| *placed == module)
                .map(|(file, _)| file.clone()),
        );
        files.sort();
        files.dedup();
        files
    }

    /// This layout with every file a `#[path]` declaration loads placed in
    /// the module it names (see [`Layout::placements`]), from the bodiless
    /// `mod` declarations of every file of the project (`declarations`).
    ///
    /// A `#[path]` declaration places the file it loads at the declared
    /// module when that is not where its path would put it, and a file a
    /// placed file's `mod` declarations load is placed below it, so a whole
    /// subtree follows its root. Only files the project holds are placed. A
    /// file two declarations place in different modules stays where its path
    /// puts it. A crate root's declarations place nothing: its children's
    /// paths already are its modules, and a binary's are named after the
    /// library's (see [`Layout::module_of`]).
    #[must_use]
    pub fn place_path_modules(
        &self,
        declarations: &BTreeMap<String, Vec<ModDeclaration>>,
    ) -> Layout {
        let mut placed = Layout {
            placements: BTreeMap::new(),
            path_loaded: BTreeSet::new(),
            ..self.clone()
        };
        for _ in 0..MAX_PLACEMENT_DEPTH {
            let mut next: BTreeMap<String, Option<String>> = BTreeMap::new();
            let mut loaded = BTreeSet::new();
            for (file, list) in declarations {
                if placed.is_crate_root(file) {
                    continue;
                }
                let module = placed.module_of(file);
                let file_placed = placed.placements.contains_key(file);
                for declaration in list {
                    if declaration.path.is_none() && !file_placed {
                        continue;
                    }
                    let Some(child) = placed.child_file(
                        file,
                        &declaration.inline,
                        &declaration.name,
                        declaration.path.as_deref(),
                    ) else {
                        continue;
                    };
                    if !declarations.contains_key(&child) {
                        continue;
                    }
                    let mut declared = module.clone();
                    for segment in declaration.inline.iter().chain([&declaration.name]) {
                        declared.push_str("::");
                        declared.push_str(segment);
                    }
                    if declaration.path.is_some() {
                        loaded.insert(child.clone());
                    }
                    if self.module_of(&child) == declared {
                        continue;
                    }
                    match next.get(&child) {
                        Some(Some(known)) if *known != declared => {
                            next.insert(child, None);
                        }
                        Some(_) => {}
                        None => {
                            next.insert(child, Some(declared));
                        }
                    }
                }
            }
            let round = Layout {
                placements: next
                    .into_iter()
                    .filter_map(|(file, module)| Some((file, module?)))
                    .collect(),
                path_loaded: loaded,
                ..self.clone()
            };
            if round == placed {
                break;
            }
            placed = round;
        }
        placed.target_parents.clear();
        placed.declared_at =
            self.root_children_declared_apart(declarations, &mut placed.target_parents);

        placed.index_custom_targets(declarations);
        placed
    }

    /// A target inferred from its path whose `crate` can change when
    /// another root adds or removes a module declaration.
    pub(crate) fn is_inferred_target(&self, relative: &str) -> bool {
        self.is_target_root(relative) && !self.targets.contains(relative)
    }

    /// The module `crate` names. An explicit target keeps its own root.
    /// For an inferred target such as `tests/checks.rs`, a unique root
    /// declaring `mod checks;` takes precedence over the path convention.
    /// If several roots share it, do not pick one by traversal order.
    pub(crate) fn crate_module(&self, relative: &str, module: &str) -> String {
        if let Some(parent) = self
            .target_parents
            .get(relative)
            .filter(|parents| parents.len() == 1)
            .and_then(BTreeSet::first)
        {
            return self.module_of(parent);
        }
        if self.is_target_root(relative) {
            module.to_owned()
        } else {
            module.split("::").next().unwrap_or("crate").to_owned()
        }
    }

    /// The modules each crate root's bodiless `mod` items load from a file
    /// whose path places them elsewhere, by where they are placed, mapped to
    /// where they are declared. See [`Layout::declared_at`]. A `mod name;`
    /// loads `name.rs` or `name/mod.rs`. A module another root declares in
    /// place too (`mod events;` in both `src/lib.rs` and `src/main.rs`) keeps
    /// that place: it is the library's module as well.
    fn root_children_declared_apart(
        &self,
        declarations: &BTreeMap<String, Vec<ModDeclaration>>,
        target_parents: &mut BTreeMap<String, BTreeSet<String>>,
    ) -> BTreeMap<String, String> {
        let mut apart = BTreeMap::new();
        let mut in_place = BTreeSet::new();
        for (file, list) in declarations {
            if !self.is_crate_root(file) {
                continue;
            }
            let module = self.module_of(file);
            for declaration in list {
                let Some(child) = self.child_file(
                    file,
                    &declaration.inline,
                    &declaration.name,
                    declaration.path.as_deref(),
                ) else {
                    continue;
                };
                let directory = child
                    .strip_suffix(".rs")
                    .filter(|_| declaration.path.is_none())
                    .map(|stem| format!("{stem}/mod.rs"));
                let Some(child) = [Some(child), directory]
                    .into_iter()
                    .flatten()
                    .find(|candidate| declarations.contains_key(candidate))
                else {
                    continue;
                };
                if self.is_inferred_target(&child) {
                    target_parents
                        .entry(child.clone())
                        .or_default()
                        .insert(file.clone());
                }
                let mut declared = module.clone();
                for segment in declaration.inline.iter().chain([&declaration.name]) {
                    declared.push_str("::");
                    declared.push_str(segment);
                }
                let placed = self.module_of(&child);
                if placed == declared {
                    in_place.insert(placed);
                } else {
                    apart.insert(placed, declared);
                }
            }
        }
        apart.retain(|placed, _| !in_place.contains(placed));
        apart
    }

    /// Whether the declaration index holds what `relative` declares: the file
    /// is one of the paths its own module could have, so every lookup that
    /// could find its names reads it.
    #[must_use]
    pub fn is_indexed(&self, relative: &str, module: &str) -> bool {
        self.module_files(module)
            .iter()
            .any(|file| file == relative)
    }
}

/// Every project-relative path whose file would be placed in `module`, under
/// each reading of its first segment, whether the file exists or not.
///
/// `crate` is the root package's `src/`, and a workspace member's crate name
/// is that member's `src/`: `crate::net` is `src/net.rs` or `src/net/mod.rs`.
/// A package whose roots are missing is still listed: adding its `src/lib.rs`
/// makes it a crate, and a file that asked about the crate's names must hear
/// of it. Any other module is a directory chain (`tests::smoke` is
/// `tests/smoke.rs`), and only one through a Cargo target directory
/// (`tests`, `examples`, `benches`) has files: a `proc_macro2::Span` or a
/// top-level `crate/` directory names no module the index answers for.
///
/// A module path no file could have, one with an empty segment or one a
/// project-relative path cannot spell, has no files.
#[must_use]
pub fn module_files(module: &str, members: &[Package]) -> Vec<String> {
    let segments: Vec<&str> = module.split("::").collect();
    if segments
        .iter()
        .any(|segment| segment.is_empty() || matches!(*segment, "." | ".."))
        || module.contains(['/', '\\', '\0'])
    {
        return Vec::new();
    }
    let roots: Vec<(&str, &str)> = std::iter::once(("", "crate"))
        .chain(
            members
                .iter()
                .filter(|(directory, _)| !directory.is_empty())
                .map(|(directory, name)| (directory.as_str(), name.as_str())),
        )
        .filter(|(_, name)| *name == segments[0])
        .collect();
    let mut files = Vec::new();
    if roots.is_empty()
        && segments
            .iter()
            .any(|segment| TARGET_DIRECTORIES.contains(segment))
    {
        let chain = segments.join("/");
        files.extend(MODULE_FILES.iter().map(|suffix| format!("{chain}{suffix}")));
    }
    for (directory, _) in roots {
        if segments.len() == 1 {
            files.extend(ROOT_FILES.iter().map(|file| format!("{directory}{file}")));
        } else {
            let base = format!("{directory}src/{}", segments[1..].join("/"));
            files.extend(MODULE_FILES.iter().map(|suffix| format!("{base}{suffix}")));
        }
    }
    files.sort();
    files.dedup();

    files
}

/// Every module above `path`, from its crate root down: `crate::a::b` gives
/// `crate` and `crate::a`. A name declared at `path` can only come from a file
/// placed in one of them, since a file's declarations sit below its module.
#[must_use]
pub fn modules_above(path: &str) -> Vec<&str> {
    path.match_indices("::")
        .map(|(at, _)| &path[..at])
        .collect()
}

#[cfg(test)]
mod tests;
