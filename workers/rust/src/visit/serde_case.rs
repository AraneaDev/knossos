//! serde's `rename_all` rules, ported from serde_derive 1.0.229
//! (`src/internals/case.rs`, `RenameRule::from_str`, `apply_to_field` and
//! `apply_to_variant`; the variants there end in `Case`), so a field list
//! names the keys serde reads.
//!
//! Also how a `rename` or `rename_all` attribute's names are read, as
//! serde_derive's `get_renames` reads them.
//!
//! A rule serde's derive would panic on (camelCase of a name whose first
//! letter, after PascalCase for a field, is missing or not ASCII) yields
//! nothing: such a type does not compile, and its list stays open.

/// One of serde's eight `rename_all` rules.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum RenameRule {
    /// `lowercase`.
    Lower,
    /// `UPPERCASE`.
    Upper,
    /// `PascalCase`.
    Pascal,
    /// `camelCase`.
    Camel,
    /// `snake_case`.
    Snake,
    /// `SCREAMING_SNAKE_CASE`.
    ScreamingSnake,
    /// `kebab-case`.
    Kebab,
    /// `SCREAMING-KEBAB-CASE`.
    ScreamingKebab,
}

/// The rule strings serde accepts, as `RENAME_RULES` lists them.
const RULES: [(&str, RenameRule); 8] = [
    ("lowercase", RenameRule::Lower),
    ("UPPERCASE", RenameRule::Upper),
    ("PascalCase", RenameRule::Pascal),
    ("camelCase", RenameRule::Camel),
    ("snake_case", RenameRule::Snake),
    ("SCREAMING_SNAKE_CASE", RenameRule::ScreamingSnake),
    ("kebab-case", RenameRule::Kebab),
    ("SCREAMING-KEBAB-CASE", RenameRule::ScreamingKebab),
];

impl RenameRule {
    /// The rule a `rename_all` string names; none for any other string,
    /// which serde rejects.
    pub(super) fn named(text: &str) -> Option<Self> {
        RULES
            .iter()
            .find(|(name, _)| *name == text)
            .map(|(_, rule)| *rule)
    }

    /// The key serde reads for a field named `field` (its identifier
    /// without `r#`).
    pub(super) fn apply_to_field(self, field: &str) -> Option<String> {
        Some(match self {
            Self::Lower | Self::Snake => field.to_owned(),
            Self::Upper | Self::ScreamingSnake => field.to_ascii_uppercase(),
            Self::Pascal => pascal_field(field),
            Self::Camel => lower_first(&pascal_field(field))?,
            Self::Kebab => field.replace('_', "-"),
            Self::ScreamingKebab => field.to_ascii_uppercase().replace('_', "-"),
        })
    }

    /// The name serde reads for a variant named `variant`.
    pub(super) fn apply_to_variant(self, variant: &str) -> Option<String> {
        Some(match self {
            Self::Pascal => variant.to_owned(),
            Self::Lower => variant.to_ascii_lowercase(),
            Self::Upper => variant.to_ascii_uppercase(),
            Self::Camel => lower_first(variant)?,
            Self::Snake => snake_variant(variant),
            Self::ScreamingSnake => snake_variant(variant).to_ascii_uppercase(),
            Self::Kebab => snake_variant(variant).replace('_', "-"),
            Self::ScreamingKebab => snake_variant(variant)
                .to_ascii_uppercase()
                .replace('_', "-"),
        })
    }
}

/// serde's PascalCase of a field: each `_` dropped, the letter after it
/// (and the first) ASCII-uppercased.
fn pascal_field(field: &str) -> String {
    let mut pascal = String::new();
    let mut capitalize = true;
    for ch in field.chars() {
        if ch == '_' {
            capitalize = true;
        } else if capitalize {
            pascal.push(ch.to_ascii_uppercase());
            capitalize = false;
        } else {
            pascal.push(ch);
        }
    }
    pascal
}

/// serde's snake_case of a variant: a `_` before each uppercase letter but
/// the first, every letter ASCII-lowercased.
fn snake_variant(variant: &str) -> String {
    let mut snake = String::new();
    for (i, ch) in variant.char_indices() {
        if i > 0 && ch.is_uppercase() {
            snake.push('_');
        }
        snake.push(ch.to_ascii_lowercase());
    }
    snake
}

/// serde's `name[..1].to_ascii_lowercase() + &name[1..]`; none where that
/// slice panics (an empty name, or a first letter that is not ASCII).
fn lower_first(name: &str) -> Option<String> {
    let first = name.chars().next().filter(char::is_ascii)?;
    Some(first.to_ascii_lowercase().to_string() + &name[1..])
}

/// The string a `rename` or `rename_all` gives for deserialising, as
/// serde_derive's `get_renames` reads it: that of `key = "x"`, or of
/// `deserialize = "x"` in `key(serialize = "y", deserialize = "x")`; none
/// when only `serialize` is given. Any other form, a second `serialize` or
/// `deserialize` (serde takes a second as an alias) and a value that is not
/// a plain string literal fail, and open.
pub(super) fn deserialize_name(nested: &syn::meta::ParseNestedMeta) -> syn::Result<Option<String>> {
    if nested.input.peek(syn::Token![=]) {
        return string(nested).map(Some);
    }
    let (mut serialize, mut deserialize) = (None, None);
    nested.parse_nested_meta(|inner| {
        let slot = if inner.path.is_ident("serialize") {
            &mut serialize
        } else if inner.path.is_ident("deserialize") {
            &mut deserialize
        } else {
            return Err(inner.error("not a serde rename"));
        };
        if slot.replace(string(&inner)?).is_some() {
            return Err(inner.error("a second serde rename"));
        }
        Ok(())
    })?;
    Ok(deserialize)
}

/// The value of `key = "x"`, a string literal without a suffix, through
/// any invisible groups (serde_derive's `get_lit_str2`).
fn string(meta: &syn::meta::ParseNestedMeta) -> syn::Result<String> {
    let expr: syn::Expr = meta.value()?.parse()?;
    let mut value = &expr;
    while let syn::Expr::Group(group) = value {
        value = &group.expr;
    }
    match value {
        syn::Expr::Lit(syn::ExprLit {
            lit: syn::Lit::Str(lit),
            ..
        }) if lit.suffix().is_empty() => Ok(lit.value()),
        _ => Err(meta.error("not a string literal")),
    }
}
