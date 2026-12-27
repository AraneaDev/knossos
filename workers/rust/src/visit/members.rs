//! What the fields and functions a file declares state: each field's type,
//! what each function returns, and the closures it takes. A member another
//! file declares is looked up in the declaration index.

use std::collections::BTreeMap;

use syn::Type;

use super::declarations::{ClosureInputs, FieldType};
use super::project::Globbed;
use super::types::{pointee, split_marks, Types, ALTERNATIVE_MARK, TUPLE_OPEN};
use crate::resolve::ident_name;

/// The members one file declares, by canonical path.
#[derive(Default)]
pub(super) struct Members {
    /// The field types of each struct this file declares, by struct then
    /// field name, so `self.walk.facts.edge()` resolves through the fields.
    pub(super) fields: BTreeMap<String, BTreeMap<String, FieldType>>,
    /// The type each function and method this file declares returns, as
    /// [`Walk::receiver_type`] states it, by canonical path: what a binding
    /// of a call's result holds (`let trie = sample_trie();`).
    pub(super) returns: super::declarations::FunctionReturns,
    /// The closure parameters of each function and method this file
    /// declares, by canonical path: what a closure handed to one is called
    /// with (see [`FunctionClosures`](super::declarations::FunctionClosures)).
    pub(super) closures: super::declarations::FunctionClosures,
}

impl Members {
    /// The declared type of `owner`'s field `field`: from this file when it
    /// declares the struct, else from the declaration index, which holds
    /// what the declaring file's own imports resolved it to. A type that
    /// file names only through its glob imports is resolved here, through
    /// the whole index (see [`Walk::through_globs`]).
    pub(super) fn field_type(&self, types: &Types<'_>, owner: &str, field: &str) -> Option<String> {
        let (declared, local) = match self.fields.get(owner) {
            Some(fields) => (fields.get(field)?.clone(), true),
            None => (
                types.names.project.declarations.field_type(owner, field)?,
                false,
            ),
        };
        match declared {
            FieldType::Resolved(target) if local => Some(target),
            FieldType::Resolved(declared) => {
                let (marks, held) = split_marks(&declared);
                // A tuple's elements are not placed one by one: it stays in
                // the file that declares it.
                if held.starts_with(TUPLE_OPEN) {
                    return None;
                }
                let placed: Option<Vec<String>> = held
                    .split(ALTERNATIVE_MARK)
                    .map(|held| {
                        types
                            .names
                            .project
                            .renamed(held.to_owned())
                            .map(|target| types.names.project.exported(target))
                    })
                    .collect();
                placed.map(|targets| {
                    format!("{marks}{}", targets.join(&ALTERNATIVE_MARK.to_string()))
                })
            }
            FieldType::Globbed {
                name,
                marks,
                sources,
            } => match types.names.project.through_globs(
                crate::resolve::parent_module(owner),
                &sources,
                &name,
            ) {
                Globbed::One(target) => Some(format!("{marks}{target}")),
                Globbed::Absent | Globbed::Ambiguous => None,
            },
            FieldType::Param(_) => None,
        }
    }

    /// The position among `owner`'s type parameters of the one its field
    /// `field` is declared as (see [`FieldType::Param`]), from this file or
    /// the declaration index.
    pub(super) fn field_param(&self, types: &Types<'_>, owner: &str, field: &str) -> Option<usize> {
        let declared = match self.fields.get(owner) {
            Some(fields) => fields.get(field)?.clone(),
            None => types.names.project.declarations.field_type(owner, field)?,
        };
        match declared {
            FieldType::Param(position) => Some(position),
            _ => None,
        }
    }

    /// The type the function or method at `callee` returns: from this file
    /// when it declares it, else from the declaration index, which holds
    /// what the declaring file's own imports resolved it to. A path a `use`
    /// re-exports (`report::open_existing` under `pub use store::open_existing;`)
    /// is looked up where the item is declared.
    pub(super) fn returned_type(&self, types: &Types<'_>, callee: &str) -> Option<String> {
        // A path this file declares answers for itself, ambiguous or not:
        // another file's return type at that path is not this one's.
        if let Some(local) = self.returns.get(callee) {
            return local.clone();
        }
        let declared = types
            .names
            .project
            .declarations
            .return_of(callee)
            .or_else(|| {
                let placed = types.names.project.exported(callee.to_owned());
                if placed == callee {
                    return None;
                }
                match self.returns.get(&placed) {
                    Some(local) => local.clone(),
                    None => types.names.project.declarations.return_of(&placed),
                }
            })?;
        types.placed(&declared)
    }

    /// Record the closure parameters of the function or method at
    /// `canonical` (see [`ClosureInputs`]), read under the signature's type
    /// parameters and with `Self` as the impl's type. One that states none
    /// is recorded too, empty, so that another declaration of the path (a
    /// `cfg` variant, here or in another file) that states some is seen to
    /// disagree. A second declaration at the same path, `declared` already,
    /// with other ones leaves the path taking no one closure.
    pub(super) fn record_closures(
        &mut self,
        types: &Types<'_>,
        container: &str,
        canonical: &str,
        signature: &syn::Signature,
        declared: bool,
    ) {
        let closures: ClosureInputs = signature
            .inputs
            .iter()
            .enumerate()
            .filter_map(|(position, input)| match input {
                syn::FnArg::Typed(typed) => {
                    Some((position, types.closure_bound(container, &typed.ty)?))
                }
                syn::FnArg::Receiver(_) => None,
            })
            .collect();
        let earlier = declared
            .then(|| self.closures.get(canonical).cloned())
            .flatten();
        let recorded = match earlier {
            Some(earlier) if earlier.as_ref() != Some(&closures) => None,
            _ => Some(closures),
        };
        self.closures.insert(canonical.to_owned(), recorded);
    }

    /// The closure parameters of the function or method at `callee`: from
    /// this file when it declares it, else from the declaration index, each
    /// type placed as this file names it (see [`Walk::placed`]). A path a
    /// `use` re-exports is looked up where the item is declared.
    pub(super) fn closure_inputs(&self, types: &Types<'_>, callee: &str) -> Option<ClosureInputs> {
        // A path this file declares answers for itself, closures or none.
        if self.returns.contains_key(callee) {
            return self.closures.get(callee)?.clone();
        }
        let placed = types.names.project.exported(callee.to_owned());
        let declared = match types.names.project.declarations.closures_of(callee) {
            Some(declared) => declared,
            None if placed == callee => return None,
            None if self.returns.contains_key(&placed) => {
                return self.closures.get(&placed)?.clone();
            }
            None => types.names.project.declarations.closures_of(&placed)?,
        };

        Some(
            declared
                .into_iter()
                .map(|(position, inputs)| {
                    let inputs = inputs
                        .iter()
                        .map(|input| input.as_deref().and_then(|input| types.placed(input)))
                        .collect();
                    (position, inputs)
                })
                .collect(),
        )
    }
}

impl Types<'_> {
    /// The inputs of the `Fn`, `FnMut` or `FnOnce` bound a parameter's type
    /// states, seen through `&` and `Box`: `impl Fn(..)`, `dyn Fn(..)`, or a
    /// type parameter bounded by one (`F: Fn(..)`, inline or in a `where`
    /// clause). None when none of its inputs names a type the walk can state.
    fn closure_bound(&self, container: &str, ty: &Type) -> Option<Vec<Option<String>>> {
        let bounds: Vec<&syn::Path> = match ty {
            Type::Reference(reference) => return self.closure_bound(container, &reference.elem),
            Type::Paren(inner) => return self.closure_bound(container, &inner.elem),
            Type::ImplTrait(implemented) => trait_bounds(&implemented.bounds),
            Type::TraitObject(object) => trait_bounds(&object.bounds),
            Type::Path(path) if path.qself.is_none() => {
                if let Some(inner) = pointee(&path.path) {
                    return self.closure_bound(container, inner);
                }
                let name = path.path.get_ident().map(ident_name)?;
                self.type_params.get(&name)?.iter().collect()
            }
            _ => return None,
        };
        let inputs = bounds.into_iter().find_map(|bound| {
            let last = bound.segments.last()?;
            let syn::PathArguments::Parenthesized(arguments) = &last.arguments else {
                return None;
            };
            matches!(ident_name(&last.ident).as_str(), "Fn" | "FnMut" | "FnOnce")
                .then_some(arguments)
        })?;
        let stated: Vec<Option<String>> = inputs
            .inputs
            .iter()
            .map(|input| self.receiver_type(container, &input.ty))
            .collect();

        stated.iter().any(Option::is_some).then_some(stated)
    }
}

/// The trait each bound of a `dyn` or `impl` type names.
fn trait_bounds(
    bounds: &syn::punctuated::Punctuated<syn::TypeParamBound, syn::Token![+]>,
) -> Vec<&syn::Path> {
    bounds
        .iter()
        .filter_map(|bound| match bound {
            syn::TypeParamBound::Trait(bound) => Some(&bound.path),
            _ => None,
        })
        .collect()
}
