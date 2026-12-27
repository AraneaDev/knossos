//! The code an item holds, each walked on behalf of the node that owns it:
//! a function's body, a type's fields, a module's values and macros.

use syn::spanned::Spanned;
use syn::visit::Visit;
use syn::Type;

use super::bindings::bound_names;
use super::body::Calls;
use super::calls::clap_values;
use super::state::Walk;
use crate::facts::reference;

impl Walk<'_> {
    /// Emit a `calls` edge for every resolvable call in one function body.
    ///
    /// `enclosing` is the full `rust:<kind>:<canonical>` reference of the
    /// function or method whose block this is, exactly as `declare` returned
    /// it wrapped in [`reference`](fn@reference) — its kind is already known for certain at
    /// the call site, unlike a call target's, so it is never guessed.
    /// `container` is the module `enclosing` itself is declared in (the same
    /// value `walk_item` was called with, never an `impl` block's type path),
    /// and is what an unqualified call inside the body resolves against —
    /// see [`super::paths::Names::path_target`].
    ///
    /// Only `Expr::Call` with a path callee resolves. A method call
    /// (`value.run()`) names no type the worker can see, and is dropped. A
    /// multi-segment callee the source roots explicitly (`crate::helper()`,
    /// `self::go()`) or heads with an imported name (`http::get()`) is trusted
    /// as [`super::paths::Names::resolve_path`] resolves it, same as any other path in this
    /// worker. A callee that is neither — `helper()`, `String::from()`,
    /// `<Widget>::default()`, `self()` — cannot be vouched for on sight, and is
    /// emitted solely when it lands on a declaration this same file makes; see
    /// [`super::calls::Caller::visit_call`] and `Facts::conditional_edge`. Both branches match
    /// the Python worker's principle: an unresolved target produces no edge
    /// instead of a wrong one.
    ///
    /// `signature` seeds the receiver types a method call can resolve through:
    /// `self` names the `impl` block's type, and each parameter its declared
    /// type. See [`Calls::visit_expr_method_call`].
    pub(super) fn walk_body(
        &mut self,
        enclosing: &str,
        container: &str,
        impl_self: Option<&Type>,
        signature: &syn::Signature,
        block: &syn::Block,
    ) {
        let receivers = self.types.signature_receivers(container, signature);
        let receiver_arguments = self
            .types
            .signature_arguments(container, signature, &receivers, impl_self);
        let mut visitor = Calls::new(self, enclosing.to_owned(), container);
        visitor.bindings.receivers = receivers;
        visitor.bindings.arguments = receiver_arguments;
        visitor.locals = bound_names(signature, block);
        visitor.visit_signature(signature);
        let outer = visitor.caller.walk.types.names.enter_block_uses(
            visitor.caller.walk.facts,
            container,
            &block.stmts,
        );
        visitor.visit_statements(&block.stmts);
        visitor.caller.walk.types.names.leave_block_uses(outer);
    }

    /// Walk what a type declaration names outside any body: its fields'
    /// types, and the functions serde attributes name by string. `enclosing`
    /// is the struct, enum or union itself.
    pub(super) fn walk_type_declaration(
        &mut self,
        enclosing: &str,
        container: &str,
        attrs: &[syn::Attribute],
        fields: &[&syn::Fields],
        field_attrs: &[&[syn::Attribute]],
    ) {
        let mut visitor = Calls::new(self, enclosing.to_owned(), container);
        visitor.caller.serde_references(attrs);
        clap_references(&mut visitor, attrs);
        for fields in fields {
            visitor.visit_fields(fields);
            for field in fields.iter() {
                visitor.caller.serde_references(&field.attrs);
                clap_references(&mut visitor, &field.attrs);
            }
        }
        for attrs in field_attrs {
            visitor.caller.serde_references(attrs);
            clap_references(&mut visitor, attrs);
        }
    }

    /// Walk a `macro_rules!` definition's body for the calls its expansion
    /// makes, on behalf of the module that defines it: each path written as
    /// a call (`valid_text(stringify!($name), value)`) is a `possible` call,
    /// resolved where the macro is defined, since the body is tokens that
    /// only an expansion turns into code.
    pub(super) fn walk_macro_rules(
        &mut self,
        container: &str,
        container_kind: &str,
        tokens: &proc_macro2::TokenStream,
    ) {
        if container_kind != "module" {
            return;
        }
        let mut visitor = Calls::new(self, reference("module", container), container);
        visitor.caller.visit_token_calls(tokens.clone());
    }

    /// Walk a macro invoked at module level (`shape!(Options, fields(..))`)
    /// for the calls its arguments make, on behalf of the module that
    /// invokes it, read the way an invocation in a function body is.
    pub(super) fn walk_module_macro(&mut self, container: &str, mac: &syn::Macro) {
        let mut visitor = Calls::new(self, reference("module", container), container);
        visitor.visit_macro(mac);
    }

    /// Walk a module-level `const` or `static`: its type and its initializer,
    /// whose calls run on behalf of the module that declares it.
    pub(super) fn walk_module_value(&mut self, container: &str, ty: &Type, expr: &syn::Expr) {
        let mut visitor = Calls::new(self, reference("module", container), container);
        visitor.visit_type(ty);
        visitor.visit_expr(expr);
    }
}

/// What a clap `#[arg(...)]`, `#[command(...)]` or `#[clap(...)]`
/// attribute names in code rather than in a string: `value_parser = f`
/// references the function clap calls to parse the value, and any other
/// `key = expr` that is not a literal (`default_value_t = default()`) is
/// walked as the expression it is.
fn clap_references(visitor: &mut Calls<'_, '_>, attrs: &[syn::Attribute]) {
    for attr in attrs {
        if !["arg", "command", "clap"]
            .iter()
            .any(|name| attr.path().is_ident(name))
        {
            continue;
        }
        for (key, value) in clap_values(attr) {
            match &value {
                syn::Expr::Lit(_) => {}
                syn::Expr::Path(path) if key == "value_parser" && path.qself.is_none() => {
                    visitor.caller.function_reference(&path.path, attr.span());
                }
                _ => visitor.visit_expr(&value),
            }
        }
    }
}
