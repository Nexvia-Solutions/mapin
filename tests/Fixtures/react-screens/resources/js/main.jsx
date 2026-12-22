import React from 'react';
import { createRoot } from 'react-dom/client';
import PlantList from './PlantList';
import PlantCards from './PlantCards';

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
});
