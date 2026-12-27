//! Resolving the types a file writes to the canonical paths of the types
//! they name: an impl's self type, a receiver's type seen through
//! references and smart pointers, a struct field's declared type, and the
//! `type` aliases each of them may name.

use syn::Type;

use super::declarations::FieldType;
use super::project::Globbed;
use super::state::Walk;
use crate::resolve::{ident_name, is_primitive};

impl Walk<'_> {
    /// The declared type of `owner`'s field `field`: from this file when it
    /// declares the struct, else from the declaration index, which holds
    /// what the declaring file's own imports resolved it to. A type that
    /// file names only through its glob imports is resolved here, through
    /// the whole index (see [`Walk::through_globs`]).
    pub(super) fn field_type(&self, owner: &str, field: &str) -> Option<String> {
        let (declared, local) = match self.struct_fields.get(owner) {
            Some(fields) => (fields.get(field)?.clone(), true),
            None => (
                self.names.project.declarations.field_type(owner, field)?,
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
                        self.names
                            .project
                            .renamed(held.to_owned())
                            .map(|target| self.names.project.exported(target))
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
            } => match self.names.project.through_globs(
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
    pub(super) fn field_param(&self, owner: &str, field: &str) -> Option<usize> {
        let declared = match self.struct_fields.get(owner) {
            Some(fields) => fields.get(field)?.clone(),
            None => self.names.project.declarations.field_type(owner, field)?,
        };
        match declared {
            FieldType::Param(position) => Some(position),
            _ => None,
        }
    }

    /// The type each type argument of a written type names (`Context<'_,
    /// D, F>` under `D: Driver` gives the driver trait, then None), seen
    /// through `&` and parentheses, as [`Walk::receiver_type`] states each.
    pub(super) fn type_arguments(&self, container: &str, ty: &Type) -> Vec<Option<String>> {
        match ty {
            Type::Reference(reference) => self.type_arguments(container, &reference.elem),
            Type::Paren(inner) => self.type_arguments(container, &inner.elem),
            Type::Path(path) if path.qself.is_none() => {
                let Some(syn::PathArguments::AngleBracketed(arguments)) =
                    path.path.segments.last().map(|segment| &segment.arguments)
                else {
                    return Vec::new();
                };
                arguments
                    .args
                    .iter()
                    .filter_map(|argument| match argument {
                        syn::GenericArgument::Type(ty) => Some(self.receiver_type(container, ty)),
                        _ => None,
                    })
                    .collect()
            }
            _ => Vec::new(),
        }
    }

    /// The type the function or method at `callee` returns: from this file
    /// when it declares it, else from the declaration index, which holds
    /// what the declaring file's own imports resolved it to. A path a `use`
    /// re-exports (`report::open_existing` under `pub use store::open_existing;`)
    /// is looked up where the item is declared.
    pub(super) fn returned_type(&self, callee: &str) -> Option<String> {
        // A path this file declares answers for itself, ambiguous or not:
        // another file's return type at that path is not this one's.
        if let Some(local) = self.function_returns.get(callee) {
            return local.clone();
        }
        let declared = self
            .names
            .project
            .declarations
            .return_of(callee)
            .or_else(|| {
                let placed = self.names.project.exported(callee.to_owned());
                if placed == callee {
                    return None;
                }
                match self.function_returns.get(&placed) {
                    Some(local) => local.clone(),
                    None => self.names.project.declarations.return_of(&placed),
                }
            })?;
        self.placed(&declared)
    }

    /// A type another file states, as the index holds it, placed where this
    /// walk names it: through the `mod` declarations that move a module and
    /// the re-exports of the path. A tuple's elements are not placed one by
    /// one: it stays in the file that declares it.
    pub(super) fn placed(&self, declared: &str) -> Option<String> {
        let (marks, held) = split_marks(declared);
        if held.starts_with(TUPLE_OPEN) {
            return None;
        }

        self.names
            .project
            .renamed(held.to_owned())
            .map(|target| format!("{marks}{}", self.names.project.exported(target)))
    }

    /// The type a struct field declares, as [`Walk::receiver_type`] states
    /// it, or else, for a bare name nothing but this module's glob imports
    /// could bring in, that name and the globs' sources, to be resolved
    /// once every file is indexed.
    pub(super) fn declared_field_type(&self, container: &str, ty: &Type) -> Option<FieldType> {
        if let Some(target) = self.receiver_type(container, ty) {
            return Some(FieldType::Resolved(target));
        }
        let (name, marks) = self.glob_named(container, ty)?;
        let sources = self.names.glob_sources(container);

        (!sources.is_empty()).then_some(FieldType::Globbed {
            name,
            marks,
            sources,
        })
    }

    /// The bare name a receiver type holds, seen through what
    /// [`Walk::receiver_type`] sees through, with the marks it states for
    /// the pointers and collections holding it, when only the
    /// enclosing-module guess places that name: it is not a primitive,
    /// `Self`, imported, or declared in this file.
    fn glob_named(&self, container: &str, ty: &Type) -> Option<(String, String)> {
        match ty {
            Type::Reference(reference) => self.glob_named(container, &reference.elem),
            Type::Paren(inner) => self.glob_named(container, &inner.elem),
            Type::Array(array) => self
                .glob_named(container, &array.elem)
                .map(|(name, marks)| (name, format!("{ELEMENT_MARK}{marks}"))),
            Type::Slice(slice) => self
                .glob_named(container, &slice.elem)
                .map(|(name, marks)| (name, format!("{ELEMENT_MARK}{marks}"))),
            Type::Path(path) if path.qself.is_none() => match pointee(&path.path) {
                Some(inner) => self
                    .glob_named(container, inner)
                    .map(|(name, marks)| (name, pointed(&marks))),
                None if wrapped(&path.path).is_some() => self
                    .glob_named(container, wrapped(&path.path)?)
                    .map(|(name, marks)| (name, format!("{WRAP_MARK}{marks}"))),
                None if element(&path.path).is_some() => self
                    .glob_named(container, element(&path.path)?)
                    .map(|(name, marks)| (name, format!("{ELEMENT_MARK}{marks}"))),
                None => {
                    let path = &path.path;
                    if path.leading_colon.is_some() || path.segments.len() != 1 {
                        return None;
                    }
                    let name = ident_name(&path.segments[0].ident);
                    if is_primitive(&name) || name == "Self" || self.type_params.contains_key(&name)
                    {
                        return None;
                    }
                    match self.names.resolve_written(container, path)? {
                        (target, true) if !self.declares_type(&target) => {
                            Some((name, String::new()))
                        }
                        _ => None,
                    }
                }
            },
            _ => None,
        }
    }

    /// The canonical path of an `impl` block's self type, when it names one.
    ///
    /// Only a plain path is handled. `impl Trait for &T`, tuples, and slices name
    /// no declared type in this file, so attributing methods to them would invent
    /// a node. A path that does name a type is resolved through [`Walk::path_target`]
    /// like any other path — through `use`, `crate`/`self`/`super`, and the
    /// local-container fallback — rather than by keeping only its last segment.
    /// Keeping only the last segment previously collapsed a qualified self type
    /// such as `other::Engine` down to `crate::Engine`: a node that can genuinely
    /// exist under a different name in the same file, so the resulting edge would
    /// silently point at the wrong type instead of being dropped or resolved
    /// correctly.
    pub(super) fn type_path(&self, container: &str, ty: &Type) -> Option<String> {
        let Type::Path(path) = ty else {
            return None;
        };

        self.names.path_target(container, &path.path)
    }

    /// The canonical path of a type a receiver holds, seen through `&`,
    /// `&mut`, parentheses and the smart pointers that dereference to what
    /// they hold (`Box<T>`, `Rc<T>`, `Arc<T>`), or None for anything that is
    /// not a plain path. An array, a slice, a `Vec<T>` or a `VecDeque<T>` is
    /// marked as a collection of its element (see [`ELEMENT_MARK`]): its own
    /// methods are not `T`'s, but indexing it gives a `T`. An `Option<T>` or
    /// a `Result<T, _>`, however qualified or aliased by name
    /// (`anyhow::Result<T>`), is marked as wrapping `T` (see [`WRAP_MARK`]):
    /// `?`, `.unwrap()` or a `Some(x)` pattern gives the `T`. A tuple is
    /// its elements' types (see [`TUPLE_OPEN`]). Any other generic
    /// (`HashMap<K, V>`) is the type itself.
    pub(super) fn receiver_type(&self, container: &str, ty: &Type) -> Option<String> {
        match ty {
            Type::Tuple(tuple) => tuple_type(
                &tuple
                    .elems
                    .iter()
                    .map(|element| self.receiver_type(container, element))
                    .collect::<Vec<_>>(),
            ),
            Type::Reference(reference) => self.receiver_type(container, &reference.elem),
            Type::Paren(inner) => self.receiver_type(container, &inner.elem),
            Type::Array(array) => self
                .receiver_type(container, &array.elem)
                .map(|held| format!("{ELEMENT_MARK}{held}")),
            Type::Slice(slice) => self
                .receiver_type(container, &slice.elem)
                .map(|held| format!("{ELEMENT_MARK}{held}")),
            Type::Path(path) if path.qself.is_none() => match pointee(&path.path) {
                Some(inner) => self
                    .receiver_type(container, inner)
                    .map(|held| pointed(&held)),
                None if wrapped(&path.path).is_some() => self
                    .receiver_type(container, wrapped(&path.path)?)
                    .map(|held| format!("{WRAP_MARK}{held}")),
                // A `OnceCell` the project declares is no standard cell.
                None if cell(&path.path).is_some()
                    && !self.declared_type(container, &path.path) =>
                {
                    self.receiver_type(container, cell(&path.path)?)
                        .map(|held| format!("{WRAP_MARK}{held}"))
                }
                None => match element(&path.path) {
                    Some(inner) => self
                        .receiver_type(container, inner)
                        .map(|held| format!("{ELEMENT_MARK}{held}")),
                    None => self.stated_type(container, &path.path),
                },
            },
            // `&mut dyn Driver` and `impl Driver` hold some type of the
            // trait: a method called on one is the trait's, which its
            // implementations fulfil.
            Type::TraitObject(object) => self.bound_type(container, &object.bounds),
            Type::ImplTrait(implemented) => self.bound_type(container, &implemented.bounds),
            _ => None,
        }
    }

    /// The trait the first trait bound of a `dyn` or `impl` type names, when
    /// something vouches for it.
    fn bound_type(
        &self,
        container: &str,
        bounds: &syn::punctuated::Punctuated<syn::TypeParamBound, syn::Token![+]>,
    ) -> Option<String> {
        bounds.iter().find_map(|bound| match bound {
            syn::TypeParamBound::Trait(bound) => self.stated_type(container, &bound.path),
            _ => None,
        })
    }

    /// The canonical path of the type a path names, when something vouches
    /// for it: rooted, imported, or declared where it could be named. A lone
    /// name only the enclosing-module guess places (`Vec`, `Option`, `char`,
    /// `String`) names no type of this crate, so it gives none.
    pub(super) fn stated_type(&self, container: &str, path: &syn::Path) -> Option<String> {
        // A primitive is never a type of this crate, whatever a module
        // declares by that name in the value namespace (`fn char()`), and a
        // generic type parameter in scope shadows any type of its name.
        if path.leading_colon.is_none() && path.segments.len() == 1 {
            let name = ident_name(&path.segments[0].ident);
            if is_primitive(&name) {
                return None;
            }
            // `D` of `fn run<D: Driver>(d: &mut D)` is some type of `Driver`:
            // a method called on it is the trait's, which its implementations
            // fulfil. Only a trait of this project counts (`Send + Driver`):
            // a dependency's bound leaves the receiver as untyped as before.
            // A bound naming a type parameter (`T: U, U: T`, which parses
            // though it does not compile) is not followed: it could lead
            // back here.
            if let Some(bounds) = self.type_params.get(&name) {
                return bounds
                    .iter()
                    .filter(|bound| {
                        bound.leading_colon.is_some()
                            || bound.segments.len() != 1
                            || !self
                                .type_params
                                .contains_key(&ident_name(&bound.segments[0].ident))
                    })
                    .filter_map(|bound| self.stated_type(container, bound))
                    .find(|bound| self.names.project.in_project(bound));
            }
        }
        // `Self` is the impl's type, however `resolve_path` flags it for calls.
        let is_self = path.is_ident("Self");
        let target = match self.names.resolve_path(container, path)? {
            (target, true)
                if path.segments.len() == 1
                    && !is_self
                    && !self.declares_type(&target)
                    && !self.type_aliases.contains_key(&target) =>
            {
                return None;
            }
            (target, _) => target,
        };
        Some(self.through_aliases(target))
    }

    /// The type `target` names when it is an alias: one this file declares
    /// (a module's `type`, an impl's associated type), or one another file
    /// declares, as the index holds it, followed through any alias it names in
    /// turn. Every alias is resolved when it is collected, so this only looks
    /// paths up. A file that does not compile can alias in a circle; past a
    /// few hops the alias reached is the answer.
    pub(super) fn through_aliases(&self, target: String) -> String {
        let mut current = target;
        for _ in 0..MAX_ALIAS_HOPS {
            if !split_marks(&current).0.is_empty() {
                break;
            }
            let next = match self.type_aliases.get(&current) {
                Some(local) => local.clone(),
                None => match self.names.project.declarations.alias_of(&current) {
                    Some(indexed) if indexed.starts_with(TUPLE_OPEN) => break,
                    Some(indexed) if !split_marks(&indexed).0.is_empty() => indexed,
                    Some(indexed) => match self.names.project.renamed(indexed) {
                        Some(placed) => self.names.project.exported(placed),
                        None => break,
                    },
                    None => break,
                },
            };
            current = next;
        }
        current
    }

    /// Whether a type path names a type some file of the project declares,
    /// as [`Walk::stated_type`] places it.
    fn declared_type(&self, container: &str, path: &syn::Path) -> bool {
        self.stated_type(container, path).is_some_and(|target| {
            self.declares_type(&target) || self.names.project.declarations.get(&target).is_some()
        })
    }

    /// Whether this file declares `target`, or declares members of it in an
    /// `impl` block: `impl ErrorCode { .. }` beside `named_enum!(ErrorCode
    /// { .. })` places a type a macro declares in this module, where an
    /// unqualified `impl` resolves.
    fn declares_type(&self, target: &str) -> bool {
        self.names.own_declarations.contains(target) || self.implemented_types.contains(target)
    }

    /// A member path under a type alias, moved to the type the alias names:
    /// `TextPreview::new` under `type TextPreview = Preview<512>;` is
    /// `Preview::new`, the generic arguments dropped. Any other path is
    /// returned as it is.
    pub(super) fn through_member_alias(&self, target: String) -> String {
        let Some((owner, member)) = target.rsplit_once("::") else {
            return target;
        };
        let aliased = self.through_aliases(owner.to_owned());
        if aliased == owner || !split_marks(&aliased).0.is_empty() {
            return target;
        }
        format!("{aliased}::{member}")
    }
}

/// The most aliases one type is followed through (see `stated_type`).
const MAX_ALIAS_HOPS: u8 = 8;

/// What a smart pointer receiver (see [`Walk::receiver_type`]) holds, or
/// the type itself for any other receiver.
pub(super) fn pointee_of(owner: &str) -> &str {
    owner.strip_prefix(POINTER_MARK).unwrap_or(owner)
}

/// The element a collection receiver (see [`Walk::receiver_type`]) holds,
/// seen through a smart pointer holding the collection, or None for a
/// receiver that is not a collection.
pub(super) fn element_of(owner: &str) -> Option<&str> {
    pointee_of(owner).strip_prefix(ELEMENT_MARK)
}

/// The class a receiver type names, seen through a smart pointer, or None
/// for a collection, an `Option`/`Result` or a tuple, which name no class
/// of this crate.
pub(super) fn class_of(owner: &str) -> Option<&str> {
    let class = pointee_of(owner);

    (!class.starts_with(ELEMENT_MARK) && !class.starts_with(WRAP_MARK) && !is_tuple(class))
        .then_some(class)
}

/// Whether a receiver type, or one of its `cfg` alternatives, is a tuple.
pub(super) fn is_tuple(owner: &str) -> bool {
    owner
        .split(ALTERNATIVE_MARK)
        .any(|alternative| alternative.starts_with(TUPLE_OPEN))
}

/// Opens a receiver type that is a tuple: `(a::A,_,b::B)`, each element's
/// type in order, [`UNSTATED`] for one the source does not state. It names
/// no class, so no method is called on it; destructuring it gives each
/// element its own type. Seen in the file that writes it only.
pub(super) const TUPLE_OPEN: char = '(';

/// Stands for an element of a tuple type whose type is not stated.
const UNSTATED: &str = "_";

/// The receiver type of a tuple of `elements`, or None when no element's
/// type is stated (the unit type included).
pub(super) fn tuple_type(elements: &[Option<String>]) -> Option<String> {
    if elements.iter().all(Option::is_none) {
        return None;
    }
    let written: Vec<&str> = elements
        .iter()
        .map(|element| element.as_deref().unwrap_or(UNSTATED))
        .collect();

    Some(format!("{TUPLE_OPEN}{})", written.join(",")))
}

/// Each element's type of a tuple receiver type (see [`TUPLE_OPEN`]), seen
/// through a smart pointer, or None for any other type, `cfg` alternatives
/// of tuples included.
pub(super) fn tuple_elements(owner: &str) -> Option<Vec<Option<String>>> {
    let inner = pointee_of(owner)
        .strip_prefix(TUPLE_OPEN)?
        .strip_suffix(')')?;
    let mut elements = Vec::new();
    let (mut depth, mut start) = (0usize, 0);
    for (position, character) in inner.char_indices() {
        match character {
            TUPLE_OPEN => depth += 1,
            ')' => depth = depth.checked_sub(1)?,
            ',' if depth == 0 => {
                elements.push(&inner[start..position]);
                start = position + 1;
            }
            _ => {}
        }
    }
    elements.push(&inner[start..]);

    (depth == 0).then(|| {
        elements
            .into_iter()
            .map(|element| (element != UNSTATED).then(|| element.to_owned()))
            .collect()
    })
}

/// Between the types a field holds when it is declared once per `cfg`
/// (`#[cfg(linux)] manager: Option<Systemd>, #[cfg(windows)] manager:
/// Option<Scm>`), after the marks they share: `?a::Systemd|b::Scm`. Which
/// one compiles is unknown, so a method called on it is called on each.
pub(super) const ALTERNATIVE_MARK: char = '|';

/// A receiver type split into the marks leading it and the path they hold.
pub(super) fn split_marks(owner: &str) -> (&str, &str) {
    let mut held = owner;
    loop {
        if let Some(rest) = held.strip_prefix(POINTER_MARK) {
            held = rest;
        } else if let Some(rest) = held.strip_prefix(ELEMENT_MARK) {
            held = rest;
        } else if let Some(rest) = held.strip_prefix(WRAP_MARK) {
            held = rest;
        } else {
            break;
        }
    }

    owner.split_at(owner.len() - held.len())
}

/// A receiver type held behind a smart pointer: a pointer to a pointer
/// dereferences to the same type, so the mark is not repeated.
fn pointed(held: &str) -> String {
    format!("{POINTER_MARK}{}", pointee_of(held))
}

/// Marks a receiver type held behind `Box`, `Rc` or `Arc`: its own methods
/// are the pointer's, and every other method derefs to the type.
pub(super) const POINTER_MARK: &str = "*";

/// Marks a receiver type that is an array, slice, `Vec` or `VecDeque` of
/// the type after it: its own methods are the collection's, and indexing
/// or iterating it gives the element.
pub(super) const ELEMENT_MARK: &str = "[]";

/// Marks a receiver type that is an `Option` or a `Result` of the type
/// after it: its own methods are the wrapper's, and `?`, `.unwrap()`,
/// `.expect(..)` or a `Some(x)`/`Ok(x)` pattern gives the type.
pub(super) const WRAP_MARK: &str = "?";

/// The value an `Option` or `Result` receiver (see [`Walk::receiver_type`])
/// holds once unwrapped, seen through a smart pointer holding it, or None
/// for any other receiver.
pub(super) fn unwrapped(owner: &str) -> Option<&str> {
    pointee_of(owner).strip_prefix(WRAP_MARK)
}

/// The value an `Option<T>` or a `Result<T, _>` holds, however its path is
/// qualified (`anyhow::Result<T>`, `io::Result<T>`), or None for any other
/// type.
fn wrapped(path: &syn::Path) -> Option<&Type> {
    let last = path.segments.last()?;
    if !matches!(ident_name(&last.ident).as_str(), "Option" | "Result") {
        return None;
    }
    let syn::PathArguments::AngleBracketed(arguments) = &last.arguments else {
        return None;
    };

    arguments.args.iter().find_map(|argument| match argument {
        syn::GenericArgument::Type(ty) => Some(ty),
        _ => None,
    })
}

/// The value a `OnceCell<T>` or a `OnceLock<T>` (the standard library's or
/// `once_cell`'s) holds, however its path is qualified, or None for any
/// other type. Such a cell holds a `T` it may not have yet, as an `Option`
/// does: its `get_or_init(..)` hands back the `T` (see `opens_wrapper`), and
/// its own methods are none of the `T`'s.
fn cell(path: &syn::Path) -> Option<&Type> {
    only_argument(path, &["OnceCell", "OnceLock"])
}

/// The type a `Box<T>`, `Rc<T>` or `Arc<T>` holds, however its path is
/// qualified (`std::sync::Arc<T>`), or None for any other type.
pub(super) fn pointee(path: &syn::Path) -> Option<&Type> {
    only_argument(path, &["Box", "Rc", "Arc"])
}

/// The element a `Vec<T>` or `VecDeque<T>` holds, however its path is
/// qualified, or None for any other type.
fn element(path: &syn::Path) -> Option<&Type> {
    only_argument(path, &["Vec", "VecDeque"])
}

/// The single type argument of a path whose last segment is one of `names`.
fn only_argument<'p>(path: &'p syn::Path, names: &[&str]) -> Option<&'p Type> {
    let last = path.segments.last()?;
    if !names.contains(&ident_name(&last.ident).as_str()) {
        return None;
    }
    let syn::PathArguments::AngleBracketed(arguments) = &last.arguments else {
        return None;
    };
    let mut types = arguments.args.iter().filter_map(|argument| match argument {
        syn::GenericArgument::Type(ty) => Some(ty),
        _ => None,
    });
    let inner = types.next()?;

    types.next().is_none().then_some(inner)
}
