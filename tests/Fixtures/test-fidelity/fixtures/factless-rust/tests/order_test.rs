//! Test code: its types are never what a fixture holds.

use factless::Order;

struct OrderFake {
    order: Order,
}

#[test]
fn builds() {
    let fake = OrderFake { order: Order { id: 1, label: String::new() } };
    assert_eq!(fake.order.id, 1);
}
