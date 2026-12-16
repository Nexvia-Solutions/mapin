<?php

declare(strict_types=1);

namespace Mapin\Tests\Support;

use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Functional\Contracts\MenuProvider;
use Mapin\Functional\MenuEntry;

/** A menu for the invented shop fixture, written by hand the way a host's provider would hand one over. */
final class FunctionalFixtureMenu implements MenuProvider
{
    public function menu(ExtractionContext $ctx): array
    {
        return [
            new MenuEntry('Sales', icon: 'cart', children: [
                new MenuEntry('Orders', route: 'orders.index'),
                new MenuEntry('Reports', url: 'https://shop.example.test/reports/sales'),
            ]),
            new MenuEntry('Company', children: [
                new MenuEntry('About', route: 'pages.about'),
                // A page the controller code does not reveal a view for: only the menu says it is one.
                new MenuEntry('Preferences', route: 'prefs.index'),
                new MenuEntry('Ghost', route: 'no.such.route'),
                new MenuEntry('Docs', url: 'https://elsewhere.example.test'),
            ]),
        ];
    }
}
