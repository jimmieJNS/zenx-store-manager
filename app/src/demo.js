// Demo dataset for zenX Store Manager — every tab works without connecting.
(function (root) {
  function demoData() {
    const products = [
      { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', manufacturer: 'Gundlach', manufacturer_id: 3, price: 21.79, quantity: 7, weight: 0.4, status: 1, categories: '1', image: 'gundlach/shark-knife.jpg', tax_class_id: 1, free_shipping: 0, call_for_price: 0, virtual: 0, date_added: '2026-11-20', last_modified: '2026-12-15' },
      { id: 102, model: 'LQ5182-5', name: 'Maxxi Summer Pearl SPC Vinyl Plank', manufacturer: 'Maxxi Floors', manufacturer_id: 5, price: 2.69, quantity: 0, weight: 41, status: 1, categories: '9|13|15', image: 'maxxi/summer-pearl.jpg', tax_class_id: 1, free_shipping: 0, call_for_price: 0, virtual: 0, date_added: '2026-11-22', last_modified: '2026-12-15' },
      { id: 103, model: '11024', name: 'Orcon CT-7 DS Double Stick Seam Tape', manufacturer: 'Orcon', manufacturer_id: 7, price: 34.58, quantity: 12, weight: 2.4, status: 1, categories: '1', image: 'orcon/tape-missing.jpg', tax_class_id: 1, free_shipping: 1, call_for_price: 0, virtual: 0, date_added: '2026-11-25', last_modified: '2026-12-14' },
      { id: 104, model: 'DENRCU1', name: 'Nuvelle Density RCU Honey Pecan', manufacturer: 'Nuvelle', manufacturer_id: 9, price: 3.19, quantity: 0, weight: 38, status: 1, categories: '9|13', image: '', tax_class_id: 1, free_shipping: 0, call_for_price: 0, virtual: 0, date_added: '2026-12-01', last_modified: '2026-12-15' },
      { id: 105, model: 'BHK-A', name: 'Bona Hardwood Floor Cleaner 32oz', manufacturer: 'Bona', manufacturer_id: 11, price: 12.99, quantity: 24, weight: 2.2, status: 1, categories: '1', image: 'bona/cleaner.jpg', tax_class_id: 1, free_shipping: 1, call_for_price: 0, virtual: 0, date_added: '2026-12-02', last_modified: '2026-12-15' },
      { id: 106, model: 'VS-WS36', name: 'Vision White Shaker Base Cabinet 36"', manufacturer: 'Vision Cabinet Source', manufacturer_id: 13, price: 289.00, quantity: 0, weight: 65, status: 1, categories: '20', image: '', tax_class_id: 1, free_shipping: 0, call_for_price: 1, virtual: 0, date_added: '2026-12-03', last_modified: '2026-12-14' },
      { id: 107, model: 'AR-50LB', name: 'Ardex Feather Finish 10lb', manufacturer: 'Ardex', manufacturer_id: 15, price: 48.50, quantity: 3, weight: 10, status: 1, categories: '1', image: 'ardex/feather-missing.jpg', tax_class_id: 1, free_shipping: 0, call_for_price: 0, virtual: 0, date_added: '2026-12-04', last_modified: '2026-12-13' },
      { id: 108, model: 'OLD-1', name: 'Discontinued Sample (inactive)', manufacturer: 'Gundlach', manufacturer_id: 3, price: 9.99, quantity: 0, weight: 1, status: 0, categories: '1', image: 'old/sample.jpg', tax_class_id: 1, free_shipping: 0, call_for_price: 0, virtual: 0, date_added: '2026-10-01', last_modified: '2026-12-01' }
    ];
    const cfg = (id, title, value, group, description, sensitive) =>
      ({ id, title, value, group, description: description || '', sensitive: sensitive ? 1 : 0 });
    return {
      products,
      categories: [
        { id: 9, name: 'Flooring', path: 'Flooring', parent_id: 0, status: 1, sort_order: 1, image: 'categories/flooring.jpg' },
        { id: 13, name: 'Vinyl Plank', path: 'Flooring > Vinyl Plank', parent_id: 9, status: 1, sort_order: 2, image: 'categories/flooring.jpg' },
        { id: 15, name: 'SPC Vinyl Plank', path: 'Flooring > Vinyl Plank > SPC Vinyl Plank', parent_id: 13, status: 1, sort_order: 1, image: '' },
        { id: 16, name: 'Moldings', path: 'Flooring > Vinyl Plank > Moldings', parent_id: 13, status: 1, sort_order: 2, image: '' },
        { id: 14, name: 'Carpet', path: 'Flooring > Carpet', parent_id: 9, status: 1, sort_order: 3, image: 'categories/carpet-missing.jpg' },
        { id: 1, name: 'Tools & Supplies', path: 'Tools & Supplies', parent_id: 0, status: 1, sort_order: 4, image: '' },
        { id: 20, name: 'Cabinets', path: 'Cabinets', parent_id: 0, status: 1, sort_order: 5, image: '' },
        { id: 21, name: 'Clearance (hidden)', path: 'Clearance (hidden)', parent_id: 0, status: 0, sort_order: 99, image: '' }
      ],
      manufacturers: [
        { id: 3, name: 'Gundlach', image: 'manufacturers/gundlach.png', url: 'https://example.com/gundlach' },
        { id: 5, name: 'Maxxi Floors', image: '', url: '' },
        { id: 7, name: 'Orcon', image: 'manufacturers/orcon-missing.png', url: '' },
        { id: 9, name: 'Nuvelle', image: '', url: '' },
        { id: 11, name: 'Bona', image: '', url: '' },
        { id: 13, name: 'Vision Cabinet Source', image: '', url: '' },
        { id: 15, name: 'Ardex', image: '', url: '' }
      ],
      options: [
        { id: 1, name: 'Color', sort_order: 1, type: 'Dropdown', type_id: 0 },
        { id: 2, name: 'Size', sort_order: 2, type: 'Dropdown', type_id: 0 },
        { id: 3, name: 'Finish', sort_order: 3, type: 'Radio', type_id: 2 }
      ],
      option_values: [
        { id: 1, name: 'Honey Pecan', option_id: 1, option_count: 1, option_name: 'Color', sort_order: 1 },
        { id: 2, name: 'Summer Pearl', option_id: 1, option_count: 1, option_name: 'Color', sort_order: 2 },
        { id: 3, name: 'White Shaker', option_id: 3, option_count: 1, option_name: 'Finish', sort_order: 3 },
        { id: 4, name: 'Storm Grey', option_id: 3, option_count: 1, option_name: 'Finish', sort_order: 4 },
        { id: 5, name: '12x24', option_id: 2, option_count: 1, option_name: 'Size', sort_order: 5 },
        { id: 6, name: 'Matte', option_id: 3, option_count: 1, option_name: 'Finish', sort_order: 6 },
        { id: 7, name: '- Please Choose -', option_id: 1, option_count: 1, option_name: 'Color', sort_order: 0 },
        { id: 8, name: '- Please Choose -', option_id: 2, option_count: 1, option_name: 'Size', sort_order: 0 }
      ],
      attributes: [
        { id: 1, products_id: 104, model: 'DENRCU1', option: 'Color', value: 'Honey Pecan', price: '0.00', prefix: '+', weight: '0', weight_prefix: '+', sort_order: 1 },
        { id: 2, products_id: 102, model: 'LQ5182-5', option: 'Color', value: 'Summer Pearl', price: '0.00', prefix: '+', weight: '0', weight_prefix: '+', sort_order: 1 },
        { id: 3, products_id: 106, model: 'VS-WS36', option: 'Finish', value: 'White Shaker', price: '0.00', prefix: '+', weight: '0', weight_prefix: '+', sort_order: 1 },
        { id: 4, products_id: 106, model: 'VS-WS36', option: 'Finish', value: 'Storm Grey', price: '15.00', prefix: '+', weight: '0', weight_prefix: '+', sort_order: 2 },
        { id: 5, products_id: 101, model: '101-SK', option: 'Size', value: '12x24', price: '2.50', prefix: '+', weight: '0.2', weight_prefix: '+', sort_order: 1 }
      ],
      media: products.map(p => ({ id: p.id, model: p.model, name: p.name, image: p.image, manufacturer: p.manufacturer, status: p.status })),
      coupons: [
        { id: 1, code: 'WELCOME5', name: 'Newsletter 5% off', amount: '5.00', type: 'P', minimum: '0.00', uses_per_coupon: 0, uses_per_user: 1, start_date: '2026-12-01', expire_date: '2027-12-31', active: 'Y', restrict_products: '', restrict_categories: '' },
        { id: 2, code: 'TRADE10', name: 'Trade counter $10 off $100', amount: '10.00', type: 'F', minimum: '100.00', uses_per_coupon: 50, uses_per_user: 1, start_date: '2026-12-01', expire_date: '2027-01-31', active: 'Y', restrict_products: '', restrict_categories: '1' },
        { id: 3, code: 'FREESHIP', name: 'Free shipping weekend', amount: '0.00', type: 'S', minimum: '50.00', uses_per_coupon: 0, uses_per_user: 0, start_date: '2026-12-18', expire_date: '2026-12-21', active: 'N', restrict_products: '', restrict_categories: '' }
      ],
      specials: [
        { id: 1, products_id: 103, model: '11024', name: 'Orcon CT-7 DS Double Stick Seam Tape', price: '29.99', expires_date: '2026-12-31', status: 1 },
        { id: 2, products_id: 107, model: 'AR-50LB', name: 'Ardex Feather Finish 10lb', price: '42.00', expires_date: '2027-01-15', status: 1 }
      ],
      featured: [
        { id: 1, products_id: 102, model: 'LQ5182-5', name: 'Maxxi Summer Pearl SPC Vinyl Plank', expires_date: '', status: 1 },
        { id: 2, products_id: 101, model: '101-SK', name: 'Gundlach Shark Knife', expires_date: '2027-02-01', status: 1 }
      ],
      orderStatuses: [
        { id: 1, name: 'Pending' }, { id: 2, name: 'Processing' }, { id: 3, name: 'Delivered' }, { id: 4, name: 'Update' }
      ],
      orders: [
        { id: 22805, customer: 'Demo Customer', email: 'demo@example.com', date: '2026-12-15', status: 'Pending', status_id: 1, total: '43.58', currency: 'USD', payment_method: 'Credit Card', shipping_method: 'UPS Ground', customers_id: 1 },
        { id: 22804, customer: 'Sam Builder', email: 'sam@example.com', date: '2026-12-15', status: 'Processing', status_id: 2, total: '657.29', currency: 'USD', payment_method: 'Credit Card', shipping_method: 'UPS Ground', customers_id: 2 },
        { id: 22803, customer: 'Pat Homeowner', email: 'pat@example.com', date: '2026-12-14', status: 'Delivered', status_id: 3, total: '128.40', currency: 'USD', payment_method: 'PayPal', shipping_method: 'Store Pickup', customers_id: 3 },
        { id: 22801, customer: 'Quote Only', email: 'quote@example.com', date: '2026-12-13', status: 'Pending', status_id: 1, total: '727.10', currency: 'USD', payment_method: 'Quote Only', shipping_method: 'Freight', customers_id: 4 }
      ],
      customers: [
        { id: 1, firstname: 'Demo', lastname: 'Customer', email: 'demo@example.com', telephone: '555-0100', created: '2026-12-15', newsletter: 1, group: 'Retail' },
        { id: 2, firstname: 'Sam', lastname: 'Builder', email: 'sam@example.com', telephone: '555-0102', created: '2026-11-30', newsletter: 0, group: 'Wholesale' },
        { id: 3, firstname: 'Pat', lastname: 'Homeowner', email: 'pat@example.com', telephone: '555-0103', created: '2026-11-12', newsletter: 1, group: 'Retail' },
        { id: 4, firstname: 'Quote', lastname: 'Only', email: 'quote@example.com', telephone: '555-0104', created: '2026-10-28', newsletter: 0, group: 'Retail' }
      ],
      configuration: [
        cfg('STORE_NAME', 'Store Name', 'Demo Flooring & Supplies', 'My Store', 'The name of the store'),
        cfg('STORE_OWNER_EMAIL_ADDRESS', 'Store Owner Email', 'owner@example.com', 'My Store', 'Email address of store owner'),
        cfg('STORE_COUNTRY', 'Country', '223', 'My Store', 'Country code (223 = United States)'),
        cfg('STORE_ZONE', 'Zone', '18', 'My Store', 'Zone code (18 = Florida)'),
        cfg('DISPLAY_PRICE_WITH_TAX', 'Display Prices with Tax', 'false', 'My Store', 'Show prices including tax'),
        cfg('MAX_DISPLAY_SEARCH_RESULTS', 'Search Results Per Page', '24', 'Maximum Values', 'Products shown per listing page'),
        cfg('MAX_DISPLAY_NEW_PRODUCTS', 'New Products Module', '9', 'Maximum Values', 'New products shown on home page'),
        cfg('IMAGE_REQUIRED', 'Images Required', 'true', 'Images', 'Require an image for products'),
        cfg('SMALL_IMAGE_WIDTH', 'Small Image Width', '300', 'Images', 'Thumbnail width in pixels'),
        cfg('SMALL_IMAGE_HEIGHT', 'Small Image Height', '209', 'Images', 'Thumbnail height in pixels'),
        cfg('EMAIL_TRANSPORT', 'E-Mail Transport Method', 'PHP', 'E-Mail Options', 'How mail is sent'),
        cfg('EMAIL_FROM', 'Send E-Mails From', 'sales@example.com', 'E-Mail Options', 'From address for store mail'),
        cfg('SMTP_MAIL_PASSWORD', 'SMTP Password', '••••••••', 'E-Mail Options', 'Masked — edit in Zen Cart admin', 1),
        cfg('DEFAULT_CURRENCY', 'Default Currency', 'USD', 'Localization', 'Currency used by default'),
        cfg('DEFAULT_LANGUAGE', 'Default Language', 'en', 'Localization', 'Language used by default'),
        cfg('SHIPPING_ORIGIN_ZIP', 'Shipping Origin ZIP', '34652', 'Shipping/Packaging', 'ZIP code packages ship from'),
        cfg('SHIPPING_BOX_WEIGHT', 'Package Tare Weight', '3', 'Shipping/Packaging', 'Added weight for packaging (lbs or %)'),
        cfg('SHIPPING_MAX_WEIGHT', 'Maximum Package Weight', '70', 'Shipping/Packaging', 'Heaviest single package (lbs)')
      ],
      configGroups: [
        { id: 1, title: 'My Store' }, { id: 2, title: 'Maximum Values' }, { id: 3, title: 'Images' },
        { id: 4, title: 'E-Mail Options' }, { id: 5, title: 'Localization' }, { id: 6, title: 'Shipping/Packaging' }
      ],
      modules: {
        shipping: {
          installed: ['zenx_shipping', 'storepickup'],
          items: [
            cfg('MODULE_SHIPPING_ZENX_STATUS', 'Enable zenX Shipping', 'True', 'Shipping Modules', 'Turn the shipping module on/off'),
            cfg('MODULE_SHIPPING_ZENX_FREE_OVER', 'Free Shipping Threshold (tools)', '100', 'Shipping Modules', 'Eligible subtotal for free shipping'),
            cfg('MODULE_SHIPPING_ZENX_API_KEY', 'ShipStation API Key', '••••••••', 'Shipping Modules', 'Masked — edit in Zen Cart admin', 1),
            cfg('MODULE_SHIPPING_STOREPICKUP_STATUS', 'Enable Store Pickup', 'True', 'Shipping Modules', ''),
            cfg('MODULE_SHIPPING_STOREPICKUP_COST', 'Store Pickup Cost', '0.00', 'Shipping Modules', '')
          ]
        },
        payment: {
          installed: ['authorizenet_aim', 'paypalwpp', 'quote'],
          items: [
            cfg('MODULE_PAYMENT_AUTHORIZENET_AIM_STATUS', 'Enable Authorize.Net (AIM)', 'True', 'Payment Modules', ''),
            cfg('MODULE_PAYMENT_AUTHORIZENET_AIM_LOGIN', 'Authorize.Net Login ID', '••••••••', 'Payment Modules', 'Masked — edit in Zen Cart admin', 1),
            cfg('MODULE_PAYMENT_PAYPALWPP_STATUS', 'Enable PayPal Website Payments Pro', 'True', 'Payment Modules', ''),
            cfg('MODULE_PAYMENT_QUOTE_STATUS', 'Enable Quote Only', 'True', 'Payment Modules', '')
          ]
        },
        order_total: {
          installed: ['ot_subtotal', 'ot_shipping', 'ot_coupon', 'ot_tax', 'ot_total'],
          items: [
            cfg('MODULE_ORDER_TOTAL_SUBTOTAL_STATUS', 'Display Sub-Total', 'true', 'Order Total Modules', ''),
            cfg('MODULE_ORDER_TOTAL_SHIPPING_STATUS', 'Display Shipping', 'true', 'Order Total Modules', ''),
            cfg('MODULE_ORDER_TOTAL_COUPON_STATUS', 'Discount Coupon', 'true', 'Order Total Modules', ''),
            cfg('MODULE_ORDER_TOTAL_TAX_STATUS', 'Display Tax', 'true', 'Order Total Modules', ''),
            cfg('MODULE_ORDER_TOTAL_TOTAL_STATUS', 'Display Total', 'true', 'Order Total Modules', '')
          ]
        }
      },
      zones: [
        { id: 1, name: 'Florida', description: 'FL sales tax zone' },
        { id: 2, name: 'United States', description: 'All US shipping' },
        { id: 3, name: 'Local Pickup', description: 'Store pickup area' }
      ],
      zoneDetail: [
        { zone: 'Florida', country: 'United States', state: 'Florida', tax_rate: '7.0000%', tax_class: 'Taxable Goods' },
        { zone: 'United States', country: 'United States', state: 'All zones', tax_rate: '—', tax_class: '—' }
      ],
      reports: {
        summary: { total_sales: '48210.55', total_orders: 312, total_customers: 428, total_products: 55453,
          active_products: 54120, sales_today: '612.40', orders_today: 4, sales_this_month: '9840.12',
          orders_this_month: 61, average_order: '154.52' },
        sales_by_day: [
          { date: '2026-12-09', orders: 3, total: '412.10' }, { date: '2026-12-10', orders: 5, total: '890.44' },
          { date: '2026-12-11', orders: 2, total: '231.90' }, { date: '2026-12-12', orders: 6, total: '1402.75' },
          { date: '2026-12-13', orders: 4, total: '657.29' }, { date: '2026-12-14', orders: 7, total: '1875.60' },
          { date: '2026-12-15', orders: 4, total: '612.40' }
        ],
        sales_by_month: [
          { month: '2026-09', orders: 48, total: '7210.00' }, { month: '2026-10', orders: 55, total: '8435.20' },
          { month: '2026-11', orders: 71, total: '11240.85' }, { month: '2026-12', orders: 61, total: '9840.12' }
        ],
        top_products: [
          { id: 102, model: 'LQ5182-5', name: 'Maxxi Summer Pearl SPC Vinyl Plank', sold: 1420, revenue: '3819.80' },
          { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', sold: 38, revenue: '828.02' },
          { id: 103, model: '11024', name: 'Orcon CT-7 DS Seam Tape', sold: 15, revenue: '518.70' },
          { id: 105, model: 'BHK-A', name: 'Bona Hardwood Floor Cleaner 32oz', sold: 22, revenue: '285.78' }
        ],
        low_stock: [
          { id: 107, model: 'AR-50LB', name: 'Ardex Feather Finish 10lb', quantity: 3 },
          { id: 101, model: '101-SK', name: 'Gundlach Shark Knife', quantity: 7 },
          { id: 103, model: '11024', name: 'Orcon CT-7 DS Seam Tape', quantity: 12 }
        ],
        orders_by_status: [
          { status: 'Pending', orders: 6 }, { status: 'Processing', orders: 3 },
          { status: 'Delivered', orders: 298 }, { status: 'Update', orders: 5 }
        ],
        top_customers: [
          { id: 2, name: 'Sam Builder', email: 'sam@example.com', orders: 14, total: '6210.45' },
          { id: 3, name: 'Pat Homeowner', email: 'pat@example.com', orders: 5, total: '1980.20' },
          { id: 1, name: 'Demo Customer', email: 'demo@example.com', orders: 3, total: '412.66' }
        ],
        category_counts: [
          { id: 13, name: 'Vinyl Plank', products: 4210 }, { id: 14, name: 'Carpet', products: 3890 },
          { id: 1, name: 'Tools & Supplies', products: 12450 }, { id: 20, name: 'Cabinets', products: 6120 }
        ]
      }
      ,
      books: {
        ok: true, available: true,
        accounts: [
          { id: 1, name: 'Operating', bank_name: 'Wells Fargo', account_type: 'checking', account_last4: '4821', opening_balance_cents: 57525, balance_cents: 182450, next_check_number: 1043 },
          { id: 2, name: 'PayPal', bank_name: 'PayPal', account_type: 'paypal', account_last4: '', opening_balance_cents: 10000, balance_cents: 10000, next_check_number: null },
          { id: 3, name: 'Cash Drawer', bank_name: '', account_type: 'cash', account_last4: '', opening_balance_cents: 34700, balance_cents: 34700, next_check_number: null },
          { id: 4, name: 'Savings', bank_name: 'Wells Fargo', account_type: 'savings', account_last4: '9034', opening_balance_cents: 8233, balance_cents: 8233, next_check_number: null }
        ],
        vendors: [
          { id: 1, name: 'Gundlach', email: 'orders@example.com', phone: '555-0111', default_category: 'Inventory', open_cents: 36293, payee_type: 'vendor' },
          { id: 2, name: 'Southland Floors (SFI)', email: 'sales@example.com', phone: '555-0112', default_category: 'Inventory', open_cents: 0, payee_type: 'vendor' },
          { id: 3, name: 'Vision Cabinet Source', email: 'dealer@example.com', phone: '555-0113', default_category: 'Inventory', open_cents: 108164, payee_type: 'vendor' },
          { id: 4, name: 'William M. Bird', email: 'orders@example.com', phone: '555-0114', default_category: 'Inventory', open_cents: 0, payee_type: 'vendor' },
          { id: 5, name: 'Pelican', email: 'sales@example.com', phone: '555-0115', default_category: 'Inventory', open_cents: 40700, payee_type: 'vendor' }
        ],
        bills: [
          { id: 1, vendor_id: 1, vendor_name: 'Gundlach', invoice_number: 'INV752657', bill_date: '2026-12-10', due_date: '2026-12-24', amount_cents: 36293, amount_paid_cents: 0, balance_cents: 36293, status: 'open', memo: 'Shark knives + seam tape' },
          { id: 2, vendor_id: 3, vendor_name: 'Vision Cabinet Source', invoice_number: 'V-8841', bill_date: '2026-12-04', due_date: '2026-12-18', amount_cents: 108164, amount_paid_cents: 0, balance_cents: 108164, status: 'open', memo: 'Cabinet order 22775' },
          { id: 3, vendor_id: 5, vendor_name: 'Pelican', invoice_number: 'INV74798', bill_date: '2026-11-28', due_date: '2026-12-12', amount_cents: 40700, amount_paid_cents: 0, balance_cents: 40700, status: 'overdue', memo: 'Tile + setting materials' },
          { id: 4, vendor_id: 2, vendor_name: 'Southland Floors (SFI)', invoice_number: 'SFI-2210', bill_date: '2026-11-20', due_date: '2026-12-04', amount_cents: 245000, amount_paid_cents: 245000, balance_cents: 0, status: 'paid', memo: 'Carpet roll order' },
          { id: 5, vendor_id: 4, vendor_name: 'William M. Bird', invoice_number: 'WB-5521', bill_date: '2026-12-01', due_date: '2026-12-15', amount_cents: 18744, amount_paid_cents: 18744, balance_cents: 0, status: 'paid', memo: 'MetroFlor cartons' }
        ],
        register: [
          { id: 1, account_id: 1, entry_date: '2026-12-15', type: 'check', payee_or_source: 'Cabinet Warehouse Plus', memo: 'Vanity + top', amount_cents: -35611, check_number: '1042', status: 'uncleared', source_ref: 'bill:demo' },
          { id: 2, account_id: 1, entry_date: '2026-12-12', type: 'check', payee_or_source: 'Installer payroll', memo: 'Weekly install pay', amount_cents: -53771, check_number: '1041', status: 'uncleared', source_ref: 'payroll:2' },
          { id: 3, account_id: 1, entry_date: '2026-12-14', type: 'deposit', payee_or_source: 'Order 22803', memo: 'Store order payment', amount_cents: 12840, check_number: '', status: 'cleared', source_ref: 'order:22803' },
          { id: 4, account_id: 2, entry_date: '2026-12-14', type: 'deposit', payee_or_source: 'Order 22803 (PayPal)', memo: 'PayPal receipt', amount_cents: 12840, check_number: '', status: 'cleared', source_ref: 'order:22803' },
          { id: 5, account_id: 3, entry_date: '2026-12-15', type: 'expense', payee_or_source: 'Pizza', memo: 'Cash taken from drawer', amount_cents: -2400, check_number: '', status: 'cleared', source_ref: '' },
          { id: 6, account_id: 1, entry_date: '2026-12-05', type: 'check', payee_or_source: 'Florida Dept of Revenue', memo: 'Back sales tax payment', amount_cents: -50000, check_number: '1040', status: 'cleared', source_ref: '' }
        ],
        pay_runs: [
          { id: 1, account_id: 1, pay_date: '2026-12-05', period_start: '2026-11-29', period_end: '2026-12-05', frequency: 'weekly', status: 'paid', employee_count: 2, net_cents: 38249, gross_cents: 41000 },
          { id: 2, account_id: 1, pay_date: '2026-12-12', period_start: '2026-12-06', period_end: '2026-12-12', frequency: 'weekly', status: 'paid', employee_count: 2, net_cents: 53771, gross_cents: 56500 },
          { id: 3, account_id: 1, pay_date: '2026-12-19', period_start: '2026-12-13', period_end: '2026-12-19', frequency: 'weekly', status: 'draft', employee_count: 2, net_cents: 0, gross_cents: 0 }
        ],
        mapping: [
          { entity_type: 'order', store_id: 22803, books_id: 3, last_sync: '2026-12-14 10:22' },
          { entity_type: 'customer', store_id: 1, books_id: 11, last_sync: '2026-12-14 10:20' },
          { entity_type: 'customer', store_id: 2, books_id: 12, last_sync: '2026-12-14 10:20' },
          { entity_type: 'product', store_id: 101, books_id: 501, last_sync: '2026-12-13 09:15' },
          { entity_type: 'vendor', store_id: 3, books_id: 1, last_sync: '2026-12-12 08:40' }
        ],
        summary: { accounts_total_cents: 235383, open_bills_cents: 185157, open_bills_count: 3,
          uncleared_checks_count: 2, uncleared_checks_total_cents: 89382,
          uncleared_deposits_count: 0, uncleared_deposits_total_cents: 0,
          upcoming_bills: [
            { id: 2, vendor_name: 'Vision Cabinet Source', invoice_number: 'V-8841', due_date: '2026-12-18', balance_cents: 108164 },
            { id: 1, vendor_name: 'Gundlach', invoice_number: 'INV752657', due_date: '2026-12-24', balance_cents: 36293 }
          ],
          upcoming_bills_cents: 144457, overdue_bills_cents: 40700, overdue_bills_count: 1 }
      },

      meta: {
        product_types: [
          { id: 1, name: 'Product - General', handler: 'product', allow_add_to_cart: 'Y' },
          { id: 2, name: 'Product - Music', handler: 'product_music', allow_add_to_cart: 'Y' },
          { id: 3, name: 'Document - General', handler: 'document_general', allow_add_to_cart: 'N' },
          { id: 4, name: 'Document - Product', handler: 'document_product', allow_add_to_cart: 'N' },
          { id: 5, name: 'Product - Free Shipping', handler: 'product_free_shipping', allow_add_to_cart: 'Y' }
        ],
        salemakers: [
          { id: 1, name: 'Spring Flooring Sale', deduction_value: 10, deduction_type: 0, pricelist: 0, category: '9', date_start: '2026-03-01', date_end: '2026-03-31', status: 1 },
          { id: 2, name: 'Tools Week 5% Off', deduction_value: 5, deduction_type: 0, pricelist: 0, category: '1', date_start: '2026-12-01', date_end: '2026-12-31', status: 1 },
          { id: 3, name: 'Cabinet Clearance $50 Off', deduction_value: 50, deduction_type: 1, pricelist: 0, category: '20', date_start: '2026-11-01', date_end: '2026-11-30', status: 0 }
        ],
        languages: [
          { id: 1, name: 'English', code: 'en', image: 'icon.gif', directory: 'english', sort_order: 1 },
          { id: 2, name: 'Español', code: 'es', image: 'icon.gif', directory: 'spanish', sort_order: 2 }
        ],
        currencies: [
          { id: 1, title: 'US Dollar', code: 'USD', symbol_left: '$', symbol_right: '', decimal_point: '.', thousands_point: ',', decimal_places: 2, value: 1 },
          { id: 2, title: 'Euro', code: 'EUR', symbol_left: '€', symbol_right: '', decimal_point: ',', thousands_point: '.', decimal_places: 2, value: 0.92 },
          { id: 3, title: 'Canadian Dollar', code: 'CAD', symbol_left: '$', symbol_right: '', decimal_point: '.', thousands_point: ',', decimal_places: 2, value: 1.36 }
        ],
        tax_classes: [
          { id: 1, title: 'Taxable Goods', description: 'The following types of products are included' },
          { id: 2, title: 'Non-Taxable', description: 'No tax charged' }
        ],
        tax_rates: [
          { id: 1, zone_id: 1, tax_class_id: 1, tax_priority: 1, tax_rate: 7.0, tax_description: 'FL TAX 7.0%', last_modified: '2026-12-01' },
          { id: 2, zone_id: 2, tax_class_id: 1, tax_priority: 1, tax_rate: 0, tax_description: 'Out of state 0%', last_modified: '2026-12-01' }
        ],
        geo_zones: [
          { id: 1, name: 'Florida', description: 'FL sales tax zone', last_modified: '2026-12-01' },
          { id: 2, name: 'United States', description: 'All US shipping', last_modified: '2026-12-01' },
          { id: 3, name: 'Local Pickup', description: 'Store pickup area', last_modified: '2026-12-01' }
        ],
        countries: [
          { id: 223, name: 'United States', iso_code_2: 'US', iso_code_3: 'USA' },
          { id: 38, name: 'Canada', iso_code_2: 'CA', iso_code_3: 'CAN' },
          { id: 138, name: 'Mexico', iso_code_2: 'MX', iso_code_3: 'MEX' }
        ],
        order_statuses: [
          { id: 1, name: 'Pending' }, { id: 2, name: 'Processing' }, { id: 3, name: 'Delivered' }, { id: 4, name: 'Update' }
        ]
      },
      emailTemplates: [
        { id: 'welcome', name: 'Welcome Email', path: 'email/email_template_welcome.html', type: 'html',
          modified: '2026-12-10', writable: true, placeholders: ['$EMAIL_SUBJECT', '$EMAIL_MESSAGE_HTML', '$EMAIL_FIRST_NAME'],
          content: '<html><body><h1>Welcome, $EMAIL_FIRST_NAME!</h1><p>$EMAIL_MESSAGE_HTML</p><p>Thanks for shopping with us.</p></body></html>' },
        { id: 'order_status', name: 'Order Status Update', path: 'email/email_template_order_status.html', type: 'html',
          modified: '2026-12-12', writable: true, placeholders: ['$EMAIL_SUBJECT', '$EMAIL_TEXT_ORDER_NUMBER', '$EMAIL_TEXT_STATUS_PLEASE_REPLY'],
          content: '<html><body><h1>$EMAIL_SUBJECT</h1><p>Order $EMAIL_TEXT_ORDER_NUMBER has been updated.</p><p>$EMAIL_TEXT_STATUS_PLEASE_REPLY</p></body></html>' },
        { id: 'checkout', name: 'Checkout Confirmation', path: 'email/email_template_checkout.html', type: 'html',
          modified: '2026-11-28', writable: true, placeholders: ['$EMAIL_SUBJECT', '$EMAIL_ORDER_NUMBER', '$EMAIL_TEXT_INVOICE_URL'],
          content: '<html><body><h1>Order Confirmation</h1><p>Order number: $EMAIL_ORDER_NUMBER</p><p>Invoice: $EMAIL_TEXT_INVOICE_URL</p></body></html>' },
        { id: 'password_new', name: 'Password Reset (text)', path: 'email/email_template_password_new.txt', type: 'text',
          modified: '2026-10-15', writable: false, placeholders: ['$EMAIL_SUBJECT', '$EMAIL_PASSWORD'],
          content: '$EMAIL_SUBJECT\n\nYour new password is: $EMAIL_PASSWORD\n\nPlease log in and change it.' }
      ],
      adminUsers: [
        { id: 1, name: 'Store Owner', email: 'owner@example.com', profile_id: 1, profile_name: 'Superuser', last_login: '2026-12-16 09:12' },
        { id: 2, name: 'Store Manager', email: 'manager@example.com', profile_id: 2, profile_name: 'Manager', last_login: '2026-12-16 08:40' },
        { id: 3, name: 'Counter Help', email: 'counter@example.com', profile_id: 3, profile_name: 'Sales', last_login: '2026-12-15 15:02' }
      ],
      adminProfiles: [
        { id: 1, name: 'Superuser', users: 1 },
        { id: 2, name: 'Manager', users: 1 },
        { id: 3, name: 'Sales', users: 1 }
      ],
      adminProfilePages: {
        available: [
          { page_key: 'customers', page_name: 'Customers' }, { page_key: 'orders', page_name: 'Orders' },
          { page_key: 'categories', page_name: 'Categories / Products' }, { page_key: 'manufacturers', page_name: 'Manufacturers' },
          { page_key: 'coupon_admin', page_name: 'Coupon Admin' }, { page_key: 'salemaker', page_name: 'SaleMaker' },
          { page:  'configuration', page_name: 'Configuration' }, { page_key: 'modules', page_name: 'Modules' },
          { page_key: 'tools', page_name: 'Tools' }, { page_key: 'reports', page_name: 'Reports' }
        ],
        pagesByProfile: {
          1: ['customers', 'orders', 'categories', 'manufacturers', 'coupon_admin', 'salemaker', 'configuration', 'modules', 'tools', 'reports'],
          2: ['customers', 'orders', 'categories', 'manufacturers', 'coupon_admin', 'salemaker', 'reports'],
          3: ['customers', 'orders']
        }
      },
      imageDiagnosticsFiles: [
        { path: 'gundlach/shark-knife.jpg', size: 48210, modified: '2026-12-10 09:12:00' },
        { path: 'gundlach/shark-knife_01.jpg', size: 39100, modified: '2026-12-10 09:13:00' },
        { path: 'gundlach/shark-knife_MED.jpg', size: 18200, modified: '2026-12-10 09:13:00' },
        { path: 'gundlach/shark-knife_LRG.jpg', size: 96400, modified: '2026-12-10 09:13:00' },
        { path: 'maxxi/summer-pearl.jpg', size: 51200, modified: '2026-12-11 10:00:00' },
        { path: 'maxxi/summer-pearl_01.jpg', size: 44800, modified: '2026-12-11 10:01:00' },
        { path: 'bona/cleaner.jpg', size: 27400, modified: '2026-12-09 08:30:00' },
        { path: 'old/sample.jpg', size: 12300, modified: '2026-10-01 08:00:00' },
        { path: 'categories/flooring.jpg', size: 33100, modified: '2026-12-08 11:00:00' },
        { path: 'manufacturers/gundlach.png', size: 8400, modified: '2026-12-08 11:05:00' },
        { path: 'no_image.jpg', size: 2100, modified: '2026-01-01 00:00:00' },
        { path: 'orphan-old-banner.jpg', size: 187000, modified: '2025-06-14 12:00:00' },
        { path: 'categories/unused-cat.jpg', size: 25600, modified: '2025-08-02 12:00:00' },
        { path: 'shark-knife.jpg', size: 47000, modified: '2025-09-19 12:00:00' }
      ],
      diagnostics: {
        zen_cart_version: '2.1.0 (demo)', php_version: '8.2.36', mysql_version: '10.11.6-MariaDB',
        server: 'Apache (demo)', database: 'demo_store', database_size_mb: 412,
        products: 8, categories: 8, customers: 4, orders: 4,
        cache_writable: true, images_writable: true, logs_writable: true,
        https: true, plugin_version: '3.2.0'
      },
      compatibility: { checks: [
        { name: 'PHP version >= 8.0', ok: true, detail: 'PHP 8.2.36' },
        { name: 'MySQL / MariaDB reachable', ok: true, detail: '10.11.6-MariaDB' },
        { name: 'Store Manager plugin tables', ok: true, detail: 'API actions responding' },
        { name: 'Image directory writable', ok: true, detail: 'images/ writable' },
        { name: 'Cache directory writable', ok: true, detail: 'cache/ writable' },
        { name: 'HTTPS enabled', ok: true, detail: 'Store URL is https' },
        { name: 'Email transport configured', ok: false, detail: 'Demo: check Configuration → E-Mail Options' }
      ]},
      logs: {
        program: [
          { time: '2026-12-16 09:12', level: 'info', message: 'Store Manager API ping OK (demo)' },
          { time: '2026-12-16 08:40', level: 'info', message: 'Admin login: Store Manager (demo)' },
          { time: '2026-12-15 17:03', level: 'warn', message: 'Demo warning: image missing for product 108' }
        ],
        import: [
          { time: '2026-12-15 10:22', level: 'info', message: 'Imported 50 product rows, 48 matched (demo)' },
          { time: '2026-12-14 09:10', level: 'info', message: 'Imported 12 customer rows (demo)' }
        ],
        sql: [
          { time: '2026-12-16 09:12', level: 'info', message: 'SELECT COUNT(*) FROM products — 3ms (demo)' },
          { time: '2026-12-15 16:44', level: 'warn', message: 'Slow query 1.2s: orders report (demo)' }
        ],
        outgoing: [
          { time: '2026-12-15 14:31', to: 'demo@example.com', subject: 'Order Update #22805', status: 'sent' },
          { time: '2026-12-14 11:05', to: 'pat@example.com', subject: 'Order Confirmation #22803', status: 'sent' },
          { time: '2026-12-13 09:58', to: 'quote@example.com', subject: 'Your quote from Demo Flooring', status: 'sent' }
        ]
      },
      backups: [
        { file: 'db_demo_2026-12-16_01-01.sql.gz', size: 18432000, modified: '2026-12-16 01:01' },
        { file: 'db_demo_2026-12-15_01-01.sql.gz', size: 18391000, modified: '2026-12-15 01:01' },
        { file: 'db_demo_manual_2026-12-14.sql', size: 52100000, modified: '2026-12-14 16:20' }
      ],
      autobackup: { enabled: true, frequency: 'daily', keep: 7 },
      rawTables: [
        { table: 'products', rows: 8 }, { table: 'categories', rows: 8 },
        { table: 'customers', rows: 4 }, { table: 'orders', rows: 4 },
        { table: 'configuration', rows: 18 }, { table: 'manufacturers', rows: 7 }
      ],
      rawTableData: {
        products: {
          columns: ['products_id', 'products_model', 'products_price', 'products_quantity', 'products_status'],
          pk: 'products_id',
          rows: products.map(p => ({ products_id: p.id, products_model: p.model, products_price: p.price, products_quantity: p.quantity, products_status: p.status }))
        },
        categories: {
          columns: ['categories_id', 'parent_id', 'categories_status', 'sort_order'],
          pk: 'categories_id',
          rows: [
            { categories_id: 9, parent_id: 0, categories_status: 1, sort_order: 1 },
            { categories_id: 13, parent_id: 9, categories_status: 1, sort_order: 2 },
            { categories_id: 1, parent_id: 0, categories_status: 1, sort_order: 4 }
          ]
        }
      },
      ftpQueue: [
        { time: '2026-12-15 10:22', file: 'products-import.csv', target: 'uploads/', status: 'done' },
        { time: '2026-12-14 09:10', file: 'shark-knife.jpg', target: 'images/', status: 'done' }
      ],
      shippingLabels: {
        available: true,
        labels: [
          { id: 'demo-label-1', order_id: 22803, carrier: 'USPS', service: 'Priority Mail', tracking: '9400100000000000000000', cost: 8.80, created: '2026-12-14' }
        ],
        note: 'Demo labels — connect a store with zenX Shipping for live labels.'
      },
      melio: {
        ok: true, available: true, version: 'v1.0.0',
        settings: { enabled: '0', environment: 'sandbox', default_rail: 'ach',
          api_key_set: false, webhook_secret_set: false, require_approval: '1' },
        counts: { draft: 1, approved: 1, sent: 0, paid: 0, failed: 0, open_bills: 2 },
        open_bills: [
          { bill_id: 21, vendor_id: 5, vendor_name: 'Gundlach', invoice_number: 'INV-1042', due_date: '2026-12-28', balance_cents: 71910 },
          { bill_id: 22, vendor_id: 6, vendor_name: 'Taylor Tools', invoice_number: 'INV-2210', due_date: '2027-01-02', balance_cents: 125000 }
        ],
        payments: [
          { payment_id: 2, bill_id: 19, vendor_name: 'Boone', invoice_number: 'INV-881', amount_cents: 45200, rail: 'ach', status: 'approved', created_by: 'Demo' },
          { payment_id: 1, bill_id: 18, vendor_name: 'SFI', invoice_number: 'INV-770', amount_cents: 98350, rail: 'ach', status: 'draft', created_by: 'Demo' }
        ],
        audit: [ { created_at: '2026-12-22 20:40', admin_name: 'Demo', action: 'draft_created', detail: 'Local draft only, nothing sent.' } ]
      },
      checkComposer: {
        ok: true, available: true,
        settings: { enabled: '1', payee_name: 'Demo Flooring Co', check_style: 'voucher_top', require_confirmations: '1' },
        counts: { awaiting: 1, printed: 1, deposited: 1, cleared: 3, returned: 0, voided: 0 },
        awaiting: [
          { orders_id: 22849, customers_name: 'Patrick Example', order_total: 8910.92, date_purchased: '2026-12-22 19:24', draft_number: null, draft_status: null }
        ],
        drafts: [
          { draft_id: 3, draft_number: 1003, orders_id: 22840, customer_name: 'Jane Example', payee_name: 'Demo Flooring Co', amount: 1240.00, status: 'deposited', expected_clear_date: '2026-12-29', printed_at: '2026-12-22 10:05', printed_by: 'Demo' },
          { draft_id: 2, draft_number: 1002, orders_id: 22831, customer_name: 'Bob Example', payee_name: 'Demo Flooring Co', amount: 860.50, status: 'printed', printed_at: '2026-12-22 09:12', printed_by: 'Demo' }
        ],
        clients: [ { client_id: 1, name: 'Patrick Example' } ],
        banks: [ { bank_id: 1, name: 'Example Bank' } ],
        payees: [ { payee_id: 1, name: 'Demo Flooring Co' } ],
        recurring: []
      },
      plugins: [
        { id: 'zenx_shipping', name: 'zenX Shipping', version: '1.0.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'ShipStation rates, freight and pickup at checkout' },
        { id: 'zen_books', name: 'Zen Books', version: '1.0.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'Accounts, bills, register and payroll inside Zen Cart' },
        { id: 'zenx_admin', name: 'zenX Admin', version: '1.0.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'Modern admin dashboard' },
        { id: 'zenx_floorum', name: 'zenX Floorum', version: '1.0.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'Community forum' },
        { id: 'zenx_house_credit', name: 'zenX House Credit', version: '1.0.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'House accounts with credit limits' },
        { id: 'zenx_store_manager', name: 'zenX Store Manager', version: '3.2.0', status: 'enabled', type: 'zenX', source: 'zc_plugins', author: 'JNS Flooring', description: 'Desktop store manager companion API' },
        { id: 'ceon_uri_mapping', name: 'Ceon URI Mapping', version: '5.0.0', status: 'enabled', type: 'third-party', source: 'zc_plugins', author: 'Ceon', description: 'Pretty URLs' },
        { id: 'image_handler', name: 'Image Handler', version: '5.3.0', status: 'enabled', type: 'third-party', source: 'zc_plugins', author: 'Zen Cart community', description: 'Product image resizing and zoom' },
        { id: 'posm', name: 'Products Options Stock Manager (POSM)', version: '5.0.0', status: 'enabled', type: 'third-party', source: 'zc_plugins', author: 'Zen Cart community', description: 'Stock per attribute combination' },
        { id: 'zx_pos', name: 'ZX POS', version: '2.0.0', status: 'enabled', type: 'third-party', source: 'includes', author: 'Leonard Blauhorn', description: 'Point of sale for walk-in customers' },
        { id: 'authorizenet_accept', name: 'Authorize.Net Accept', version: '1.0.0', status: 'enabled', type: 'third-party', source: 'modules/payment', author: 'Authorize.Net', description: 'Card payments' },
        { id: 'paypalwpp', name: 'PayPal Website Payments Pro', version: '1.0.0', status: 'enabled', type: 'core-module', source: 'modules/payment', author: 'Zen Cart', description: 'PayPal checkout' },
        { id: 'storepickup', name: 'Store Pickup', version: '1.0.0', status: 'disabled', type: 'core-module', source: 'modules/shipping', author: 'Zen Cart', description: 'Pickup shipping module (replaced by zenX Shipping)' },
        { id: 'ot_coupon', name: 'Discount Coupon', version: '1.0.0', status: 'enabled', type: 'core-module', source: 'modules/order_total', author: 'Zen Cart', description: 'Coupon order total' }
      ],
      pluginSummary: { total: 14, enabled: 13, zenx: 6, third_party: 5, core_modules: 3 },
      pluginFeatures: { zen_books: true, check_composer: true, melio_payouts: true, recurring_bills: true, payment_fee: true, floorum: true, forum_pro: true, house_credit: true, abandoned_cart: true, adhesive_expiry: false, order_payments: true, store_manager_version: '3.2.0',
        capabilities: ['products', 'categories', 'orders', 'books', 'plugins', 'media-resize', 'email-templates', 'catalog-meta', 'tools', 'users'] }

    };
  }

  // Demo all-database-fields payload (v3.1.0): standard Zen Cart product
  // columns plus a few custom zenX columns, shaped like the plugin API.
  function demoProductFields(p) {
    const f = (table, column, type, value, opts = {}) => ({
      table, column, type, value,
      null: !!opts.null, key: opts.key || '', default: opts.default ?? null,
      extra: opts.extra || '',
      editable: !['products_id', 'language_id'].includes(column)
    });
    const T = 'products', D = 'products_description', M = 'meta_tags_products_description';
    return { id: p.id, language_id: 1, tables: [
      { table: T, row_exists: true, fields: [
        f(T, 'products_id', 'int(11)', p.id, { key: 'PRI', extra: 'auto_increment' }),
        f(T, 'products_type', 'int(11)', 1),
        f(T, 'products_quantity', 'float', p.quantity),
        f(T, 'products_model', 'varchar(64)', p.model, { null: true }),
        f(T, 'products_image', 'varchar(255)', p.image || '', { null: true }),
        f(T, 'products_price', 'decimal(15,4)', p.price),
        f(T, 'products_virtual', 'tinyint(1)', p.virtual || 0),
        f(T, 'products_date_added', 'datetime', (p.date_added || '2026-12-01') + ' 09:00:00', { null: true }),
        f(T, 'products_last_modified', 'datetime', (p.last_modified || '2026-12-15') + ' 10:30:00', { null: true }),
        f(T, 'products_date_available', 'datetime', null, { null: true }),
        f(T, 'products_weight', 'float', p.weight),
        f(T, 'products_status', 'tinyint(1)', p.status),
        f(T, 'products_tax_class_id', 'int(11)', p.tax_class_id || 1),
        f(T, 'manufacturers_id', 'int(11)', p.manufacturer_id || 0),
        f(T, 'products_ordered', 'int(11)', 3),
        f(T, 'products_quantity_order_min', 'float', 1),
        f(T, 'products_quantity_order_units', 'float', 1),
        f(T, 'products_priced_by_attribute', 'tinyint(1)', 0),
        f(T, 'product_is_free', 'tinyint(1)', 0),
        f(T, 'product_is_call', 'tinyint(1)', p.call_for_price || 0),
        f(T, 'products_quantity_mixed', 'tinyint(1)', 1),
        f(T, 'product_is_always_free_shipping', 'tinyint(1)', p.free_shipping || 0),
        f(T, 'products_qty_box_status', 'tinyint(1)', 1),
        f(T, 'products_quantity_order_max', 'float', 0),
        f(T, 'products_sort_order', 'int(11)', 0),
        f(T, 'master_categories_id', 'int(11)', parseInt(String(p.categories || '0').split('|')[0], 10) || 0),
        f(T, 'products_cost', 'decimal(15,4)', +(p.price * 0.72).toFixed(4)),
        f(T, 'products_vendor', 'varchar(64)', p.manufacturer || '', { null: true }),
        f(T, 'products_wholesale', 'varchar(16)', '5%-10%', { null: true })
      ]},
      { table: D, row_exists: true, fields: [
        f(D, 'products_id', 'int(11)', p.id, { key: 'PRI' }),
        f(D, 'language_id', 'int(11)', 1, { key: 'PRI' }),
        f(D, 'products_name', 'varchar(255)', p.name),
        f(D, 'products_description', 'text', '<p>' + p.name + ' — demo description.</p>', { null: true }),
        f(D, 'products_url', 'varchar(255)', '', { null: true }),
        f(D, 'products_viewed', 'int(11)', 42)
      ]},
      { table: M, row_exists: true, fields: [
        f(M, 'products_id', 'int(11)', p.id, { key: 'PRI' }),
        f(M, 'language_id', 'int(11)', 1, { key: 'PRI' }),
        f(M, 'metatags_title', 'varchar(255)', p.name + ' | JNS Flooring', { null: true }),
        f(M, 'metatags_keywords', 'text', p.model + ', ' + (p.manufacturer || ''), { null: true }),
        f(M, 'metatags_description', 'text', 'Buy ' + p.name + ' at JNS Flooring and Supplies.', { null: true })
      ]}
    ]};
  }
  const api = { demoData, demoProductFields };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxDemo = api;
})(typeof window !== 'undefined' ? window : globalThis);
