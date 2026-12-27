//! Framework routes: actix and rocket handler attributes, and what the
//! `route(...)` calls of axum and actix (see `router_calls`) declare.
//!
//! Only the request's frameworks are looked for, only static paths become
//! route nodes, and every route waits for the end of the walk, since its
//! handler may be declared further down the file.

use std::collections::BTreeMap;

use syn::spanned::Spanned;

use super::cfg::{attr_method, attr_path};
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
pub(super) struct RouteCandidate {
    /// Semantic framework name (`axum`, `actix`, `rocket`) for the node's
    /// `framework` attribute.
    pub(super) framework: &'static str,
    /// HTTP method, uppercase.
    pub(super) method: String,
    /// The path as written, when it is a static literal.
    pub(super) path: String,
    /// Handler's resolved canonical path, or the container-relative guess
    /// when nothing resolved it.
    pub(super) handler: String,
    /// Whether `handler` is that guess — needs the same-file declarations to
    /// confirm it, like a call target.
    pub(super) handler_unconfirmed: bool,
    /// The function whose body builds the router a call route is declared
    /// on, as a `rust:function:` reference: another function's `nest(...)`
    /// mounts it under a prefix. `None` for an attribute route.
    pub(super) router: Option<String>,
    /// Where the routing statement is, for evidence.
    pub(super) span: proc_macro2::Span,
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
    pub(super) fn asks_for(&self, framework: &str) -> bool {
        self.frameworks.iter().any(|asked| asked == framework)
    }

    /// Hold `route` back until the walk ends.
    pub(super) fn add(&mut self, route: RouteCandidate) {
        self.found.push(route);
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
