import React, { useState } from 'react';

const Waiting = () => {
    const [open, setOpen] = useState(false);
    return (
        <aside className="waiting">
            <button type="button" onClick={() => setOpen(!open)}>Water now</button>
        </aside>
    );
};

export default Waiting;
