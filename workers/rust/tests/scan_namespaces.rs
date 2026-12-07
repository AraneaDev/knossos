//! Scanning tests of Rust's two namespaces: a module and an imported
//! function may share a name in one file, and a path that goes on past
//! that name (`catalog::catalog()`) can only start at the module.

mod common;

use common::*;

#[test]
fn a_path_through_a_name_shared_by_a_module_and_an_imported_function_starts_at_the_module() {
    // daedalus server/web.rs: `mod catalog;` beside
    // `use daedalus_proto::actions::{catalog, ..}`, then
    // `use catalog::CatalogScope;` and `catalog::catalog(..)`. Both read
    // as the imported function's, so the module's items looked unused.
    let files = [
        (
            "src/lib.rs",
            "pub mod proto;\npub mod web;\n",
        ),
        ("src/proto.rs", "pub fn catalog() -> u8 { 0 }\n"),
        (
            "src/web.rs",
            "use crate::proto::catalog;\nuse catalog::CatalogScope;\nmod catalog;\n\npub fn route() -> u8 {\n    let _ = CatalogScope::parse();\n    catalog::catalog() + catalog()\n}\n",
        ),
        (
            "src/web/catalog.rs",
            "pub struct CatalogScope;\nimpl CatalogScope {\n    pub fn parse() -> Self { CatalogScope }\n}\npub fn catalog() -> u8 { 1 }\n",
        ),
    ];
    let contributions = scan_fixture("shared-name", &files);
    let calls = method_calls(&contributions, "rust:function:crate::web::route");
    for target in [
        "rust:function:crate::web::catalog::catalog",
        "rust:method:crate::web::catalog::CatalogScope::parse",
        "rust:function:crate::proto::catalog",
    ] {
        assert!(
            calls.iter().any(|(called, _)| called == target),
            "{target} missing from {calls:?}"
        );
    }
}

#[test]
fn a_module_alias_a_block_imports_shadows_the_module_of_its_name() {
    // A `use` inside a body binds over the enclosing module's names, a
    // `mod` of the same name included: both the bare call it imports and
    // the qualified one go to the block's module.
    let files = [
        ("src/lib.rs", "pub mod other;\npub mod web;\n"),
        ("src/other.rs", "pub fn run() {}\npub fn stop() {}\n"),
        (
            "src/web.rs",
            "mod catalog;\n\npub fn go() {\n    use crate::other as catalog;\n    use catalog::run;\n    run();\n    catalog::stop();\n}\n",
        ),
        ("src/web/catalog.rs", "pub fn run() {}\npub fn stop() {}\n"),
    ];
    let contributions = scan_fixture("block-alias-shadow", &files);
    let calls = method_calls(&contributions, "rust:function:crate::web::go");
    assert_eq!(
        vec![
            ("rust:function:crate::other::run".to_owned(), true),
            ("rust:function:crate::other::stop".to_owned(), true),
        ],
        calls
    );
}

#[test]
fn a_cfg_alternative_module_alias_beside_a_cfg_gated_module_still_reaches_both() {
    // `#[cfg(unix)] mod platform;` beside `#[cfg(windows)] pub use
    // crate::windows as platform;`: the `use` names a module in the other
    // build, so a path through `platform` reaches either.
    let files = [
        (
            "src/lib.rs",
            "#[cfg(unix)]\nmod platform;\n#[cfg(windows)]\npub use crate::windows as platform;\npub mod windows;\npub mod user;\n",
        ),
        ("src/platform.rs", "pub fn run() {}\n"),
        ("src/windows.rs", "pub fn run() {}\n"),
        ("src/user.rs", "pub fn go() {\n    crate::platform::run();\n}\n"),
    ];
    let contributions = scan_fixture("cfg-module-alias", &files);
    let calls = method_calls(&contributions, "rust:function:crate::user::go");
    assert!(
        calls
            .iter()
            .any(|(target, _)| target == "rust:function:crate::windows::run"),
        "{calls:?}"
    );
}

#[test]
fn a_cfg_gated_value_import_beside_an_ungated_module_stays_a_value() {
    // From review: only a `mod` under a `cfg` of its own leaves room for a
    // `use` of its name to be the module another build compiles. Beside an
    // unconditional `mod catalog`, `#[cfg(windows)] use crate::proto::catalog;`
    // can only import the function.
    let files = [
        (
            "src/lib.rs",
            "pub mod proto;\npub mod catalog;\n#[cfg(windows)]\nuse crate::proto::catalog;\n\npub fn go() {\n    crate::catalog::run();\n    catalog::run();\n}\n",
        ),
        ("src/proto.rs", "pub fn catalog() {}\n"),
        ("src/catalog.rs", "pub fn run() {}\n"),
    ];
    let contributions = scan_fixture("gated-value-import", &files);
    let mut targets: Vec<String> = method_calls(&contributions, "rust:function:crate::go")
        .into_iter()
        .map(|(target, _)| target)
        .collect();
    targets.dedup();
    assert_eq!(
        vec!["rust:function:crate::catalog::run".to_owned()],
        targets
    );
}

#[test]
fn two_cfg_gated_value_imports_beside_a_module_leave_its_paths_alone() {
    // From review: two gated value imports of the module's name are kept
    // as `cfg` alternatives, which a longer path must not be rewritten
    // through either.
    let files = [
        (
            "src/lib.rs",
            "pub mod catalog;\npub mod unix;\npub mod windows;\n#[cfg(unix)]\nuse crate::unix::catalog;\n#[cfg(windows)]\nuse crate::windows::catalog;\n\npub fn go() {\n    crate::catalog::run();\n    catalog::run();\n}\n",
        ),
        ("src/catalog.rs", "pub fn run() {}\n"),
        ("src/unix.rs", "pub fn catalog() {}\n"),
        ("src/windows.rs", "pub fn catalog() {}\n"),
    ];
    let contributions = scan_fixture("gated-value-alternatives", &files);
    let mut targets: Vec<String> = method_calls(&contributions, "rust:function:crate::go")
        .into_iter()
        .map(|(target, _)| target)
        .collect();
    targets.dedup();
    assert_eq!(
        vec!["rust:function:crate::catalog::run".to_owned()],
        targets
    );
}
