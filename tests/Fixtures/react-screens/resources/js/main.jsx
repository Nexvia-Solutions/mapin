import React from 'react';
import { createRoot } from 'react-dom/client';
import PlantList from './PlantList';
import PlantCards from './PlantCards';
import Waiting from './Waiting';

document.addEventListener('DOMContentLoaded', () => {
    const el = document.getElementById('plants-app');
    if (el) {
        let Screen = PlantList;
        if (window.__garden_cards) {
            Screen = PlantCards;
        }
        createRoot(el).render(<Screen home={el.dataset.home} />);
    }

    const elsewhere = document.getElementById('seeds-app');
    if (elsewhere) {
        createRoot(elsewhere).render(<PlantCards />);
    }

    // Two roots with one name, each in its own block: each render reads its own.
    try {
        const root = createRoot(document.getElementById('tips-app'));
        root.render(<PlantCards />);
    } catch (e) {
        console.error(e);
    }
    const helpEl = document.getElementById('help-app');
    if (helpEl) {
        try {
            const root = createRoot(helpEl);
            root.render(<Waiting />);
        } catch (e) {
            console.error(e);
        }
    }
});
