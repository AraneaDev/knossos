//! The `syn` visitor over a body: each expression, pattern and statement
//! the walk resolves calls, references and receiver types in.

use std::collections::BTreeSet;

use syn::spanned::Spanned;
use syn::visit::Visit;
use syn::Type;

use super::bindings::{bound_names, cfg_alternatives};
use super::calls::{clap_values, Caller};
use super::declarations::ClosureInputs;
use super::locals::Bindings;
use super::macros::{macro_expressions, matches_parts, select_arms, token_calls};
use super::receivers::{dispatch, strip_place, Scope, Values};
use super::router_calls::{mount_router, read_route, route_prefix};
use super::state::Walk;
use super::types::ALTERNATIVE_MARK;
use crate::facts::reference;
use crate::resolve::ident_name;

/// A `syn` visitor that emits a `calls` edge for every resolvable call
/// expression it walks through.
///
/// Kept as a small, separate `Visit` implementation (rather than inline
/// closures in [`Walk::walk_body`]) so the call-resolution logic stays a
/// single, shallow method, [`Caller::visit_call`], instead of
/// growing the cognitive complexity of a larger function.
pub(super) struct Calls<'a, 'b> {
    /// Whose body it is, which records what is found.
    caller: Caller<'a, 'b>,
    /// The names bound so far.
    bindings: Bindings,
    /// Every name the body binds: parameters, `let`s, closure parameters and
    /// match arms. Such a name used as a value is the variable, not the
    /// function of its file that shares it. Per body and not per scope: a
    /// body that uses one name for both is rarer than the lookup is worth.
    locals: BTreeSet<String>,
    /// The type of the value the `match` whose arm is about to be walked
    /// matches, for the arm's pattern to bind against.
    scrutinee: Option<String>,
    /// The types the call whose closure argument is about to be walked
    /// hands that closure's parameters, in order: what an adapter yields
    /// (`values.iter().any(|v| ..)`), or what the callee's declaration
    /// states (`impl FnOnce(&mut Self, &str)`).
    closure_inputs: Option<Vec<Option<String>>>,
    /// How many `cfg` alternatives of a binding the walk is replaying the
    /// rest of a block for besides the first (see
    /// [`Calls::visit_statements`]): what a replay records once already is
    /// not recorded again, and nesting stops at a few.
    replaying: u8,
    /// The route prefixes of the `nest(...)` and `scope(...)` calls whose
    /// arguments are being walked, outermost first: a route declared inside
    /// one is served under all of them.
    prefixes: Vec<String>,
}

impl syn::visit::Visit<'_> for Calls<'_, '_> {
    fn visit_path(&mut self, node: &syn::Path) {
        self.caller.inline_import(node, node.span());
        syn::visit::visit_path(self, node);
    }

    fn visit_expr_call(&mut self, node: &syn::ExprCall) {
        if let syn::Expr::Path(path) = node.func.as_ref() {
            self.caller.command_program(node);
            self.caller.inline_import(&path.path, node.span());
            self.caller.visit_call(&path.path, node.span());
            // `Action::Deny(x)` builds a variant: the enum is used. The callee
            // itself is not walked as a value path, since it is the call, but
            // the types its turbofish names are used (`size_of::<Info>()`,
            // `Option::<Reference>::deserialize(..)`).
            self.caller.owner_reference(&path.path, node.span());
            if let Some(qself) = &path.qself {
                self.visit_type(&qself.ty);
            }
            for segment in &path.path.segments {
                self.visit_path_arguments(&segment.arguments);
            }
            let closures = self.values().call_closures(path);
            self.visit_arguments(&node.args, &closures);
            return;
        }
        syn::visit::visit_expr_call(self, node);
    }

    fn visit_expr_path(&mut self, node: &syn::ExprPath) {
        if node.qself.is_none() {
            self.caller.owner_reference(&node.path, node.span());
            // A name the body binds is the variable, not a function.
            let bound = node.path.get_ident().map(ident_name);
            if !bound.is_some_and(|name| self.locals.contains(&name)) {
                self.caller.value_reference(&node.path, node.span());
            }
        }
        syn::visit::visit_expr_path(self, node);
    }

    fn visit_type_path(&mut self, node: &syn::TypePath) {
        if node.qself.is_none() {
            self.caller.type_reference(&node.path, node.span());
        }
        syn::visit::visit_type_path(self, node);
    }

    fn visit_receiver(&mut self, node: &syn::Receiver) {
        // The shorthand receivers `self`, `mut self`, `&self` and `&mut self`
        // carry no written type, but each names `Self` the way `self: Self`
        // does: that reference is recorded at the `self` token, as for a
        // typed receiver, whose type the default walk visits.
        if !matches!(node.kind, syn::ReceiverKind::Typed(..)) {
            let implied = syn::TypePath {
                attrs: Vec::new(),
                qself: None,
                path: syn::Path::from(syn::Ident::new("Self", node.self_token.span)),
            };
            self.visit_type_path(&implied);
        }
        syn::visit::visit_receiver(self, node);
    }

    fn visit_trait_bound(&mut self, node: &syn::TraitBound) {
        self.caller.type_reference(&node.path, node.span());
        syn::visit::visit_trait_bound(self, node);
    }

    fn visit_pat_tuple_struct(&mut self, node: &syn::PatTupleStruct) {
        if node.qself.is_none() {
            self.caller.owner_reference(&node.path, node.span());
            self.caller.type_reference(&node.path, node.span());
        }
        syn::visit::visit_pat_tuple_struct(self, node);
    }

    fn visit_pat_struct(&mut self, node: &syn::PatStruct) {
        if node.qself.is_none() {
            self.caller.owner_reference(&node.path, node.span());
            self.caller.type_reference(&node.path, node.span());
        }
        syn::visit::visit_pat_struct(self, node);
    }

    fn visit_macro(&mut self, node: &syn::Macro) {
        self.caller.cargo_binary(node);
        // A macro body is tokens to syn. Most invocations in ordinary code
        // (`format!`, `println!`, `assert_eq!`, `write!`) take comma-separated
        // expressions, so a body that parses as such is walked like any other
        // arguments. `matches!(value, pattern if guard)` and `select!` arms
        // are read as what they are. Whatever is left (`vec![f(x); n]`, a guard in another macro, a
        // DSL) is searched for paths written as calls, which are `possible`.
        let name = node
            .path
            .segments
            .last()
            .map(|segment| segment.ident.to_string());
        if name.as_deref() == Some("matches") && self.visit_matches(node.tokens.clone()) {
            return;
        }
        // `tokio::select!` and `futures::select!` arms: `pattern = future,
        // if guard => handler`, read as the parts they are.
        if matches!(name.as_deref(), Some("select" | "select_biased"))
            && self.visit_select(node.tokens.clone())
        {
            return;
        }
        if !self.visit_macro_tokens(node.tokens.clone()) {
            self.visit_token_calls(node.tokens.clone());
        }
    }

    fn visit_expr_struct(&mut self, node: &syn::ExprStruct) {
        for (target, unconfirmed) in self
            .caller
            .walk
            .types
            .names
            .resolve_paths(&self.caller.container, &node.path)
        {
            let endpoint = reference("class", &target);
            if unconfirmed {
                self.caller.walk.facts.conditional_edge(
                    &self.caller.enclosing,
                    &endpoint,
                    syn::spanned::Spanned::span(node),
                );
            } else {
                self.caller.walk.facts.edge(
                    "calls",
                    &self.caller.enclosing,
                    &endpoint,
                    "probable",
                    syn::spanned::Spanned::span(node),
                );
            }
        }
        syn::visit::visit_expr_struct(self, node);
    }

    fn visit_expr_method_call(&mut self, node: &syn::ExprMethodCall) {
        self.caller.command_argument(node);
        let scope = scope_of(self.caller.walk, &self.caller.container);
        self.bindings.note_push(scope, node);
        // A `route(...)` method call is how axum and actix declare routes.
        if node.method == "route" {
            read_route(&mut self.caller, &self.prefixes, self.replaying > 0, node);
        }
        // A call on what another call returns: `s.mode().label()` or
        // `State::new().mode()`. The inner call's owner is known here; its
        // return type may be declared in another file, so the member is named
        // through the call and the core resolves it, or drops the edge.
        let method = ident_name(&node.method);
        let returning = self.values().returning_call(&node.receiver);
        // Any other receiver whose type the walk can state: a binding, a
        // field, or what `open(root)?` evaluates to.
        let owner = if returning.is_none() {
            self.values()
                .receiver_owner(&node.receiver)
                .and_then(|owner| dispatch(&owner, &method))
        } else {
            None
        };
        if let Some(callee) = &returning {
            let endpoint = reference("method_of_return", &format!("{callee}::{method}"));
            self.caller
                .walk
                .facts
                .method_call(&self.caller.enclosing, &endpoint, node, false);
        }
        if let Some(target) = &owner {
            // A field declared once per `cfg` holds one of several types.
            for target in target.split(ALTERNATIVE_MARK) {
                let endpoint = reference("method", &format!("{target}::{method}"));
                self.caller
                    .walk
                    .facts
                    .method_call(&self.caller.enclosing, &endpoint, node, true);
            }
        } else if returning.is_none() {
            self.caller.walk.facts.untyped_call(method);
        }
        mount_router(&mut self.caller, &self.prefixes, node);
        // A `nest(...)` or scoped `service(...)` serves the routes its
        // arguments declare under its prefix; the receiver stays outside it.
        if let Some(prefix) = route_prefix(&self.caller.walk.routes, node) {
            self.visit_expr(&node.receiver);
            self.prefixes.push(prefix);
            for argument in &node.args {
                self.visit_expr(argument);
            }
            self.prefixes.pop();
            return;
        }
        let closures = self.values().method_closures(node, owner.as_deref());
        if !closures.is_empty() {
            for attr in &node.attrs {
                self.visit_attribute(attr);
            }
            self.visit_expr(&node.receiver);
            if let Some(turbofish) = &node.turbofish {
                self.visit_angle_bracketed_generic_arguments(turbofish);
            }
            self.visit_arguments(&node.args, &closures);
            return;
        }
        syn::visit::visit_expr_method_call(self, node);
    }

    fn visit_local(&mut self, node: &syn::Local) {
        syn::visit::visit_local(self, node);
        let scope = scope_of(self.caller.walk, &self.caller.container);
        self.bindings.bind_local(scope, node);
    }

    fn visit_expr_closure(&mut self, node: &syn::ExprClosure) {
        // A closure parameter shadows any outer binding of the same name, and
        // says nothing about its own type, so it is forgotten while inside.
        // A parameter whose type is written (`|s: &Store|`) is typed.
        // A closure handed to an iterator or `Option` adapter takes what the
        // adapter yields (`values.iter().any(|v| v.valid())`), and one
        // handed to a function what its declaration states: see
        // [`Calls::closure_inputs`].
        let saved = self.bindings.receivers.clone();
        let mut inputs = self.closure_inputs.take().unwrap_or_default().into_iter();
        for input in &node.inputs {
            self.bind_against(input, inputs.next().flatten());
        }
        syn::visit::visit_expr_closure(self, node);
        self.bindings.receivers = saved;
    }

    fn visit_block(&mut self, node: &syn::Block) {
        // A `let` in a block, a loop body or an `unsafe` block ends with it,
        // and so does what a `use` in it imports.
        let saved = self.bindings.receivers.clone();
        let outer = self.caller.walk.types.names.enter_block_uses(
            self.caller.walk.facts,
            &self.caller.container,
            &node.stmts,
        );
        self.visit_statements(&node.stmts);
        self.caller.walk.types.names.leave_block_uses(outer);
        self.bindings.receivers = saved;
    }

    fn visit_arm(&mut self, node: &syn::Arm) {
        // An arm's bindings live for the arm only, typed against the value
        // matched when its type is known (`Some(store) => store.load()`).
        let saved = self.bindings.receivers.clone();
        let held = self.scrutinee.take();
        self.bind_against(&node.pat, held);
        syn::visit::visit_arm(self, node);
        self.bindings.receivers = saved;
    }

    fn visit_expr_match(&mut self, node: &syn::ExprMatch) {
        for attr in &node.attrs {
            self.visit_attribute(attr);
        }
        self.visit_expr(&node.expr);
        let held = self.values().receiver_owner(&node.expr);
        for arm in &node.arms {
            self.scrutinee.clone_from(&held);
            self.visit_arm(arm);
        }
        self.scrutinee = None;
    }

    fn visit_expr_if(&mut self, node: &syn::ExprIf) {
        // `if let` binds for the `then` block only, not the `else` branch.
        let saved = self.bindings.receivers.clone();
        self.visit_condition(&node.cond);
        self.visit_block(&node.then_branch);
        self.bindings.receivers = saved;
        if let Some((_, otherwise)) = &node.else_branch {
            self.visit_expr(otherwise);
        }
    }

    fn visit_expr_while(&mut self, node: &syn::ExprWhile) {
        let saved = self.bindings.receivers.clone();
        self.visit_condition(&node.cond);
        self.visit_block(&node.body);
        self.bindings.receivers = saved;
    }

    fn visit_expr_for_loop(&mut self, node: &syn::ExprForLoop) {
        self.visit_expr(&node.expr);
        let saved = self.bindings.receivers.clone();
        self.visit_pat(&node.pat);
        // `for tile in &tiles` binds each element of a collection.
        let element = self.values().iterated_element(&node.expr);
        self.bind_against(&node.pat, element);
        self.visit_block(&node.body);
        self.bindings.receivers = saved;
    }
}

impl<'a, 'b> Calls<'a, 'b> {
    /// A visitor of a body of `enclosing`, declared in `container`, that
    /// binds no name yet.
    fn new(walk: &'a mut Walk<'b>, enclosing: String, container: &str) -> Self {
        Calls {
            caller: Caller {
                walk,
                enclosing,
                container: container.to_owned(),
            },
            bindings: Bindings::default(),
            locals: BTreeSet::new(),
            scrutinee: None,
            closure_inputs: None,
            replaying: 0,
            prefixes: Vec::new(),
        }
    }

    /// The types of expressions, as the names are bound now.
    fn values(&self) -> Values<'_, 'b> {
        self.bindings
            .values(scope_of(self.caller.walk, &self.caller.container))
    }

    /// Bind the names of a pattern matched against a value of type `held`.
    fn bind_against(&mut self, pattern: &syn::Pat, held: Option<String>) {
        let scope = scope_of(self.caller.walk, &self.caller.container);
        self.bindings.bind_against(scope, pattern, held);
    }

    /// Walk a call's arguments, each closure among them (seen through `&`)
    /// with the types `closures` gives its parameters.
    fn visit_arguments<'e>(
        &mut self,
        arguments: impl IntoIterator<Item = &'e syn::Expr>,
        closures: &ClosureInputs,
    ) {
        for (position, argument) in arguments.into_iter().enumerate() {
            if matches!(strip_place(argument), syn::Expr::Closure(_)) {
                self.closure_inputs = closures.get(&position).cloned();
            }
            self.visit_expr(argument);
            self.closure_inputs = None;
        }
    }

    /// Walk an `if` or `while` condition, binding each `let` pattern of a
    /// `&&` chain right after its scrutinee, so the conditions after it
    /// (`if let Some(s) = o && s.go()`) see the new binding.
    fn visit_condition(&mut self, condition: &syn::Expr) {
        match condition {
            syn::Expr::Let(binding) => {
                self.visit_expr(&binding.expr);
                self.visit_pat(&binding.pat);
                let held = self.values().receiver_owner(&binding.expr);
                self.bind_against(&binding.pat, held);
            }
            syn::Expr::Binary(binary) if matches!(binary.op, syn::BinOp::And(_)) => {
                self.visit_condition(&binary.left);
                self.visit_condition(&binary.right);
            }
            other => self.visit_expr(other),
        }
    }

    /// Walk a block's statements in order. Where consecutive `let`s bind
    /// one name each under its own `cfg` (`#[cfg(target_os = "linux")] let
    /// loaded = load_stock(..); #[cfg(not(..))] let loaded = load(..);`),
    /// one of them is compiled, so the rest of the block is walked once
    /// after each: what is called on the binding, or on what is taken out
    /// of it, is called on every alternative's type. The core collapses the
    /// edges a replay repeats; routes are recorded on the first walk only.
    /// Past a few nested alternatives, the last one alone stands, as when
    /// there is no `cfg`.
    fn visit_statements(&mut self, statements: &[syn::Stmt]) {
        /// Alternatives replayed inside one another at most.
        const MAX_REPLAYS: u8 = 2;
        for (index, statement) in statements.iter().enumerate() {
            let alternatives = cfg_alternatives(&statements[index..]);
            if alternatives < 2 || self.replaying >= MAX_REPLAYS {
                self.visit_stmt(statement);
                self.bindings
                    .await_push(statement, &statements[index + 1..]);
                continue;
            }
            let rest = &statements[index + alternatives..];
            let saved = (
                self.bindings.receivers.clone(),
                self.bindings.arguments.clone(),
            );
            for (position, alternative) in
                statements[index..index + alternatives].iter().enumerate()
            {
                (self.bindings.receivers, self.bindings.arguments) = saved.clone();
                self.visit_stmt(alternative);
                let replay = u8::from(position > 0);
                self.replaying += replay;
                self.visit_statements(rest);
                self.replaying -= replay;
            }
            return;
        }
    }

    /// What a clap `#[arg(...)]`, `#[command(...)]` or `#[clap(...)]`
    /// attribute names in code rather than in a string: `value_parser = f`
    /// references the function clap calls to parse the value, and any other
    /// `key = expr` that is not a literal (`default_value_t = default()`) is
    /// walked as the expression it is.
    fn clap_references(&mut self, attrs: &[syn::Attribute]) {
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
                        self.caller.function_reference(&path.path, attr.span());
                    }
                    _ => self.visit_expr(&value),
                }
            }
        }
    }

    /// Walk a macro body as expressions, as far as it is made of them (see
    /// [`macro_expressions`]), returning whether all of it was.
    fn visit_macro_tokens(&mut self, tokens: proc_macro2::TokenStream) -> bool {
        let (expressions, whole) = macro_expressions(tokens);
        for expression in &expressions {
            self.visit_expr(expression);
        }
        whole
    }

    /// Walk `matches!(value, pattern if guard)`'s arguments as the
    /// expression, pattern and guard they are, returning whether they
    /// parsed so.
    fn visit_matches(&mut self, tokens: proc_macro2::TokenStream) -> bool {
        let Some((value, pattern, guard)) = matches_parts(tokens) else {
            return false;
        };
        self.visit_expr(&value);
        let saved = self.bindings.receivers.clone();
        self.bind_against(&pattern, None);
        self.visit_pat(&pattern);
        if let Some(guard) = &guard {
            self.visit_expr(guard);
        }
        self.bindings.receivers = saved;
        true
    }

    /// Walk a `select!` body, tokio's or futures', as the arms it is made
    /// of: `pattern = future, if guard => handler`, after an optional
    /// `biased;`, with `else`, `complete` and `default` arms that have no
    /// future. The future and the guard are walked as they stand; the
    /// handler with the pattern's bindings in scope. Returns whether the
    /// body parsed so.
    fn visit_select(&mut self, tokens: proc_macro2::TokenStream) -> bool {
        use syn::parse::Parser;
        let Ok(arms) = select_arms.parse2(tokens) else {
            return false;
        };
        for arm in &arms {
            if let Some(future) = &arm.future {
                self.visit_expr(future);
            }
            if let Some(guard) = &arm.guard {
                self.visit_expr(guard);
            }
            let saved = self.bindings.receivers.clone();
            if let Some(pattern) = &arm.pattern {
                self.bind_against(pattern, None);
                self.visit_pat(pattern);
            }
            self.visit_expr(&arm.handler);
            self.bindings.receivers = saved;
        }
        true
    }

    /// Record a `possible` call to every path `tokens` write as one: a
    /// path of identifiers followed by a parenthesised group, at any depth,
    /// that is not a declaration (`fn f(`), a method call (`.f(`), a macro
    /// invocation (`f!(`), a macro metavariable (`$f(`) or a keyword
    /// (`if (`). `$crate::` is this crate. Read from tokens no parse turned
    /// into code, so none of it is certain.
    fn visit_token_calls(&mut self, tokens: proc_macro2::TokenStream) {
        let mut calls = Vec::new();
        token_calls(tokens, &mut calls);
        self.caller.walk.facts.enter_possible_scope();
        for (path, span) in calls {
            self.caller.visit_call(&path, span);
        }
        self.caller.walk.facts.exit_possible_scope();
    }
}

/// Where a body declared in `container` looks its types up.
fn scope_of<'v, 'a>(walk: &'v Walk<'a>, container: &'v str) -> Scope<'v, 'a> {
    Scope {
        types: &walk.types,
        members: &walk.members,
        container,
    }
}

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
    /// see [`Walk::path_target`].
    ///
    /// Only `Expr::Call` with a path callee resolves. A method call
    /// (`value.run()`) names no type the worker can see, and is dropped. A
    /// multi-segment callee the source roots explicitly (`crate::helper()`,
    /// `self::go()`) or heads with an imported name (`http::get()`) is trusted
    /// as [`Walk::resolve_path`] resolves it, same as any other path in this
    /// worker. A callee that is neither — `helper()`, `String::from()`,
    /// `<Widget>::default()`, `self()` — cannot be vouched for on sight, and is
    /// emitted solely when it lands on a declaration this same file makes; see
    /// [`Calls::visit_call`] and `Facts::conditional_edge`. Both branches match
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
        let mut visitor = Calls {
            bindings: Bindings {
                receivers,
                arguments: receiver_arguments,
                ..Bindings::default()
            },
            locals: bound_names(signature, block),
            ..Calls::new(self, enclosing.to_owned(), container)
        };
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
        visitor.clap_references(attrs);
        for fields in fields {
            visitor.visit_fields(fields);
            for field in fields.iter() {
                visitor.caller.serde_references(&field.attrs);
                visitor.clap_references(&field.attrs);
            }
        }
        for attrs in field_attrs {
            visitor.caller.serde_references(attrs);
            visitor.clap_references(attrs);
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
        visitor.visit_token_calls(tokens.clone());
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
