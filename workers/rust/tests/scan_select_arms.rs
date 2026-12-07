//! Scanning tests of `select!` bodies: each arm's pattern, future, guard
//! and handler read as the Rust they are, so a method called only inside
//! a `tokio::select!` arm is not reported as unreferenced; and the methods
//! an attribute names by string, which serde calls.

mod common;

use common::*;

const LANES: &str = r#"
pub struct Lanes;

impl Lanes {
    pub fn has_jobs(&self) -> bool { true }
    pub async fn next(&mut self) -> u8 { 0 }
    pub fn route(&self, n: u8) {}
    pub async fn stopped(&self) {}
    pub fn idle(&self) {}
}

fn report(n: u8) {}
"#;

#[test]
fn every_part_of_a_select_arm_is_walked() {
    // daedalus bridge.rs:339 and :353: `if lanes.has_jobs()` as an arm's
    // guard and `lanes.try_route(..)` in its handler. The arms do not parse
    // as comma-separated expressions, and the token fallback leaves method
    // calls out, so every method reached only from an arm read as dead.
    let source = format!(
        "{LANES}
pub async fn run(mut lanes: Lanes) {{
    loop {{
        tokio::select! {{
            biased;
            n = lanes.next(), if lanes.has_jobs() => {{
                lanes.route(n);
                report(n);
            }}
            () = lanes.stopped() => break,
            else => lanes.idle(),
        }}
    }}
}}
"
    );
    let contributions = scan_fixture("select-arms", &[("src/lib.rs", source.as_str())]);
    let calls = method_calls(&contributions, "rust:function:crate::run");
    for target in [
        "rust:method:crate::Lanes::has_jobs",
        "rust:method:crate::Lanes::next",
        "rust:method:crate::Lanes::route",
        "rust:method:crate::Lanes::stopped",
        "rust:method:crate::Lanes::idle",
        "rust:function:crate::report",
    ] {
        assert!(
            calls.iter().any(|(called, _)| called == target),
            "{target} missing from {calls:?}"
        );
    }
}

#[test]
fn a_select_written_by_another_crate_or_unqualified_is_read_the_same() {
    // `futures::select!` and a `select!` brought in by `use` share the
    // grammar; an arm without a trailing comma after its block is the
    // common way to write it.
    let source = format!(
        "{LANES}
pub async fn run(mut lanes: Lanes) {{
    futures::select! {{
        n = lanes.next() => {{ lanes.route(n) }}
        complete => lanes.idle(),
    }}
    select! {{
        _ = lanes.stopped(), if lanes.has_jobs() => {{}}
    }}
}}
"
    );
    let contributions = scan_fixture("select-other", &[("src/lib.rs", source.as_str())]);
    let calls = method_calls(&contributions, "rust:function:crate::run");
    for target in [
        "rust:method:crate::Lanes::has_jobs",
        "rust:method:crate::Lanes::next",
        "rust:method:crate::Lanes::route",
        "rust:method:crate::Lanes::stopped",
        "rust:method:crate::Lanes::idle",
    ] {
        assert!(
            calls.iter().any(|(called, _)| called == target),
            "{target} missing from {calls:?}"
        );
    }
}

#[test]
fn a_method_named_by_a_serde_attribute_is_referenced_as_a_method() {
    // daedalus terminal_grid.rs:155: `skip_serializing_if =
    // "TerminalModes::is_default"` names an associated function. The edge
    // aimed at a function of that name, which does not exist, so the core
    // dropped it and the method read as unreferenced.
    let source = r#"
#[derive(Default, PartialEq, serde::Serialize)]
pub struct TerminalModes { pub wrap: bool }
impl TerminalModes {
    fn is_default(&self) -> bool { *self == Self::default() }
    fn fallback() -> Self { Self::default() }
}
#[derive(serde::Serialize, serde::Deserialize)]
pub struct Snapshot {
    #[serde(default = "TerminalModes::fallback", skip_serializing_if = "TerminalModes::is_default")]
    pub modes: TerminalModes,
}
"#;
    let contributions = scan_fixture("serde-methods", &[("src/lib.rs", source)]);
    let references = edges_of(&contributions, "references");
    for target in [
        "rust:method:crate::TerminalModes::is_default",
        "rust:method:crate::TerminalModes::fallback",
    ] {
        assert!(
            references.contains(&("rust:class:crate::Snapshot".to_owned(), target.to_owned())),
            "{target} missing from {references:?}"
        );
    }
}
