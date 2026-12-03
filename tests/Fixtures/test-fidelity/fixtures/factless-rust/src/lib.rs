//! A type whose worker sends no field list: it derives no `Deserialize`.

/// An order, written by hand.
pub struct Order {
    /// Its id.
    pub id: u32,
    /// Its label.
    pub label: String,
}

/// A trait: no record a fixture holds.
pub trait Priced {
    /// Its price.
    fn price(&self) -> u32;
}

/// An alias: no record either.
pub type OrderId = u32;
