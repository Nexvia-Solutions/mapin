import React from 'react';

export default function PlantCards() {
    return (
        <div className="cards">
            <button type="button" onClick={() => window.location.assign('/garden/plants')}>Back to the list</button>
        </div>
    );
}
