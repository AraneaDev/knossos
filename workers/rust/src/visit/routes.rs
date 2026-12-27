//! Framework routes: actix and rocket handler attributes, and the
//! `route(...)` calls axum and actix wire handlers with.
//!
//! Only the request's frameworks are looked for, only static paths become
//! route nodes, and every route waits for the end of the walk, since its
//! handler may be declared further down the file.

use std::collections::BTreeMap;

use syn::spanned::Spanned;

use super::cfg::{attr_method, attr_path};
use super::state::Calls;
use crate::facts::{reference, Facts};
use crate::resolve::ident_name;

/// The routes one file declares, held back until its walk ends.
pub(super) struct Routes<'a> {
    /// Frameworks the scan request asked this worker to enrich, by short name
    /// (`axum`, `actix`, `rocket`). Empty means none.
    frameworks: &'a [String],
    /// Every route found so far, in the order of the walk.
    found: Vec<RouteCandidate>,
}

/// One route fact discovered while walking, emitted after the walk.
///
/// Unlike ordinary nodes, a route's handler may be declared later in the file
/// than the routing call that names it (Rust is order-agnostic), so routes are
/// deferred until the whole file's declarations are known.
struct RouteCandidate {
    /// Semantic framework name (`axum`, `actix`, `rocket`) for the node's
    /// `framework` attribute.
    framework: &'static str,
    /// HTTP method, uppercase.
    method: String,
    /// The path as written, when it is a static literal.
    path: String,
    /// Handler's resolved canonical path, or the container-relative guess
    /// when nothing resolved it.
    handler: String,
    /// Whether `handler` is that guess — needs the same-file declarations to
    /// confirm it, like a call target.
    handler_unconfirmed: bool,
    /// The function whose body builds the router a call route is declared
    /// on, as a `rust:function:` reference: another function's `nest(...)`
    /// mounts it under a prefix. `None` for an attribute route.
    router: Option<String>,
    /// Where the routing statement is, for evidence.
    span: proc_macro2::Span,
}

impl<'a> Routes<'a> {
    /// No routes yet, of the frameworks the request names.
    pub(super) fn new(frameworks: &'a [String]) -> Self {
        Self {
            frameworks,
            found: Vec::new(),
        }
    }

    /// Whether the scan request asked for `framework`'s routes.
    fn asks_for(&self, framework: &str) -> bool {
        self.frameworks.iter().any(|asked| asked == framework)
    }

    /// Record routes declared by actix-style handler attributes.
    ///
    /// `#[get("/path")]`, `#[post(...)]`, … and actix's `#[route("/path",
    /// method = "DELETE")]` are actix's and rocket's primary wiring — both
    /// share the shape, so which framework owns the route is decided by the
    /// scan request's framework list (actix when both are present). The route
    /// fact is deferred to [`Routes::flush`] like every other route; the
    /// handler is this function itself, so it is always declared.
    pub(super) fn read_attributes(
        &mut self,
        facts: &mut Facts,
        canonical: &str,
        attrs: &[syn::Attribute],
    ) {
        let actix = self.asks_for("actix");
        let rocket = self.asks_for("rocket");
        if !actix && !rocket {
            return;
        }
        const VERBS: [&str; 7] = ["get", "post", "put", "delete", "patch", "head", "options"];
        for attr in attrs {
            let Some(ident) = attr.path().get_ident() else {
                continue;
            };
            let name = ident_name(ident);
            let (path, method) = if VERBS.contains(&name.as_str()) {
                (attr_path(attr), Some(name.to_uppercase()))
            } else if actix && name == "route" {
                (attr_path(attr), attr_method(attr))
            } else {
                continue;
            };
            let Some(path) = path else {
                // A non-literal path would produce a guessed route; diagnose
                // it instead, mirroring the Python worker's
                // PY_DYNAMIC_ROUTE_PATH. A literal with parameters (`<id>`,
                // `{id}`, `:id`) is a template and kept as written, as the
                // other languages keep theirs; the core reads all three forms
                // as parameters when it binds a caller's URL.
                facts.diagnostic(
                    "warning",
                    "RS_DYNAMIC_ROUTE_PATH",
                    "Dynamic Rust route path was skipped.",
                    attr.span().start().line,
                );
                continue;
            };
            let Some(method) = method else {
                continue; // an actix `#[route]` without a method names no verb
            };
            self.found.push(RouteCandidate {
                framework: if actix { "actix" } else { "rocket" },
                method,
                path,
                handler: canonical.to_owned(),
                handler_unconfirmed: false,
                router: None,
                span: attr.span(),
            });
        }
    }

    /// Emit the routes and roles collected during the walk, once the whole
    /// file's declarations are known.
    ///
    /// A route's handler may be declared later in the file than the routing
    /// call that names it, so both kinds of route — attribute and call — are
    /// flushed here. An attribute route's handler is the function being
    /// walked, hence always declared; a call route's handler may be an
    /// unresolved guess, which only counts if it names a real declaration in
    /// this file.
    pub(super) fn flush(&self, facts: &mut Facts) {
        let mut handlers = Vec::new();
        for route in &self.found {
            if route.handler_unconfirmed && !facts.declares(&reference("function", &route.handler))
            {
                // Unknown handler: the route exists only as a guess. Dropping
                // it is a false negative, never a wrong fact.
                continue;
            }
            let canonical = format!("{} {} => {}", route.method, route.path, route.handler);
            facts.node_with_attributes(
                "route",
                &canonical,
                &format!("{} {}", route.method, route.path),
                route.span,
                route.span,
                BTreeMap::from([
                    ("framework".to_owned(), serde_json::json!(route.framework)),
                    (
                        "methods".to_owned(),
                        serde_json::json!(vec![route.method.clone()]),
                    ),
                    ("path".to_owned(), serde_json::json!(route.path)),
                ])
                .into_iter()
                .chain(
                    route
                        .router
                        .iter()
                        .map(|router| ("router".to_owned(), serde_json::json!(router))),
                )
                .collect(),
            );
            let source = reference("route", &canonical);
            let target = reference("function", &route.handler);
            facts.edge("routes_to", &source, &target, "certain", route.span);
            // The handler role is only meaningful here when the handler is in
            // this file; a cross-file handler keeps its role with its own
            // contribution.
            if facts.declares(&target) {
                handlers.push(route.handler.clone());
            }
        }
        for handler in &handlers {
            facts.node_attribute(
                handler,
                "rust_framework_roles",
                serde_json::json!(["rust.route_handler"]),
            );
        }
    }
}

impl Calls<'_, '_> {
    /// An axum `Router::route("/path", get(handler))` or actix
    /// `web::resource("/path").route(web::get().to(handler))` call, recorded
    /// as a route fact for [`Routes::flush`].
    ///
    /// Only the canonical shapes are handled: the routing shorthand
    /// (`get(handler)`, `routing::post(handler)`, `any(handler)`) for axum,
    /// and the `web::<verb>().to(handler)` chain actix takes in
    /// `resource(...).route(...)` or in `route(path, ...)` on an app or
    /// scope. Anything else — `route_service`, a handler named by a non-path
    /// expression — contributes nothing rather than a guessed route. The
    /// path is served under every enclosing `nest(...)` and `scope(...)`
    /// ([`Calls::prefixes`]) and every `scope(...)` the call is chained on. A path that is not a string literal is diagnosed rather than
    /// guessed, mirroring `PY_DYNAMIC_ROUTE_PATH`; a literal template with
    /// parameters is kept as written.
    fn framework_route(&mut self, node: &syn::ExprMethodCall) {
        let has_axum = self.walk.routes.asks_for("axum");
        let has_actix = self.walk.routes.asks_for("actix");
        if !has_axum && !has_actix {
            return;
        }
        let args: Vec<&syn::Expr> = node.args.iter().collect();
        let (route_path, method, handler, framework) = if args.len() >= 2 {
            let Some(path) = expr_string(args[0]) else {
                self.dynamic_route(node.span());
                return;
            };
            if let Some((method, handler)) = routing_shorthand(args[1]).filter(|_| has_axum) {
                (path, method, handler, "axum")
            } else if let Some((method, handler)) = actix_to(args[1]).filter(|_| has_actix) {
                let scoped = join_path(&scope_prefix(&node.receiver), &path);
                (scoped, method, handler, "actix")
            } else {
                return;
            }
        } else if has_actix && args.len() == 1 {
            let Some((path, method, handler)) = actix_resource(&node.receiver, args[0]) else {
                return;
            };
            let scoped = join_path(&scope_prefix(&node.receiver), &path);
            (scoped, method, handler, "actix")
        } else {
            return;
        };
        let route_path = join_path(&self.prefixes.concat(), &route_path);
        let router = Some(self.enclosing.clone());
        let Some(path) = path_of(handler).and_then(|path| {
            self.walk
                .resolve_path(&self.container, path)
                .map(|(target, unconfirmed)| RouteCandidate {
                    framework,
                    method,
                    path: route_path,
                    handler: target,
                    handler_unconfirmed: unconfirmed,
                    router,
                    span: node.span(),
                })
        }) else {
            return;
        };
        // A replay of a `cfg` alternative walks this call again.
        if self.replaying == 0 {
            self.walk.routes.found.push(path);
        }
    }

    /// A dynamic route path diagnostic.
    fn dynamic_route(&mut self, span: proc_macro2::Span) {
        if self.replaying > 0 {
            return;
        }
        self.walk.facts.diagnostic(
            "warning",
            "RS_DYNAMIC_ROUTE_PATH",
            "Dynamic Rust route path was skipped.",
            span.start().line,
        );
    }
}

/// The string value of a string-literal expression.
fn expr_string(expr: &syn::Expr) -> Option<String> {
    let syn::Expr::Lit(lit) = expr else {
        return None;
    };
    let syn::Lit::Str(text) = &lit.lit else {
        return None;
    };

    Some(text.value())
}

/// A path expression, when the expression is a bare path.
fn path_of(expr: &syn::Expr) -> Option<&syn::Path> {
    let syn::Expr::Path(path) = expr else {
        return None;
    };

    Some(&path.path)
}

/// The `get(handler)`/`routing::post(handler)`/`any(handler)` shorthand axum
/// takes as its handler argument: the HTTP verb and the handler expression.
fn routing_shorthand(expr: &syn::Expr) -> Option<(String, &syn::Expr)> {
    let syn::Expr::Call(call) = expr else {
        return None;
    };
    let path = path_of(&call.func)?;
    let name = ident_name(&path.segments.last()?.ident).to_uppercase();
    if !matches!(
        name.as_str(),
        "GET" | "POST" | "PUT" | "DELETE" | "PATCH" | "OPTIONS" | "HEAD" | "ANY"
    ) {
        return None;
    }

    call.args.first().map(|handler| (name, handler))
}

/// actix's `web::resource("/path").route(web::get().to(handler))` shape:
/// the path from the `resource(...)` call and the verb from the `web::<verb>()`
/// chain.
fn actix_resource<'a>(
    receiver: &'a syn::Expr,
    arg: &'a syn::Expr,
) -> Option<(String, String, &'a syn::Expr)> {
    let path = match receiver {
        syn::Expr::Call(resource) => {
            let resource_path = path_of(&resource.func)?;
            if resource_path.segments.last()?.ident != "resource" {
                return None;
            }
            expr_string(resource.args.first()?)?
        }
        syn::Expr::MethodCall(resource) => {
            if resource.method != "resource" {
                return None;
            }
            expr_string(resource.args.first()?)?
        }
        _ => return None,
    };
    let (method, handler) = actix_to(arg)?;

    Some((path, method, handler))
}

/// actix's `web::<verb>().to(handler)`: the HTTP verb and the handler.
fn actix_to(arg: &syn::Expr) -> Option<(String, &syn::Expr)> {
    let syn::Expr::MethodCall(to) = arg else {
        return None;
    };
    if to.method != "to" {
        return None;
    }
    let method = match &*to.receiver {
        syn::Expr::Call(verb) => path_of(&verb.func)?
            .segments
            .last()?
            .ident
            .to_string()
            .to_uppercase(),
        syn::Expr::MethodCall(verb) => verb.method.to_string().to_uppercase(),
        _ => return None,
    };
    if !matches!(
        method.as_str(),
        "GET" | "POST" | "PUT" | "DELETE" | "PATCH" | "OPTIONS" | "HEAD"
    ) {
        return None;
    }

    Some((method, to.args.first()?))
}

/// The prefixes of the actix `scope("/p")` calls a method call is chained
/// on, outermost first: `web::scope("/a").route(...)` is served under `/a`.
fn scope_prefix(receiver: &syn::Expr) -> String {
    let mut prefixes = Vec::new();
    let mut current = receiver;
    loop {
        match current {
            syn::Expr::MethodCall(call) => current = &call.receiver,
            syn::Expr::Call(call) => {
                if path_of(&call.func)
                    .and_then(|path| path.segments.last())
                    .is_some_and(|segment| segment.ident == "scope")
                {
                    if let Some(prefix) = call.args.first().and_then(expr_string) {
                        prefixes.push(prefix);
                    }
                }
                break;
            }
            _ => break,
        }
    }
    prefixes.reverse();
    prefixes.concat()
}

/// `path` served under `prefix`: one slash between them, and a root path
/// under a prefix is the prefix itself, as axum's `nest` and actix's
/// `scope` serve it.
pub(super) fn join_path(prefix: &str, path: &str) -> String {
    let prefix = prefix.trim_end_matches('/');
    if prefix.is_empty() {
        return path.to_owned();
    }
    if path.trim_matches('/').is_empty() {
        return prefix.to_owned();
    }
    format!("{prefix}/{}", path.trim_start_matches('/'))
}

/// The `route(...)` method-call shapes of axum and actix. Dispatched from the
/// visitor so the routing logic stays one method: `framework_route` decides
/// which framework's shape applies and defers the fact.
impl Calls<'_, '_> {
    /// Look for a route declaration in one `route(...)` method call.
    pub(super) fn call_routes(&mut self, node: &syn::ExprMethodCall) {
        self.framework_route(node);
    }

    /// The prefix a method call puts in front of the routes its arguments
    /// declare: axum's `nest("/p", router)`, or an actix `service(...)`
    /// chained on `scope("/p")`. `None` when it adds none.
    pub(super) fn route_prefix(&self, node: &syn::ExprMethodCall) -> Option<String> {
        let has_axum = self.walk.routes.asks_for("axum");
        let has_actix = self.walk.routes.asks_for("actix");
        if has_axum && node.method == "nest" && node.args.len() == 2 {
            return node.args.first().and_then(expr_string);
        }
        if has_actix && node.method == "service" {
            let prefix = scope_prefix(&node.receiver);
            return (!prefix.is_empty()).then_some(prefix);
        }
        None
    }

    /// An axum `nest("/p", api())` or `merge(api())` whose router another
    /// function builds: a `mounts` edge from this function to that one,
    /// with the prefix (empty for `merge`) and this function as what it is
    /// mounted onto. The core puts the prefix in front of that function's
    /// routes. A router held in a variable or built inline names no
    /// function and mounts nothing.
    pub(super) fn mount_router(&mut self, node: &syn::ExprMethodCall) {
        if !self.walk.routes.asks_for("axum") {
            return;
        }
        let args: Vec<&syn::Expr> = node.args.iter().collect();
        let (prefix, router) = match (node.method.to_string().as_str(), args.as_slice()) {
            ("nest", [path, router]) => match expr_string(path) {
                Some(path) => (path, *router),
                None => return,
            },
            ("merge", [router]) => (String::new(), *router),
            _ => return,
        };
        let syn::Expr::Call(call) = router else {
            return;
        };
        let Some((target, unconfirmed)) =
            path_of(&call.func).and_then(|path| self.walk.resolve_path(&self.container, path))
        else {
            return;
        };
        let mut attributes = BTreeMap::from([
            (
                "prefix".to_owned(),
                serde_json::json!(join_path(&self.prefixes.concat(), &prefix)),
            ),
            ("onto".to_owned(), serde_json::json!(self.enclosing)),
        ]);
        if unconfirmed {
            attributes.insert("speculative".to_owned(), serde_json::json!(true));
        }
        let source = self.enclosing.clone();
        self.walk.facts.edge_with_attributes(
            "mounts",
            &source,
            &reference("function", &target),
            node.span(),
            attributes,
        );
    }
}
