//! Scanning tests driving the worker against real files on disk:
//! receiver types through fields, pointers, collections and generics.

mod common;

use common::*;

#[test]
fn an_indexed_array_slice_or_vec_receives_as_its_element() {
    // `grid.tiles[x][y].is_selectable()` calls `Tile::is_selectable` through
    // a nested array field. Indexing lost the receiver's type, so a method
    // only ever reached through a collection read as unreferenced.
    let files = [
        ("src/lib.rs", "pub mod grid;\npub mod dfs;\n"),
        (
            "src/grid.rs",
            "pub struct Tile;\nimpl Tile {\n    pub fn nested(&self) {}\n    pub fn listed(&self) {}\n    pub fn sliced(&self) {}\n    pub fn boxed(&self) {}\n    pub fn walked(&self) {}\n    pub fn iterated(&self) {}\n    pub fn bound(&self) {}\n}\npub struct Grid {\n    pub tiles: [[Tile; 4]; 4],\n    pub rows: Vec<Box<Tile>>,\n}\n",
        ),
        (
            "src/dfs.rs",
            "use crate::grid::{Grid, Tile};\npub struct Walk<'a> {\n    grid: &'a Grid,\n}\nimpl Walk<'_> {\n    pub fn go(&self, all: &[Tile]) {\n        let (grid, n) = (self.grid, 0);\n        grid.tiles[n][n].nested();\n        self.grid.rows[0].listed();\n        all[0].sliced();\n        grid.rows[1].boxed();\n        for tile in all {\n            tile.walked();\n        }\n        for tile in grid.rows.iter() {\n            tile.iterated();\n        }\n        let row = grid.tiles[n];\n        row[n].bound();\n        grid.tiles.len();\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("indexed-receiver", &files);
    let calls = method_calls(&contributions, "rust:method:crate::dfs::Walk::go");

    for method in [
        "nested", "listed", "sliced", "boxed", "walked", "iterated", "bound",
    ] {
        let target = format!("rust:method:crate::grid::Tile::{method}");
        assert!(
            calls.contains(&(target.clone(), true)),
            "{target} in {calls:?}"
        );
    }
    // The collection's own methods are not its element's.
    assert!(
        !calls.iter().any(|(target, _)| target.contains("::len")),
        "{calls:?}"
    );
}

#[test]
fn a_smart_pointer_field_or_parameter_receives_as_its_pointee() {
    // `Box<T>`, `Rc<T>` and `Arc<T>` dereference to `T`, so a method called
    // through one is `T`'s.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\npub mod c;\n"),
        (
            "src/b.rs",
            "pub struct Store;\nimpl Store {\n    pub fn put(&self) {}\n    pub fn record(&self) {}\n    pub fn flush(&self) {}\n    pub fn own(&self) {}\n}\n",
        ),
        (
            "src/a.rs",
            "use std::rc::Rc;\nuse std::sync::Arc;\nuse crate::b::Store;\npub struct Holder {\n    pub(crate) boxed: Box<Store>,\n    pub(crate) shared: Rc<Store>,\n    pub(crate) synced: std::sync::Arc<Store>,\n    pub(crate) many: Vec<Store>,\n    pub(crate) other: Arc<Store>,\n}\n",
        ),
        (
            "src/c.rs",
            "use crate::a::Holder;\nuse crate::b::Store;\nimpl Holder {\n    pub fn save(&self, own: Box<Store>) {\n        self.boxed.put();\n        self.shared.record();\n        self.synced.flush();\n        own.own();\n        self.many.len();\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("smart-pointer-receiver", &files);
    let calls = method_calls(&contributions, "rust:method:crate::a::Holder::save");

    for method in ["put", "record", "flush", "own"] {
        let target = format!("rust:method:crate::b::Store::{method}");
        assert!(
            calls.contains(&(target.clone(), true)),
            "{target} in {calls:?}"
        );
    }
    assert!(
        !calls
            .iter()
            .any(|(target, _)| target.contains("Store::len")),
        "{calls:?}"
    );
}

#[test]
fn a_method_the_smart_pointer_itself_has_is_not_the_pointees() {
    // `a.clone()` on an `Arc<Store>` clones the `Arc`; `a.go()` derefs.
    let source = r#"
pub struct Store;
impl Store {
    pub fn go(&self) {}
    pub fn clone(&self) -> Store { Store }
    pub fn as_ref(&self) -> &Store { self }
}
pub fn run(a: std::sync::Arc<Store>, b: Box<Store>) {
    a.clone();
    b.as_ref();
    a.go();
}
"#;
    let contributions = scan_fixture("pointer-own-methods", &[("src/lib.rs", source)]);
    let calls = method_calls(&contributions, "rust:function:crate::run");

    assert!(
        calls.contains(&("rust:method:crate::Store::go".to_owned(), true)),
        "{calls:?}"
    );
    assert!(
        !calls.iter().any(
            |(target, _)| target.ends_with("Store::clone") || target.ends_with("Store::as_ref")
        ),
        "{calls:?}"
    );
}

#[test]
fn a_bound_naming_another_type_parameter_does_not_loop() {
    // `T: U, U: T` is not valid Rust, but it parses, and a bound that names
    // a type parameter must not be followed back to where it started, with
    // or without arguments (`A: B<A>, B: A<B>`). The receiver stays untyped.
    let source = r#"
pub trait Driver {
    fn written(&mut self);
}
pub fn bare<T: U, U: T>(value: &T) {
    value.written();
}
pub fn argued<A: B<A>, B: A<B>>(value: &A) {
    value.written();
}
pub fn mixed<D: E + Driver, E: D>(value: &D) {
    value.written();
}
"#;
    let contributions = scan_fixture("cyclic-bounds", &[("src/lib.rs", source)]);

    assert!(method_calls(&contributions, "rust:function:crate::bare").is_empty());
    assert!(method_calls(&contributions, "rust:function:crate::argued").is_empty());
    assert_eq!(
        vec![("rust:method:crate::Driver::written".to_owned(), true)],
        method_calls(&contributions, "rust:function:crate::mixed")
    );
}

#[test]
fn a_parameter_of_enum_type_taken_by_value_is_typed() {
    let source = r#"
#[derive(Clone, Copy)]
pub enum ErrorCode { Stale, Large }
pub struct ErrorPolicy;
impl ErrorCode {
    pub fn policy(self) -> ErrorPolicy { ErrorPolicy }
}
pub struct Failure;
impl Failure {
    pub fn new(code: ErrorCode, message: String) -> Self {
        let _policy = code.policy();
        let _ = message;
        Failure
    }
}
"#;
    let contributions = scan_fixture("enum-param", &[("src/lib.rs", source)]);

    assert_eq!(
        vec!["rust:method:crate::ErrorCode::policy".to_owned()],
        method_targets(&contributions, "rust:method:crate::Failure::new")
    );
}

#[test]
fn an_option_field_taken_through_as_ref_and_unwrap_holds_its_type() {
    let source = r#"
pub struct CommandProvider;
impl CommandProvider {
    pub fn invoke(&mut self) -> u8 { 0 }
    pub fn validate_original_baseline(&self, _: u8) -> bool { true }
}
pub struct Owners { pub provider: Option<CommandProvider> }
pub fn run(owners: &mut Owners) -> bool {
    let receipt = owners.provider.as_mut().unwrap().invoke();
    owners
        .provider
        .as_ref()
        .unwrap()
        .validate_original_baseline(receipt)
}
"#;
    let contributions = scan_fixture("option-field", &[("src/lib.rs", source)]);

    assert_eq!(
        vec![
            "rust:method:crate::CommandProvider::invoke".to_owned(),
            "rust:method:crate::CommandProvider::validate_original_baseline".to_owned()
        ],
        method_targets(&contributions, "rust:function:crate::run")
    );
}

#[test]
fn a_closure_handed_to_an_option_predicate_takes_what_the_option_holds() {
    // `self.desktop.as_ref().is_none_or(|d| d.forward_active())`
    let source = r#"
pub struct DesktopHooks { forward: bool }
impl DesktopHooks {
    pub fn forward_active(&self) -> bool { self.forward }
    pub fn other(&self) -> bool { self.forward }
}
pub struct Driver { desktop: Option<DesktopHooks> }
impl Driver {
    pub fn active(&self) -> bool {
        self.desktop.as_ref().is_none_or(|d| d.forward_active())
            && self.desktop.as_ref().is_some_and(|d| d.other())
            && self.desktop.as_ref().map_or(true, |d| d.other())
    }
}
"#;
    let contributions = scan_fixture("option-predicate", &[("src/lib.rs", source)]);

    assert_eq!(
        vec![
            "rust:method:crate::DesktopHooks::forward_active".to_owned(),
            "rust:method:crate::DesktopHooks::other".to_owned(),
            "rust:method:crate::DesktopHooks::other".to_owned()
        ],
        method_targets(&contributions, "rust:method:crate::Driver::active")
    );
}

#[test]
fn a_result_combinator_before_the_question_mark_keeps_the_ok_type() {
    // `CursorRecord::evidence(..) -> Result<Self, ErrorCode>`, then
    // `.map_err(error)?`: the binding is a `CursorRecord`.
    let source = r#"
pub struct ErrorCode;
pub struct QueryError;
fn error(_: ErrorCode) -> QueryError { QueryError }
pub struct CursorRecord;
impl CursorRecord {
    pub fn evidence(_: u8) -> Result<Self, ErrorCode> { Ok(CursorRecord) }
    pub fn change_token(&self) -> u8 { 0 }
    pub fn revision(&self) -> u8 { 0 }
    pub fn found(&self) -> u8 { 0 }
}
pub fn run(found: Option<CursorRecord>) -> Result<u8, QueryError> {
    let cursor = CursorRecord::evidence(1).map_err(error)?;
    let other = found.ok_or(QueryError)?;
    let third = CursorRecord::evidence(2).ok().ok_or_else(|| QueryError)?;
    Ok(cursor.change_token() + other.revision() + third.found())
}
"#;
    let contributions = scan_fixture("result-chain", &[("src/lib.rs", source)]);
    let mut targets: Vec<String> = method_targets(&contributions, "rust:function:crate::run")
        .into_iter()
        .filter(|target| !target.ends_with("::evidence"))
        .collect();
    targets.dedup();

    assert_eq!(
        vec![
            "rust:method:crate::CursorRecord::change_token".to_owned(),
            "rust:method:crate::CursorRecord::found".to_owned(),
            "rust:method:crate::CursorRecord::revision".to_owned()
        ],
        targets
    );
}

#[test]
fn a_once_cell_field_receives_as_what_get_or_init_hands_back() {
    // `self.local.get_or_init(Rivals::of).local_rival(..)`: a `OnceCell<T>`
    // or `OnceLock<T>` hands its `get_or_init` caller a `&T`, so the call is
    // `T`'s. The cell's own methods (`get`, `set`) are not `T`'s.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\npub mod c;\n"),
        (
            "src/b.rs",
            "pub struct Rivals;\nimpl Rivals {\n    pub fn of() -> Self {\n        Rivals\n    }\n    pub fn local_rival(&self) -> bool {\n        true\n    }\n    pub fn shared_rival(&self) -> bool {\n        true\n    }\n    pub fn get(&self) {}\n}\n",
        ),
        (
            "src/a.rs",
            "use std::cell::OnceCell;\nuse crate::b::Rivals;\npub struct Lazy {\n    pub(crate) local: OnceCell<Rivals>,\n    pub(crate) shared: std::sync::OnceLock<Rivals>,\n}\n",
        ),
        (
            "src/c.rs",
            "use crate::a::Lazy;\nuse crate::b::Rivals;\nimpl Lazy {\n    pub fn rival(&self) -> bool {\n        let _ = self.local.get();\n        self.local.get_or_init(Rivals::of).local_rival()\n            || self.shared.get_or_init(|| Rivals::of()).shared_rival()\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("once-cell-get-or-init", &files);
    let calls = method_calls(&contributions, "rust:method:crate::a::Lazy::rival");

    for method in ["local_rival", "shared_rival"] {
        let target = format!("rust:method:crate::b::Rivals::{method}");
        assert!(
            calls.contains(&(target.clone(), true)),
            "{target} in {calls:?}"
        );
    }
    // The cell's own `get` is not `Rivals::get`.
    assert!(
        !calls
            .iter()
            .any(|(target, _)| target.ends_with("Rivals::get")),
        "{calls:?}"
    );
}

#[test]
fn a_closure_takes_the_types_its_callees_fn_bound_declares() {
    // `self.walk_member_fn(.., |this, canonical| this.record(..))`: the
    // parameter is declared `impl FnOnce(&mut Self, &str)`, so `this` is the
    // impl's type. The same holds for a `F: Fn(..)` bound, inline or in a
    // `where` clause, for `&dyn Fn(..)`, and across files.
    let files = [
        ("src/lib.rs", "pub mod walk;\npub mod run;\n"),
        (
            "src/walk.rs",
            "pub struct Item;\nimpl Item {\n    pub fn named(&self) {}\n    pub fn dyn_named(&self) {}\n}\npub struct Walk;\nimpl Walk {\n    pub fn record(&mut self) {}\n    pub fn seen(&self) {}\n    pub fn each(&mut self, annotate: impl FnOnce(&mut Self, &str)) {\n        annotate(self, \"x\");\n    }\n    pub fn visit<F>(&self, item: &Item, f: F)\n    where\n        F: Fn(&Item),\n    {\n        f(item);\n    }\n    pub fn dynamic(&self, item: &Item, f: &dyn Fn(&Item)) {\n        f(item);\n    }\n    pub fn own(&mut self) {\n        self.each(|this, name| {\n            this.record();\n            name.len();\n        });\n    }\n}\npub fn over<F: FnMut(&Walk, &Item)>(mut f: F) {\n    f(&Walk, &Item);\n}\n",
        ),
        (
            "src/run.rs",
            "use crate::walk::{over, Item, Walk};\npub fn run(walk: &mut Walk, item: &Item) {\n    walk.each(|this, _| this.record());\n    walk.visit(item, |seen| seen.named());\n    walk.dynamic(item, &|seen| seen.dyn_named());\n    over(|w, i| {\n        w.seen();\n        i.named();\n    });\n}\n",
        ),
    ];
    let contributions = scan_fixture("closure-bound-params", &files);

    let own = method_calls(&contributions, "rust:method:crate::walk::Walk::own");
    let record = "rust:method:crate::walk::Walk::record".to_owned();
    assert!(own.contains(&(record.clone(), true)), "{own:?}");
    // `name` is a `&str`: no type of this crate.
    assert!(
        !own.iter().any(|(target, _)| target.ends_with("::len")),
        "{own:?}"
    );

    let run = method_calls(&contributions, "rust:function:crate::run::run");
    for target in [
        record,
        "rust:method:crate::walk::Item::named".to_owned(),
        "rust:method:crate::walk::Item::dyn_named".to_owned(),
        "rust:method:crate::walk::Walk::seen".to_owned(),
    ] {
        assert!(run.contains(&(target.clone(), true)), "{target} in {run:?}");
    }
}

#[test]
fn a_tuple_element_receives_as_the_type_its_declaration_states() {
    // `for (_, (key, shadows)) in names.iter().zip(&keyed)` over a
    // `Vec<(String, Shadows)>`: each element of a tuple is typed when the
    // collection's declaration states it, through `zip`, `enumerate`, a
    // closure, `let` and a slice of tuples.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\n"),
        (
            "src/b.rs",
            "pub struct Shadows;\nimpl Shadows {\n    pub fn zipped(&self) {}\n    pub fn counted(&self) {}\n    pub fn sliced(&self) {}\n    pub fn bound(&self) {}\n    pub fn closed(&self) {}\n    pub fn len(&self) {}\n}\n",
        ),
        (
            "src/a.rs",
            "use crate::b::Shadows;\npub fn go(names: Vec<String>, keyed: Vec<(String, Shadows)>, pairs: &[(u8, Shadows)]) {\n    for (_, (key, shadows)) in names.iter().zip(&keyed) {\n        shadows.zipped();\n        key.len();\n    }\n    for (index, (_, shadows)) in keyed.iter().enumerate() {\n        shadows.counted();\n        index.len();\n    }\n    for (_, shadows) in pairs {\n        shadows.sliced();\n    }\n    let (_, first) = &keyed[0];\n    first.bound();\n    keyed.iter().for_each(|(_, shadows)| shadows.closed());\n    for (a, b, c) in pairs {\n        c.len();\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("tuple-element-receivers", &files);
    let calls = method_calls(&contributions, "rust:function:crate::a::go");

    for method in ["zipped", "counted", "sliced", "bound", "closed"] {
        let target = format!("rust:method:crate::b::Shadows::{method}");
        assert!(
            calls.contains(&(target.clone(), true)),
            "{target} in {calls:?}"
        );
    }
    // A `String`, an index and a pattern of another arity are no `Shadows`.
    assert!(
        !calls.iter().any(|(target, _)| target.ends_with("::len")),
        "{calls:?}"
    );
}

#[test]
fn a_closure_stays_untyped_where_its_callee_states_no_one_type() {
    // Two `cfg` variants of `each` whose closures take different types, a
    // parameter bounded by no `Fn` trait, and a `Fn` input the walk cannot
    // name leave the closure's parameter untyped: no edge is guessed.
    let files = [
        ("src/lib.rs", "pub mod walk;\n"),
        (
            "src/walk.rs",
            "pub struct Item;\nimpl Item {\n    pub fn named(&self) {}\n}\npub struct Other;\nimpl Other {\n    pub fn named(&self) {}\n}\npub struct Walk;\nimpl Walk {\n    #[cfg(unix)]\n    pub fn each(&self, f: impl Fn(&Item)) {}\n    #[cfg(windows)]\n    pub fn each(&self, f: impl Fn(&Other)) {}\n    pub fn plain<T>(&self, f: T) {}\n    pub fn foreign(&self, f: impl Fn(&str)) {}\n    pub fn run(&self) {\n        self.each(|seen| seen.named());\n        self.plain(|seen: &Item| seen.named());\n        self.plain(|unseen| unseen.named());\n        self.foreign(|text| text.named());\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("closure-bound-silence", &files);
    let calls = method_calls(&contributions, "rust:method:crate::walk::Walk::run");
    let named: Vec<&(String, bool)> = calls
        .iter()
        .filter(|(target, _)| target.ends_with("::named"))
        .collect();

    // Only the parameter whose type is written is typed.
    assert_eq!(
        vec![&("rust:method:crate::walk::Item::named".to_owned(), true)],
        named,
        "{calls:?}"
    );
}

#[test]
fn a_closure_stays_untyped_where_cfg_files_declare_its_callee_apart() {
    // `each` is declared in two `cfg`-gated files, one taking `Fn(&Item)`,
    // the other `Fn(&str)`: in the second configuration `x` is a `&str`, so
    // neither type is the closure's.
    let files = [
        (
            "src/lib.rs",
            "pub mod a;\n#[cfg(unix)]\npub mod u;\n#[cfg(windows)]\npub mod w;\npub mod r;\n",
        ),
        (
            "src/a.rs",
            "pub struct Item;\nimpl Item {\n    pub fn named(&self) {}\n}\npub struct Walk;\n",
        ),
        (
            "src/u.rs",
            "use crate::a::{Item, Walk};\nimpl Walk {\n    pub fn each(&self, f: impl Fn(&Item)) {}\n}\n",
        ),
        (
            "src/w.rs",
            "use crate::a::Walk;\nimpl Walk {\n    pub fn each(&self, f: impl Fn(&str)) {}\n}\n",
        ),
        (
            "src/r.rs",
            "use crate::a::Walk;\npub fn run(w: &Walk) {\n    w.each(|x| x.named());\n}\n",
        ),
    ];
    let contributions = scan_fixture("closure-bound-cfg-files", &files);
    let calls = method_calls(&contributions, "rust:function:crate::r::run");

    assert!(
        !calls.iter().any(|(target, _)| target.ends_with("::named")),
        "{calls:?}"
    );
}

#[test]
fn a_project_type_named_once_cell_keeps_its_own_methods() {
    // A `OnceCell<T>` the project declares is no standard cell: its
    // `get_or_init` returns what it declares, not the `T`.
    let files = [
        ("src/lib.rs", "pub mod a;\n"),
        (
            "src/a.rs",
            "pub struct Item;\nimpl Item {\n    pub fn named(&self) {}\n}\npub struct OnceCell<T>(Option<T>);\nimpl<T> OnceCell<T> {\n    pub fn get_or_init(&self, f: impl Fn() -> T) -> u8 {\n        0\n    }\n    pub fn own(&self) {}\n}\npub struct Holder {\n    cell: OnceCell<Item>,\n}\nimpl Holder {\n    pub fn run(&self) {\n        self.cell.get_or_init(|| Item).named();\n        self.cell.own();\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("project-once-cell", &files);
    let calls = method_calls(&contributions, "rust:method:crate::a::Holder::run");

    assert!(
        calls.contains(&("rust:method:crate::a::OnceCell::own".to_owned(), true)),
        "{calls:?}"
    );
    assert!(
        !calls
            .iter()
            .any(|(target, _)| target == "rust:method:crate::a::Item::named"),
        "{calls:?}"
    );
}

#[test]
fn a_tuple_pattern_of_another_length_binds_no_element() {
    // `(a, .., c)` over a 4-tuple: by position `c` would be the second
    // element, a `Shadows`, but it is the fourth, a `String`.
    let files = [
        ("src/lib.rs", "pub mod a;\npub mod b;\n"),
        (
            "src/b.rs",
            "pub struct Shadows;\nimpl Shadows {\n    pub fn first(&self) {}\n    pub fn last(&self) {}\n}\n",
        ),
        (
            "src/a.rs",
            "use crate::b::Shadows;\npub fn go(rows: Vec<(Shadows, Shadows, Shadows, String)>) {\n    for (a, .., c) in rows {\n        a.first();\n        c.last();\n    }\n}\n",
        ),
    ];
    let contributions = scan_fixture("tuple-rest-arity", &files);
    let calls = method_calls(&contributions, "rust:function:crate::a::go");

    assert!(
        !calls.iter().any(|(target, _)| target.ends_with("::last")),
        "{calls:?}"
    );
}
