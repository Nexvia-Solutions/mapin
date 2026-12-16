<?php

// An invented shop's admin menu, flat, with the hierarchy in the dotted key: the shape a package
// merges into config with mergeConfigFrom().
return [
    ['key' => 'sales', 'name' => 'shop.menu.sales', 'route' => 'orders.index', 'sort' => 2, 'icon' => 'cart'],
    ['key' => 'sales.orders', 'name' => 'shop.menu.orders', 'route' => 'orders.index', 'sort' => 1],
    ['key' => 'sales.reports', 'name' => 'Sales '.'report', 'url' => '/reports/sales', 'sort' => 2],
    ['key' => 'dashboard', 'name' => __('shop.menu.dashboard'), 'route' => 'pages.about', 'sort' => 1],
    ['key' => 'settings.mail', 'name' => 'Mail', 'route' => config('shop.mail_route'), 'sort' => 9],
];
