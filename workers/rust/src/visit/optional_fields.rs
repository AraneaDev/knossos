//! Which field types serde reads a missing key of as `None`, for the field
//! lists of [`super::field_facts`]: an `Option` (or a pointer to one), a
//! `type` alias the file declares of one, or a bare type parameter.

use std::collections::BTreeSet;

use syn::Item;

use crate::resolve::ident_name;

/// Every `type` alias in `items`, inline modules included, by its name.
pub(super) fn type_aliases<'i>(items: &'i [Item], found: &mut Vec<(String, &'i syn::Type)>) {
    for item in items {
        match item {
            Item::Type(alias) => found.push((ident_name(&alias.ident), &alias.ty)),
            Item::Mod(node) => {
                if let Some((_, inner)) = &node.content {
                    type_aliases(inner, found);
                }
            }
            _ => {}
        }
    }
}

/// The names of the `aliases` that name an `Option` (see [`is_option`]),
/// directly or through another of them (`type Maybe<T> = Option<T>;`):
/// serde reads a missing key of one as `None` (G6-08e). By name alone, so
/// an alias in any of the file's modules counts, which only ever makes a
/// field not required. An alias in another file is not seen.
pub(super) fn optional_aliases(aliases: &[(String, &syn::Type)]) -> BTreeSet<String> {
    let mut optional = BTreeSet::new();
    loop {
        let more: Vec<&String> = aliases
            .iter()
            .filter(|(name, ty)| {
                !optional.contains(name) && (is_option(ty) || names_alias(ty, &optional))
            })
            .map(|(name, _)| name)
            .collect();
        if more.is_empty() {
            return optional;
        }
        optional.extend(more.into_iter().cloned());
    }
}

/// Whether a type's path ends in one of `aliases`.
pub(super) fn names_alias(ty: &syn::Type, aliases: &BTreeSet<String>) -> bool {
    let syn::Type::Path(path) = strip(ty) else {
        return false;
    };
    path.qself.is_none()
        && path
            .path
            .segments
            .last()
            .is_some_and(|last| aliases.contains(&ident_name(&last.ident)))
}

/// Whether a type is `Option<_>`, bare or as `std::option::Option` or
/// `core::option::Option`, or a `Box`, `Rc` or `Arc` of one: serde reads a
/// missing key as `None`, and those pointers hand the read on.
pub(super) fn is_option(ty: &syn::Type) -> bool {
    let syn::Type::Path(path) = strip(ty) else {
        return false;
    };
    let segments: Vec<String> = path
        .path
        .segments
        .iter()
        .map(|segment| ident_name(&segment.ident))
        .collect();
    let Some(syn::PathArguments::AngleBracketed(arguments)) =
        path.path.segments.last().map(|segment| &segment.arguments)
    else {
        return false;
    };
    let spelled = match segments.as_slice() {
        [option] => option == "Option",
        [root, module, option] => {
            matches!(root.as_str(), "std" | "core") && module == "option" && option == "Option"
        }
        _ => false,
    };
    let pointer = segments
        .last()
        .is_some_and(|last| matches!(last.as_str(), "Box" | "Rc" | "Arc"));
    let pointee = match arguments.args.first() {
        Some(syn::GenericArgument::Type(inner)) if arguments.args.len() == 1 => Some(inner),
        _ => None,
    };
    path.qself.is_none() && (spelled || (pointer && pointee.is_some_and(is_option)))
}

/// Whether a type is one of the struct's own type parameters, bare: an
/// `Option` for some uses of the struct.
pub(super) fn is_param(ty: &syn::Type, params: &BTreeSet<String>) -> bool {
    let syn::Type::Path(path) = strip(ty) else {
        return false;
    };
    path.qself.is_none()
        && path
            .path
            .get_ident()
            .is_some_and(|ident| params.contains(&ident_name(ident)))
}

/// A type without the parentheses or invisible groups around it.
fn strip(ty: &syn::Type) -> &syn::Type {
    match ty {
        syn::Type::Paren(inner) => strip(&inner.elem),
        syn::Type::Group(inner) => strip(&inner.elem),
        other => other,
    }
}
