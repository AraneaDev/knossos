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
