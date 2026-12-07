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
        "pub fn tick(app: &super::App) {\n    app.count.bump();\n    super::Counter.bump();\n}\n",
    );
    // Both calls reach one method: one edge.
    assert_eq!(
        method_calls(&contributions, "rust:function:crate::events::tick"),
        vec![("rust:method:crate::main::Counter::bump".to_owned(), true)]
    );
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
