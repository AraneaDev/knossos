//! Scanning tests of the modules a binary root declares beside a library
//! root: `src/main.rs`'s `mod events;` is the module of `src/events.rs`,
//! placed beside the library's modules, yet its `super` is the binary root.

mod common;

use common::*;

fn scan(name: &str, events: &str) -> Vec<serde_json::Value> {
    scan_fixture_with(
        name,
        &[
            (
                "Cargo.toml",
                "[package]\nname = \"demo\"\n\n[lib]\nname = \"demo\"\n",
            ),
            ("src/lib.rs", "pub struct Library;\n"),
            (
                "src/main.rs",
                "mod events;\n\npub struct App {\n    count: Counter,\n}\npub struct Counter;\nimpl Counter {\n    pub fn bump(&self) {}\n}\n\nfn main() {}\n",
            ),
            ("src/events.rs", events),
        ],
        &serde_json::json!({ "config_files": ["Cargo.toml"] }),
    )
}

#[test]
fn super_in_a_module_the_binary_root_declares_is_the_binary_root() {
    // daedalus-ui: `src/main.rs` declares `mod daemon_events;`, whose
    // `impl DaedalusApp` adds methods through `use super::DaedalusApp`.
    // `super` read as the library root, so the impl was for a type that
    // does not exist, `self.state` had no type, and every method called
    // on it from the binary looked unused.
    let contributions = scan(
        "binary-child-super",
        "use super::App;\n\nimpl App {\n    pub fn tick(&self) {\n        self.count.bump();\n    }\n}\n",
    );
    assert_eq!(
        method_calls(&contributions, "rust:method:crate::main::App::tick"),
        vec![("rust:method:crate::main::Counter::bump".to_owned(), true)]
    );
}

#[test]
fn a_path_through_super_from_a_binary_child_reaches_the_binary_root() {
    let contributions = scan(
        "binary-child-super-path",
        "pub fn by_type(app: &super::App) {\n    app.count.bump();\n}\npub fn by_path(counter: &Counter) {\n    super::Counter::bump(counter);\n}\nuse super::Counter;\n",
    );
    // Each written path asserted on its own: either alone reaches the method.
    for function in ["by_type", "by_path"] {
        assert_eq!(
            method_calls(
                &contributions,
                &format!("rust:function:crate::events::{function}")
            ),
            vec![("rust:method:crate::main::Counter::bump".to_owned(), true)],
            "{function}"
        );
    }
}

#[test]
fn super_below_a_module_the_binary_root_declares_climbs_to_the_binary_root() {
    // daedalus-ui: `mod workspace_settings;` in `src/main.rs` declares
    // `mod settings_action;`, whose `use super::super::DaedalusApp;` and
    // a `use super::DaedalusApp;` through the parent's own import must both
    // reach the binary root's type.
    let contributions = scan_fixture_with(
        "binary-grandchild-super",
        &[
            (
                "Cargo.toml",
                "[package]\nname = \"demo\"\n\n[lib]\nname = \"demo\"\n",
            ),
            ("src/lib.rs", "pub struct Library;\n"),
            (
                "src/main.rs",
                "mod events;\n\npub struct App {\n    count: Counter,\n}\npub struct Counter;\nimpl Counter {\n    pub fn bump(&self) {}\n}\n\nfn main() {}\n",
            ),
            ("src/events.rs", "use super::App;\nmod deep;\nmod near;\n"),
            (
                "src/events/deep.rs",
                "use super::super::App;\n\nimpl App {\n    pub fn deep(&self) {\n        self.count.bump();\n    }\n}\n",
            ),
            (
                "src/events/near.rs",
                "use super::App;\n\nimpl App {\n    pub fn near(&self) {\n        self.count.bump();\n    }\n}\n",
            ),
        ],
        &serde_json::json!({ "config_files": ["Cargo.toml"] }),
    );
    for method in ["deep", "near"] {
        assert_eq!(
            method_calls(
                &contributions,
                &format!("rust:method:crate::main::App::{method}")
            ),
            vec![("rust:method:crate::main::Counter::bump".to_owned(), true)],
            "{method}"
        );
    }
}

/// A package whose library and binary roots are `lib` and `main`, with
/// `files` beside them.
fn scan_package(
    name: &str,
    lib: &str,
    main: &str,
    files: &[(&str, &str)],
) -> Vec<serde_json::Value> {
    let mut all = vec![
        (
            "Cargo.toml",
            "[package]\nname = \"demo\"\n\n[lib]\nname = \"demo\"\n",
        ),
        ("src/lib.rs", lib),
        ("src/main.rs", main),
    ];
    all.extend_from_slice(files);
    scan_fixture_with(
        name,
        &all,
        &serde_json::json!({ "config_files": ["Cargo.toml"] }),
    )
}

#[test]
fn a_binary_child_in_a_directory_of_its_own_is_one_too() {
    // From review: `mod events;` loading `src/events/mod.rs` is the same
    // declaration as one loading `src/events.rs`.
    let contributions = scan_package(
        "binary-child-mod-rs",
        "pub struct Library;\n",
        "mod events;\npub fn notify() {}\nfn main() {}\n",
        &[(
            "src/events/mod.rs",
            "pub fn tick() {\n    super::notify();\n}\n",
        )],
    );
    assert_eq!(
        method_calls(&contributions, "rust:function:crate::events::tick"),
        vec![("rust:function:crate::main::notify".to_owned(), true)]
    );
}

#[test]
fn a_module_both_roots_declare_keeps_the_library_as_its_parent() {
    // From review: with `mod events;` in `src/lib.rs` and `src/main.rs`
    // alike, the file is the library's module as before; the binary's
    // declaration does not take its `super` away from the library.
    let contributions = scan_package(
        "shared-child",
        "mod events;\npub fn notify() {}\n",
        "mod events;\npub fn notify() {}\nfn main() {}\n",
        &[(
            "src/events.rs",
            "pub fn tick() {\n    super::notify();\n}\n",
        )],
    );
    let calls = method_calls(&contributions, "rust:function:crate::events::tick");
    assert!(
        calls.contains(&("rust:function:crate::notify".to_owned(), true)),
        "{calls:?}"
    );
}

#[test]
fn self_in_a_binary_child_stays_in_the_module_the_file_is() {
    // From review: only `super` counts from where the module is declared.
    // `self::` names the file's own module, wherever it is placed.
    let contributions = scan(
        "binary-child-self",
        "use self::helper as run_helper;\npub fn tick() {\n    self::helper();\n    run_helper();\n}\nfn helper() {}\n",
    );
    let mut targets: Vec<String> =
        method_calls(&contributions, "rust:function:crate::events::tick")
            .into_iter()
            .map(|(target, _)| target)
            .collect();
    targets.dedup();
    assert_eq!(
        vec!["rust:function:crate::events::helper".to_owned()],
        targets
    );
}

#[test]
fn self_in_a_file_a_build_script_loads_by_path_stays_where_it_is_placed() {
    // From review: `build.rs` loading `src/tasks.rs` by `#[path]`. `self::`
    // names the module the file is placed at, not the one `build.rs`
    // declares, which no walk of this project resolves.
    let contributions = scan_package(
        "build-script-self",
        "pub struct Library;\n",
        "fn main() {}\n",
        &[
            ("build.rs", "#[path = \"src/tasks.rs\"]\nmod tasks;\nfn main() {}\n"),
            (
                "src/tasks.rs",
                "use self::helper as run_helper;\npub fn run() {\n    self::helper();\n    run_helper();\n}\nfn helper() {}\n",
            ),
        ],
    );
    let mut targets: Vec<String> = method_calls(&contributions, "rust:function:crate::tasks::run")
        .into_iter()
        .map(|(target, _)| target)
        .collect();
    targets.dedup();
    assert_eq!(
        vec!["rust:function:crate::tasks::helper".to_owned()],
        targets
    );
}

#[test]
fn explicit_binary_outside_src_resolves_nested_reexports() {
    let facts = scan_fixture_with("named-target-reexports", &[
        ("Cargo.toml", "[package]\nname=\"demo\"\nversion=\"0.1.0\"\n[[bin]]\nname=\"cli\"\npath=\"crates/core/main.rs\"\n"),
        ("crates/core/main.rs", "mod flags;\nuse crate::flags::Options;\nfn main() { run(flags::parse()); }\nfn run(o: Options) { o.matcher(); }\n"),
        ("crates/core/flags/mod.rs", "mod options;\nmod parser;\npub(crate) use crate::flags::{options::Options,parser::parse};\n"),
        ("crates/core/flags/options.rs","pub(crate) struct Options;\nimpl Options { pub(crate) fn matcher(&self) {} }\n"),
        ("crates/core/flags/parser.rs","pub(crate) fn parse() -> super::Options { super::Options }\n"),
    ], &serde_json::json!({"config_files":["Cargo.toml"]}));
    let main = targets_of(&facts, "calls", "rust:function:crates::core::main::main");
    let run = targets_of(&facts, "calls", "rust:function:crates::core::main::run");
    assert_eq!(
        (main, run),
        (
            vec![
                "rust:function:crates::core::flags::parser::parse".to_owned(),
                "rust:function:crates::core::main::run".to_owned()
            ],
            vec!["rust:method:crates::core::flags::options::Options::matcher".to_owned()]
        )
    );
}
