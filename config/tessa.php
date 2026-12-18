<?php

return [

    'site_url' => env('SITE_URL', env('FRONTEND_URL', 'https://tessa.mk')),

    /*
    | Discount cap default (owner rule Q1): all discounts together never go
    | above this % of the goods, until an admin sets another value in Admin.
    | The test run sets 100 (phpunit.xml) so tests written before the cap are
    | not affected; the cap tests set 40 themselves.
    */

    'max_discount_percentage' => (float) env('TESSA_MAX_DISCOUNT_PERCENTAGE', 40),

    /*
    |--------------------------------------------------------------------------
    | Admin Notification Email
    |--------------------------------------------------------------------------
    |
    | The email address that receives admin notifications such as new order
    | alerts. Set this in your .env file.
    |
    */

    'admin_email' => env('TESSA_ADMIN_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | Frontend URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the frontend application. Used in transactional emails
    | for links such as password reset and order details.
    |
    */

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    /*
    |--------------------------------------------------------------------------
    | Frontend Social Auth Callback Path
    |--------------------------------------------------------------------------
    |
    | The SPA route that receives the OAuth result after the backend exchanges
    | the provider authorization code for an application API token.
    |
    */

    'social_auth_callback_path' => env('FRONTEND_SOCIAL_AUTH_CALLBACK_PATH', '/auth/social/callback'),

    // Google/Facebook sign-in started in the mobile app returns here (the app's own link scheme).
    'app_social_auth_callback_url' => 'mk.tessa.app://auth/social/callback',

    // Admin -> Activity keeps this many days of user activity (pruned daily).
    'activity_log_days' => (int) env('ACTIVITY_LOG_DAYS', 180),

];
