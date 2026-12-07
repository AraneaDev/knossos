//! Scanning tests of a trait brought into scope by a `use`: its methods
//! can only be called where it is, so the `use` is what uses it.

mod common;

use common::*;

const EXTENSION: &str = "pub type Widgets = Vec<u8>;\n\npub trait WidgetsExt {\n    fn for_role(&self) -> usize;\n}\n\nimpl WidgetsExt for Widgets {\n    fn for_role(&self) -> usize {\n        self.len()\n    }\n}\n";

#[test]
fn a_use_of_a_trait_references_it() {
    // daedalus-ui workspace_widgets.rs: an extension trait on another
    // crate's type, imported by the two files that call its methods. The
    // calls resolve to nothing the graph holds, and the `use` was only an
    // import of the module, so the trait read as unreferenced.
    let files = [
        ("src/lib.rs", "pub mod ext;\npub mod user;\npub mod other;\n"),
        ("src/ext.rs", EXTENSION),
        (
            "src/user.rs",
            "use crate::ext::{Widgets, WidgetsExt};\n\npub fn count(widgets: &Widgets) -> usize {\n    widgets.for_role()\n}\n",
        ),
        (
            "src/other.rs",
            "use crate::ext::WidgetsExt as _;\n\npub fn count(widgets: &crate::ext::Widgets) -> usize {\n    widgets.for_role()\n}\n",
        ),
    ];
    let contributions = scan_fixture("trait-import", &files);
    let references = edges_of(&contributions, "references");
    for module in ["rust:module:crate::user", "rust:module:crate::other"] {
        assert!(
            references.contains(&(
                module.to_owned(),
                "rust:interface:crate::ext::WidgetsExt".to_owned()
            )),
            "{module} missing from {references:?}"
        );
    }
    // A type the same `use` brings in is no trait: it gets no such edge.
    assert!(
        !references.contains(&(
            "rust:module:crate::user".to_owned(),
            "rust:class:crate::ext::Widgets".to_owned()
        )),
        "{references:?}"
    );
}
