import React from 'react';

export function Pager({ page, pages, onChange }) {
    return (
        <nav className="pager">
            <button type="button" disabled={page <= 1} onClick={() => onChange(page - 1)}>Previous</button>
            <span>{page} / {pages}</span>
            <button type="button" disabled={page >= pages} onClick={() => onChange(page + 1)}>Next</button>
        </nav>
    );
}

export function Modal({ title, onClose, children }) {
    return (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,.4)' }} onClick={onClose}>
            <div className="modal-box" onClick={(e) => e.stopPropagation()}>
                <h3 className="modal-title">{title}</h3>
                {children}
            </div>
        </div>
    );
}

export const Badge = ({ count, onOpen }) => (
    <button type="button" className="badge" onClick={onOpen}>{count} waiting</button>
);
