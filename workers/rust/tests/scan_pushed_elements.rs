//! Scanning tests driving the worker against real files on disk: a
//! `Vec::new()` bound with no type, typed by the one `push` that fills it.

mod common;

use common::*;

const ELEMENT: &str = "pub struct Dep;\nimpl Dep {\n    pub fn is_real(&self) -> bool {\n        true\n    }\n    pub fn looped(&self) {}\n    pub fn indexed(&self) {}\n    pub fn twice(&self) {}\n    pub fn shadowed(&self) {}\n    pub fn inner(&self) {}\n    pub fn unknown(&self) {}\n    pub fn early(&self) {}\n}\npub fn make() -> Dep {\n    Dep\n}\n";

#[test]
fn a_vec_bound_untyped_holds_what_its_one_push_pushes() {
    // `let mut pretty = Vec::new();` gets its type only from
    // `pretty.push((directory, dependency))` inside a loop, and a closure
    // over `pretty.into_iter()` then destructures each element: the `push`
    // states the element, as Rust's inference does.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\n"),
        ("src/b.rs", ELEMENT),
        (
            "src/a.rs",
            "use crate::b::make;\npub fn go(names: &[String]) -> Vec<String> {\n    let mut pretty = Vec::new();\n    for name in names {\n        let dependency = make();\n        pretty.push((name.clone(), dependency));\n    }\n    pretty\n        .into_iter()\n        .filter(|(_, dependency)| dependency.is_real())\n        .map(|(name, _)| name)\n        .collect()\n}\npub fn single() {\n    let mut list = Vec::with_capacity(1);\n    list.push(make());\n    for dependency in &list {\n        dependency.looped();\n    }\n    list[0].indexed();\n}\n",
        ),
    ];
    let contributions = scan_fixture("pushed-element", &files);

    let go = method_calls(&contributions, "rust:function:crate::a::go");
    assert!(
        go.contains(&("rust:method:crate::b::Dep::is_real".to_owned(), true)),
        "{go:?}"
    );
    let single = method_calls(&contributions, "rust:function:crate::a::single");
    for method in ["looped", "indexed"] {
        let target = format!("rust:method:crate::b::Dep::{method}");
        assert!(
            single.contains(&(target.clone(), true)),
            "{target} in {single:?}"
        );
    }
}

#[test]
fn a_vec_stays_untyped_where_its_push_does_not_state_one_type() {
    // Two `push` sites, a binding of the same name inside the scope that
    // could be the one pushed to, a pushed value of no stated type, and a
    // use before the `push` leave the `Vec` untyped there: no edge is
    // guessed. The inner binding of `shadow` is typed by its own `push`.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\n"),
        ("src/b.rs", ELEMENT),
        (
            "src/a.rs",
            "use crate::b::make;\npub fn two() {\n    let mut list = Vec::new();\n    list.push(make());\n    list.push(make());\n    list[0].twice();\n}\npub fn shadowing() {\n    let mut shadow = vec![];\n    {\n        let mut shadow = Vec::new();\n        shadow.push(make());\n        shadow[0].inner();\n    }\n    shadow[0].shadowed();\n}\npub fn unknown(other: &[u8]) {\n    let mut list = Vec::new();\n    list.push(other.first());\n    list[0].unknown();\n}\npub fn early() {\n    let mut list = Vec::new();\n    if let Some(first) = list.first() {\n        first.early();\n    }\n    list.push(make());\n}\n",
        ),
    ];
    let contributions = scan_fixture("pushed-element-silence", &files);

    let mut guessed = Vec::new();
    for function in ["two", "shadowing", "unknown", "early"] {
        guessed.extend(
            method_calls(
                &contributions,
                &format!("rust:function:crate::a::{function}"),
            )
            .into_iter()
            .filter(|(target, _)| target.starts_with("rust:method:crate::b::Dep::")),
        );
    }
    assert_eq!(
        vec![("rust:method:crate::b::Dep::inner".to_owned(), true)],
        guessed
    );
}

#[test]
fn a_vec_stays_untyped_where_a_pattern_or_macro_may_bind_its_name_anew() {
    // A closure parameter or a `match` arm of the same name may be the one
    // pushed to, and a macro's tokens naming it may push or bind it: each
    // leaves the `Vec` untyped. A `push` inside a closure that captures the
    // binding is that binding's own, and types it.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\n"),
        ("src/b.rs", ELEMENT),
        (
            "src/a.rs",
            "use crate::b::make;\nmacro_rules! fill {\n    ($v:ident) => {\n        $v.push(1u8)\n    };\n}\npub fn param() {\n    let mut list = Vec::new();\n    let mut add = |mut list: Vec<u8>| list.push(1);\n    add(Vec::new());\n    list.push(make());\n    list[0].twice();\n}\npub fn arm(other: Option<Vec<u8>>) {\n    let mut list = Vec::new();\n    match other {\n        Some(mut list) => list.push(1),\n        None => {}\n    }\n    list.push(make());\n    list[0].shadowed();\n}\npub fn macro_named() {\n    let mut list = Vec::new();\n    list.push(make());\n    fill!(list);\n    list[0].unknown();\n}\npub fn captured() {\n    let mut list = Vec::new();\n    let mut add = || list.push(make());\n    add();\n    list[0].inner();\n}\n",
        ),
    ];
    let contributions = scan_fixture("pushed-element-rebinding", &files);

    let mut guessed = Vec::new();
    for function in ["param", "arm", "macro_named", "captured"] {
        guessed.extend(
            method_calls(
                &contributions,
                &format!("rust:function:crate::a::{function}"),
            )
            .into_iter()
            .filter(|(target, _)| target.starts_with("rust:method:crate::b::Dep::")),
        );
    }
    assert_eq!(
        vec![("rust:method:crate::b::Dep::inner".to_owned(), true)],
        guessed
    );
}
