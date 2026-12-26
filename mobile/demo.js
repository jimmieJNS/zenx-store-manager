/* Demo data for zenX Mobile — try every screen without connecting. */
(function (root) {
  const day = n => { const d = new Date(); d.setDate(d.getDate() - n);
    return d.toISOString().slice(0, 10); };
  const salesByDay = [0,0,1,0,2,1,3,2,1,0,2,4,2,1,3,2,5,3,2,1,4,3,2,6,4,3,2,5,4,3]
    .map((orders, i) => ({ date: day(29 - i), orders, total: orders * 86.4 }));
  root.ZENX_DEMO = {
    store: 'Demo Store',
    reports: {
      summary: { products_total: 1284, products_active: 1210, categories_total: 96,
        customers_total: 588, orders_total: 1317, revenue_total: 98412.55,
        orders_today: 3, revenue_today: 259.20, orders_30d: 68, revenue_30d: 5875.20,
        inventory_units: 4210, inventory_value: 61230.00, low_stock_count: 14,
        out_of_stock_count: 9 },
      sales_by_day: salesByDay,
      sales_by_month: [],
      orders_by_status: [
        { status: 'Pending', orders: 6, total: 612.40 },
        { status: 'Processing', orders: 4, total: 388.10 },
        { status: 'Shipped', orders: 812, total: 61240.00 },
        { status: 'Delivered', orders: 480, total: 35400.00 },
        { status: 'Cancelled', orders: 15, total: 770.05 }],
      top_products: [
        { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', qty: 142, revenue: 3094.18 },
        { id: 105, model: 'BHK-A', name: 'Bona Hardwood Floor Cleaner 32oz', qty: 98, revenue: 1273.02 },
        { id: 103, model: '11024', name: 'Orcon CT-7 DS Seam Tape', qty: 76, revenue: 2628.08 }],
      top_customers: [
        { id: 12, name: 'Demo Contractor LLC', email: 'demo@example.com', orders: 24, total: 8210.40 },
        { id: 30, name: 'Sample Installer', email: 'installer@example.com', orders: 17, total: 5120.00 }],
      low_stock: [
        { id: 107, model: 'AR-50LB', name: 'Ardex Feather Finish 10lb', quantity: 3, price: 48.50 },
        { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', quantity: 7, price: 21.79 }]
    },
    statuses: [ { id: 1, name: 'Pending' }, { id: 2, name: 'Processing' },
      { id: 3, name: 'Shipped' }, { id: 4, name: 'Delivered' }, { id: 5, name: 'Cancelled' } ],
    orders: [
      { id: 9003, customers_id: 12, customer: 'Demo Contractor LLC', email: 'demo@example.com', date: day(0) + ' 09:14:00', status_id: 1, status: 'Pending', payment_method: 'Credit Card', shipping_method: 'UPS Ground', total: 96.16, currency: 'USD' },
      { id: 9002, customers_id: 30, customer: 'Sample Installer', email: 'installer@example.com', date: day(1) + ' 15:02:00', status_id: 2, status: 'Processing', payment_method: 'PayPal', shipping_method: 'Store Pickup', total: 43.58, currency: 'USD' },
      { id: 9001, customers_id: 12, customer: 'Demo Contractor LLC', email: 'demo@example.com', date: day(3) + ' 11:40:00', status_id: 3, status: 'Shipped', payment_method: 'Credit Card', shipping_method: 'FedEx Ground', total: 129.87, currency: 'USD' }
    ],
    customers: [
      { id: 12, firstname: 'Demo', lastname: 'Contractor', email: 'demo@example.com', telephone: '727-555-0100', newsletter: 1, group: 2, created: '2025-06-01' },
      { id: 30, firstname: 'Sample', lastname: 'Installer', email: 'installer@example.com', telephone: '727-555-0111', newsletter: 0, group: 1, created: '2025-09-14' }
    ],
    products: [
      { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', manufacturer: 'Gundlach', price: 21.79, quantity: 7, status: 1, image: '', barcode: '012345678905' },
      { id: 103, model: '11024', name: 'Orcon CT-7 DS Double Stick Seam Tape', manufacturer: 'Orcon', price: 34.58, quantity: 12, status: 1, image: '', barcode: '' },
      { id: 105, model: 'BHK-A', name: 'Bona Hardwood Floor Cleaner 32oz', manufacturer: 'Bona', price: 12.99, quantity: 24, status: 1, image: '', barcode: '' },
      { id: 107, model: 'AR-50LB', name: 'Ardex Feather Finish 10lb', manufacturer: 'Ardex', price: 48.50, quantity: 3, status: 1, image: '', barcode: '' },
      { id: 102, model: 'LQ5182-5', name: 'Maxxi Summer Pearl SPC Vinyl Plank', manufacturer: 'Maxxi Floors', price: 2.69, quantity: 0, status: 1, image: '', barcode: '' }
    ],
    orderDetail: id => ({
      ok: true, id,
      order: { orders_id: id, customers_name: 'Demo Contractor LLC', customers_email_address: 'demo@example.com', customers_telephone: '727-555-0100', date_purchased: day(0) + ' 09:14:00', orders_status: 1, status_name: 'Pending', payment_method: 'Credit Card', shipping_method: 'UPS Ground', order_total: 96.16, currency: 'USD' },
      products: [ { products_id: 101, products_model: '101-SK', products_name: 'Gundlach Shark Knife', products_quantity: 2, products_price: 21.79, final_price: 21.79, attributes: [] },
        { products_id: 105, products_model: 'BHK-A', products_name: 'Bona Hardwood Floor Cleaner 32oz', products_quantity: 4, products_price: 12.99, final_price: 12.99, attributes: [] } ],
      totals: [ { title: 'Sub-Total:', text: '$95.54', value: 95.54, class: 'ot_subtotal' },
        { title: 'Shipping:', text: '$0.62', value: 0.62, class: 'ot_shipping' },
        { title: 'Total:', text: '$96.16', value: 96.16, class: 'ot_total' } ],
      history: [ { orders_status_id: 1, status_name: 'Pending', date_added: day(0) + ' 09:14:00', customer_notified: 1, comments: 'Demo order' } ],
      addresses: {
        customer: { name: 'Demo Contractor LLC', company: '', street_address: '100 Demo Way', suburb: '', city: 'New Port Richey', postcode: '34652', state: 'FL', country: 'United States', telephone: '727-555-0100', email: 'demo@example.com' },
        delivery: { name: 'Demo Contractor LLC', company: '', street_address: '100 Demo Way', suburb: '', city: 'New Port Richey', postcode: '34652', state: 'FL', country: 'United States' },
        billing: { name: 'Demo Contractor LLC', company: '', street_address: '100 Demo Way', suburb: '', city: 'New Port Richey', postcode: '34652', state: 'FL', country: 'United States' } }
    }),
    imageDiagnostics: { ok: true, cached: false, scanned_at: 'demo',
      summary: { products_total: 8, products_ok: 4, products_no_image: 2,
        products_missing: 2, categories_missing: 1, manufacturers_missing: 1,
        unused_count: 3, unused_bytes: 259600 } },
    labels: { ok: true, available: true, labels: [
      { carrier: 'UPS', service: 'Ground', tracking_number: '1ZDEMO000000000001', status: 'created', cost: 9.42 } ],
      note: 'Demo label.' }
  };
})(window);
