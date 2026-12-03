//! Scanning tests for the keys serde renames: a field's or variant's
//! `rename` and a container's `rename_all`, computed as serde computes them
//! (goldens from serde's own derive), and every form the worker cannot
//! compute, which keeps the list open.

mod common;

use common::*;
use serde_json::{json, Value};

/// The attributes of the class node `crate::<name>` in a scan of `source`
/// as `src/lib.rs`.
fn class(name: &str, source: &str) -> Value {
    // A root of its own per scan: tests run at once, several on one name.
    static SCANS: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);
    let scan = SCANS.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
    let contributions = scan_fixture(&format!("renames-{name}-{scan}"), &[("src/lib.rs", source)]);
    nodes_of(&contributions, "class")[&format!("crate::{name}")]["attributes"].clone()
}

/// Each listed field's name with its `required`.
fn required(attributes: &Value) -> Vec<(String, bool)> {
    attributes["fields"]
        .as_array()
        .unwrap()
        .iter()
        .map(|field| {
            (
                field["name"].as_str().unwrap().to_owned(),
                field["required"].as_bool().unwrap(),
            )
        })
        .collect()
}

#[test]
fn a_camel_case_rename_all_sends_the_camel_case_key() {
    let source = "#[derive(Deserialize)]\n#[serde(rename_all = \"camelCase\")]\npub struct User {\n    foo_bar: u64,\n    id: u8,\n}\n";
    let attributes = class("User", source);

    assert_eq!(
        json!([
            {"name": "fooBar", "source_name": "foo_bar", "type": "u64", "required": true, "line": 4},
            {"name": "id", "type": "u8", "required": true, "line": 5},
        ]),
        attributes["fields"]
    );
    assert!(attributes.get("fields_open").is_none(), "{attributes}");
}

/// Each listed field's key, sorted.
fn names(attributes: &Value) -> std::collections::BTreeSet<String> {
    attributes["fields"]
        .as_array()
        .unwrap()
        .iter()
        .map(|field| field["name"].as_str().unwrap().to_owned())
        .collect()
}

/// The keys serde itself writes for a struct of `$fields` under
/// `rename_all = $rule` (both directions take the rule), and the source of
/// that struct deriving `Deserialize` for the worker to scan.
macro_rules! field_golden {
    ($rule:literal, $($fields:tt)*) => {{
        #[derive(serde::Serialize, Default)]
        #[serde(rename_all = $rule)]
        #[allow(non_snake_case, dead_code)]
        struct Golden { $($fields)* }
        let written = serde_json::to_value(Golden::default()).unwrap();
        let keys: std::collections::BTreeSet<String> = written.as_object().unwrap().keys().cloned().collect();
        let source = format!(
            "#[derive(Deserialize)]\n#[serde(rename_all = \"{}\")]\npub struct Golden {{ {} }}\n",
            $rule,
            stringify!($($fields)*)
        );
        (keys, source)
    }};
}

/// The strings serde itself writes for the unit variants `$variant` under
/// `rename_all = $rule`, and the source of that enum for the worker.
macro_rules! variant_golden {
    ($rule:literal, $($variant:ident),*) => {{
        #[derive(serde::Serialize)]
        #[serde(rename_all = $rule)]
        #[allow(non_camel_case_types, dead_code, clippy::upper_case_acronyms)]
        enum Golden { $($variant),* }
        let values: std::collections::BTreeSet<String> = [$(Golden::$variant),*]
            .iter()
            .map(|variant| serde_json::to_value(variant).unwrap().as_str().unwrap().to_owned())
            .collect();
        let source = format!(
            "#[derive(Deserialize)]\n#[serde(rename_all = \"{}\")]\npub enum Golden {{ {} }}\n",
            $rule,
            stringify!($($variant),*)
        );
        (values, source)
    }};
}

macro_rules! golden_rules {
    ($golden:ident, $($rest:tt)*) => {
        [
            $golden!("lowercase", $($rest)*),
            $golden!("UPPERCASE", $($rest)*),
            $golden!("PascalCase", $($rest)*),
            $golden!("camelCase", $($rest)*),
            $golden!("snake_case", $($rest)*),
            $golden!("SCREAMING_SNAKE_CASE", $($rest)*),
            $golden!("kebab-case", $($rest)*),
            $golden!("SCREAMING-KEBAB-CASE", $($rest)*),
        ]
    };
}

#[test]
fn every_rename_all_rule_names_a_field_as_serde_does() {
    // Digits, leading, doubled and trailing underscores, a capital, a raw identifier.
    let goldens = golden_rules!(
        field_golden,
        user_id: u8, _leading: u8, __double_lead: u8, trailing_: u8, a__b: u8,
        a1_b2: u8, x_2y: u8, http_url_9: u8, mixed_Case: u8, r#type: u8,
    );
    for (keys, source) in goldens {
        let attributes = class("Golden", &source);
        assert!(attributes.get("fields_open").is_none(), "{source}");
        assert_eq!(keys, names(&attributes), "{source}");
    }
}

#[test]
fn every_rename_all_rule_names_a_variant_as_serde_does() {
    let goldens = golden_rules!(
        variant_golden,
        Fast,
        HTTPServer,
        V2Beta,
        R2d2,
        lower,
        Under_Score,
        r#match
    );
    for (values, source) in goldens {
        let attributes = class("Golden", &source);
        let sent: std::collections::BTreeSet<String> = attributes["cases"]
            .as_array()
            .unwrap_or_else(|| panic!("{source}"))
            .iter()
            .map(|case| case["value"].as_str().unwrap().to_owned())
            .collect();
        assert_eq!(values, sent, "{source}");
    }
}

#[test]
fn a_field_rename_overrides_the_container_rule_for_deserialising() {
    let source =
        "#[derive(Deserialize)]\n#[serde(rename_all = \"camelCase\")]\npub struct User {\n    \
        #[serde(rename = \"ID\")]\n    user_id: u64,\n    \
        #[serde(rename(serialize = \"out\", deserialize = \"in\"))]\n    both_ways: u8,\n    \
        #[serde(rename(serialize = \"out_only\"))]\n    serialize_only: u8,\n    \
        #[serde(rename(deserialize = \"r#raw\"), default)]\n    r#loop: u8,\n}\n";
    let attributes = class("User", source);

    assert!(attributes.get("fields_open").is_none(), "{attributes}");
    let sent: Vec<(String, String)> = attributes["fields"]
        .as_array()
        .unwrap()
        .iter()
        .map(|field| {
            (
                field["name"].as_str().unwrap().to_owned(),
                field["source_name"].as_str().unwrap_or("").to_owned(),
            )
        })
        .collect();
    let expected = [
        ("ID", "user_id"),
        ("in", "both_ways"),
        ("r#raw", "loop"),
        ("serializeOnly", "serialize_only"),
    ];
    assert_eq!(
        expected
            .iter()
            .map(|(name, source)| ((*name).to_owned(), (*source).to_owned()))
            .collect::<Vec<_>>(),
        sent
    );
}

#[test]
fn a_serialize_only_rename_changes_no_key() {
    let sources = [
        "#[derive(Deserialize)]\npub struct User {\n    #[serde(rename(serialize = \"x\"))]\n    user_id: u64,\n}\n",
        "#[derive(Deserialize)]\n#[serde(rename_all(serialize = \"camelCase\"))]\npub struct User {\n    user_id: u64,\n}\n",
        "#[derive(Deserialize)]\n#[serde(rename_all(serialize = \"camelCase\", deserialize = \"snake_case\"))]\npub struct User {\n    user_id: u64,\n}\n",
    ];
    for source in sources {
        let attributes = class("User", source);
        assert!(attributes.get("fields_open").is_none(), "{source}");
        assert_eq!(
            json!([{"name": "user_id", "type": "u64", "required": true, "line": attributes["fields"][0]["line"]}]),
            attributes["fields"],
            "{source}"
        );
    }
}

#[test]
fn a_deserialize_only_rename_all_applies() {
    let source = "#[derive(Deserialize)]\n#[serde(rename_all(deserialize = \"kebab-case\"))]\npub struct User {\n    user_id: u64,\n}\n";

    assert_eq!(
        vec![("user-id".to_owned(), true)],
        required(&class("User", source))
    );
}

#[test]
fn a_rename_all_enum_and_a_renamed_variant_send_their_values() {
    let source = "#[derive(Deserialize)]\n#[serde(rename_all = \"snake_case\")]\npub enum Lane {\n    FastLane,\n    #[serde(rename = \"SLOW\")]\n    Slow,\n    #[serde(rename(serialize = \"b\"))]\n    Bus,\n}\n";
    let attributes = class("Lane", source);

    assert_eq!(
        json!([
            {"name": "Bus", "value": "bus"},
            {"name": "FastLane", "value": "fast_lane"},
            {"name": "Slow", "value": "SLOW"},
        ]),
        attributes["cases"]
    );
}

#[test]
fn a_rename_the_worker_cannot_compute_opens_the_list() {
    let containers = [
        "#[serde(rename_all = \"Snake_Case\")]",
        "#[serde(rename_all = \"camelcase\")]",
        "#[serde(rename_all(deserialize = \"train-case\"))]",
        "#[serde(rename_all = \"camelCase\", rename_all = \"snake_case\")]",
        "#[serde(rename_all = \"camelCase\")]\n#[serde(rename_all(deserialize = \"snake_case\"))]",
        "#[serde(rename_all(deserialize = \"camelCase\", deserialize = \"snake_case\"))]",
        "#[serde(rename_all(other = \"camelCase\"))]",
        "#[serde(rename_all = camelCase)]",
        "#[serde(rename_all = \"camelCase\"suffix)]",
        "#[serde(rename_all)]",
        "#[cfg_attr(feature = \"wire\", serde(rename_all = \"camelCase\"))]",
    ];
    for attribute in containers {
        let source = format!(
            "#[derive(Deserialize)]\n{attribute}\npub struct User {{\n    user_id: u64,\n}}\n"
        );
        assert_eq!(
            Some(&json!(true)),
            class("User", &source).get("fields_open"),
            "{attribute}"
        );
    }
    let fields = [
        "#[serde(rename = \"a\", rename = \"b\")]",
        "#[serde(rename = \"a\")]\n    #[serde(rename(deserialize = \"b\"))]",
        "#[serde(rename(deserialize = \"a\", deserialize = \"b\"))]",
        "#[serde(rename = 7)]",
        "#[serde(rename = \"name\")]",
        "#[cfg_attr(feature = \"wire\", serde(rename = \"userId\"))]",
    ];
    for attribute in fields {
        let source = format!(
            "#[derive(Deserialize)]\npub struct User {{\n    {attribute}\n    user_id: u64,\n    name: String,\n}}\n"
        );
        assert_eq!(
            Some(&json!(true)),
            class("User", &source).get("fields_open"),
            "{attribute}"
        );
    }
}

#[test]
fn a_camel_case_rule_serde_would_panic_on_opens_the_list() {
    let source = "#[derive(Deserialize)]\n#[serde(rename_all = \"camelCase\")]\npub struct User {\n    éclair: u64,\n}\n";

    assert_eq!(Some(&json!(true)), class("User", source).get("fields_open"));
}

#[test]
fn a_rename_in_the_cfg_attr_that_derives_deserialize_applies() {
    // The rename holds whenever the type deserialises at all.
    let source = "#[cfg_attr(feature = \"serde\", derive(serde::Serialize, serde::Deserialize), serde(rename_all = \"camelCase\"))]\npub struct User {\n    foo_bar: u64,\n}\n";
    let attributes = class("User", source);
    assert!(attributes.get("fields_open").is_none(), "{attributes}");
    assert_eq!(vec![("fooBar".to_owned(), true)], required(&attributes));

    let source = "#[derive(Debug)]\n#[cfg_attr(feature = \"serde\", derive(Deserialize), serde(rename_all = \"snake_case\"))]\npub enum Lane { FastLane, Slow }\n";
    assert_eq!(
        json!([
            {"name": "FastLane", "value": "fast_lane"},
            {"name": "Slow", "value": "slow"},
        ]),
        class("Lane", source)["cases"]
    );
}

#[test]
fn a_rename_under_another_condition_than_the_derive_opens() {
    let containers = [
        // The derive holds without the rename's condition.
        "#[derive(Deserialize)]\n#[cfg_attr(feature = \"wire\", serde(rename_all = \"camelCase\"))]",
        "#[cfg_attr(feature = \"a\", derive(Deserialize))]\n#[cfg_attr(feature = \"b\", serde(rename_all = \"camelCase\"))]",
        "#[derive(Deserialize)]\n#[cfg_attr(feature = \"wire\", derive(Deserialize), serde(rename_all = \"camelCase\"))]",
        "#[cfg_attr(feature = \"a\", derive(Deserialize))]\n#[cfg_attr(feature = \"b\", derive(Deserialize), serde(rename_all = \"camelCase\"))]",
        // A nested `cfg_attr` adds a condition the derive does not have.
        "#[cfg_attr(feature = \"a\", derive(Deserialize), cfg_attr(feature = \"b\", serde(rename_all = \"camelCase\")))]",
    ];
    for attribute in containers {
        let source = format!("{attribute}\npub struct User {{\n    user_id: u64,\n}}\n");
        assert_eq!(
            Some(&json!(true)),
            class("User", &source).get("fields_open"),
            "{attribute}"
        );
    }
    // A field's own `cfg_attr` never shares the container's derive.
    let source = "#[cfg_attr(feature = \"serde\", derive(Deserialize))]\npub struct User {\n    #[cfg_attr(feature = \"serde\", serde(rename = \"userId\"))]\n    user_id: u64,\n}\n";
    assert_eq!(Some(&json!(true)), class("User", source).get("fields_open"));
    // Nor does a variant's.
    let source = "#[cfg_attr(feature = \"serde\", derive(Deserialize))]\npub enum Lane { #[cfg_attr(feature = \"serde\", serde(rename = \"fast\"))] Fast, Slow }\n";
    assert!(class("Lane", source).get("cases").is_none());
}
