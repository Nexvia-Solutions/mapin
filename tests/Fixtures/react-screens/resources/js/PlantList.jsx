import React, { useEffect, useState } from 'react';
import axios from 'axios';
import Select from 'react-select';
import { Badge, Modal, Pager } from './ui';
import Waiting from './Waiting';
import { removePlant, savePlant } from './api';

const API = window.__garden_mobile ? '/m/garden' : '/garden';

const CHANNELS = {
    mail: { url: '/garden/notify/mail' },
    sms: { url: '/garden/notify/sms' },
};

function Toolbar({ compact, onAdd }) {
    return (
        <div className="toolbar">
            {compact && <span>Compact</span>}
            <button type="button" onClick={onAdd}>Add from the toolbar</button>
        </div>
    );
}

export default function PlantList({ home }) {
    const [plants, setPlants] = useState([]);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [kind, setKind] = useState(null);
    const [showNew, setShowNew] = useState(false);
    const [name, setName] = useState('');

    useEffect(() => {
        load();
    }, [page, search]);

    function load() {
        axios.get('/garden/plants/data', { params: { page, search } }).then((r) => setPlants(r.data));
    }

    async function save(e) {
        e.preventDefault();
        await savePlant('/garden', { name });
        setShowNew(false);
        load();
    }

    function remove(plant) {
        removePlant('/garden', plant.id).then(load);
    }

    function notify(channel) {
        const target = CHANNELS[channel] || CHANNELS.mail;
        axios.post(target.url);
    }

    function open(plant) {
        window.location.href = `/garden/plants/${plant.id}`;
    }

    return (
        <div className="card">
            <div className="card-header">
                <h2>Plants</h2>
                <span role="separator" aria-label="Resize the panel" onPointerDown={() => setShowNew(false)} />
            </div>
            <input type="text" aria-label="Search plants" value={search} onChange={(e) => setSearch(e.target.value)} />
            <Select options={[]} value={kind} onChange={setKind} />
            <button type="button" onClick={() => setShowNew(true)}>New plant</button>
            <button type="button" onClick={() => notify('sms')}>Notify</button>
            <button type="button" onClick={() => removePlant(API, 0)}>Remove the first</button>
            {window.innerWidth < 600 ? <Toolbar compact onAdd={() => setShowNew(true)} /> : <Toolbar onAdd={save} />}
            {showNew && <Toolbar compact onAdd={save} />}
            <Badge count={3} onOpen={() => setShowNew(true)} />
            <Waiting />
            <table>
                <tbody>
                    {plants.map((p) => (
                        <tr key={p.id} onClick={() => open(p)}>
                            <td>{p.name}</td>
                            <td><button type="button" onClick={() => remove(p)}>Delete</button></td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <Pager page={page} pages={10} onChange={setPage} />
            {showNew && (
                <Modal title="New plant" onClose={() => setShowNew(false)}>
                    <form onSubmit={save}>
                        <label htmlFor="plant-name">Name</label>
                        <input id="plant-name" type="text" required value={name} onChange={(e) => setName(e.target.value)} />
                        <button type="submit">Save</button>
                    </form>
                </Modal>
            )}
        </div>
    );
}
