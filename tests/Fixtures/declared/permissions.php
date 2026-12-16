<?php

// An invented shop's ACL: each entry lists the route names it covers.
return [
    ['key' => 'sales', 'name' => 'shop.acl.sales', 'route' => 'orders.index'],
    ['key' => 'sales.orders', 'name' => 'shop.acl.orders', 'route' => ['orders.index', 'orders.show']],
    ['key' => 'sales.orders.view', 'name' => 'View an order', 'route' => 'orders.show'],
    ['key' => 'pages', 'name' => 'Pages', 'route' => 'pages.*'],
];
