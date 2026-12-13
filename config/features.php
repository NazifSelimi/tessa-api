<?php

/*
|--------------------------------------------------------------------------
| Switchable features
|--------------------------------------------------------------------------
|
| Every tool an admin can switch off on /admin/features. Core parts of the
| shop (products, orders, users, coupons, stylist requests, settings) are
| always on and are not listed. "area" says who notices when it is off:
| shop = customers/stylists, admin = admin panel only. Turning a feature off
| hides it in the UI and makes its API routes answer "feature off".
|
*/

return [
    'hair_quiz' => [
        'label' => 'Hair quiz',
        'description' => 'Customers answer questions about their hair and get product recommendations (/quiz).',
        'area' => 'shop',
        'default' => true,
    ],
    'referrals' => [
        'label' => 'Referral codes & store credit',
        'description' => 'Business accounts share a code; their clients get a discount and the business earns store credit.',
        'area' => 'shop',
        'default' => true,
    ],
    'bundles' => [
        'label' => 'Offers & bundles',
        'description' => 'Fixed-price sets and multi-product deals shown in the shop and applied at checkout.',
        'area' => 'shop',
        'default' => true,
    ],
    'colour_deals' => [
        'label' => 'Colour deals for salons (pick any shades)',
        'description' => 'Salons pick any shades of a colour line; at 10 / 20 / 30 colours they get a free oxidant and free colours (set the steps on Offers & Bundles).',
        'area' => 'shop',
        'default' => false,
    ],
    'offer_pdf_palette' => [
        'label' => 'PDF colour chart in salon offers',
        'description' => 'A "Види PDF палета" button next to the brand tabs in the salon offer popup opens that brand\'s colour chart; colours tapped in it are added to the picks.',
        'area' => 'shop',
        'default' => false,
    ],
    'holiday_theme' => [
        'label' => 'Holiday theme (1 Dec – 7 Jan)',
        'description' => 'Festive greeting above the top bar (mk / sq / en), soft snow on the home picture and gift ribbons on offer cards. Shows only from 1 December to 7 January and turns itself off after that; switch it off here to end it early.',
        'area' => 'shop',
        'default' => true,
    ],
    'profit_protection' => [
        'label' => 'Profit protection',
        'description' => 'Offers and coupons never take an order below estimated cost + minimum profit (set on Offers & Bundles). Needs real cost prices: with the 65% estimate, salon prices leave no room and every salon discount becomes 0.',
        'area' => 'admin',
        'default' => false,
    ],
    'quick_order' => [
        'label' => 'Business quick order',
        'description' => 'Business accounts order many products fast from one list.',
        'area' => 'shop',
        'default' => true,
    ],
    'admin_emails' => [
        'label' => 'Emails from the admin',
        'description' => 'Write and send emails to customers and business accounts, see every sent / failed email and retry.',
        'area' => 'admin',
        'default' => true,
    ],
    'mcp' => [
        'label' => 'AI assistant connection (MCP)',
        'description' => 'Connect Claude, Cursor or another AI assistant to see orders, stock and to-dos, update stock and draft emails. Free; needs an admin token.',
        'area' => 'admin',
        'default' => true,
    ],
    'whatsapp_auto' => [
        'label' => 'Automatic WhatsApp / Viber messages',
        'description' => 'Send order and status messages to customers on WhatsApp or Viber automatically.',
        'area' => 'admin',
        'default' => true,
    ],
    'order_delete' => [
        'label' => 'Delete orders',
        'description' => 'Move orders to the Trash (restore any time) and delete them forever from there.',
        'area' => 'admin',
        'default' => true,
    ],
    'post_studio' => [
        'label' => 'Post Studio',
        'description' => 'Make Instagram / Facebook / story images from products.',
        'area' => 'admin',
        'default' => true,
    ],
    'content_blocks' => [
        'label' => 'Editable page sections',
        'description' => 'Build homepage and campaign sections without code.',
        'area' => 'admin',
        'default' => true,
    ],
    'image_review' => [
        'label' => 'Product fixes',
        'description' => 'Fix products: add photos and fill in missing details.',
        'area' => 'admin',
        'default' => true,
    ],
    'stylist_invitations' => [
        'label' => 'Business invitations',
        'description' => 'One-time activation links / QR codes to invite businesses.',
        'area' => 'admin',
        'default' => true,
    ],
    'distributors' => [
        'label' => 'Distributor codes',
        'description' => 'Older invitation codes created by distributors.',
        'area' => 'admin',
        'default' => true,
    ],
    'supplier_list' => [
        'label' => 'Supplier list (old)',
        'description' => 'The September supplier price list compared with the catalogue. Replaced by the stock list.',
        'area' => 'admin',
        'default' => true,
    ],
    'messaging' => [
        'label' => 'Viber & WhatsApp messages',
        'description' => 'Message templates, send-to-a-list and the optional automatic WhatsApp on /admin/messages.',
        'area' => 'admin',
        'default' => true,
    ],
    'sales_reports' => [
        'label' => 'Sales reports',
        'description' => 'Revenue, profit, best sellers, customers, codes and slow stock for any period on /admin/reports.',
        'area' => 'admin',
        'default' => true,
    ],
    'pdf_documents' => [
        'label' => 'PDF documents',
        'description' => 'Order summary (pro-forma) and delivery note PDFs for each order, and a price list / catalogue PDF for salons and shops.',
        'area' => 'admin',
        'default' => true,
    ],
    'excel_import' => [
        'label' => 'Excel import and export',
        'description' => 'Update prices and stock or add products from an Excel / CSV file, with a preview and undo, and download the catalogue as Excel.',
        'area' => 'admin',
        'default' => true,
    ],
];
