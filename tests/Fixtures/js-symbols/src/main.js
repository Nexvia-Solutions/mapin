import store from './store.js';
import { shout, makeWorker, whisper } from './kit';
import EventEmitter from 'events';

class Base {
    start() {
        return this.boot();
    }

    boot() {
        return store.load(1);
    }
}

export class App extends Base {
    boot() {
        super.boot();
        makeWorker();
        return shout('ready');
    }

    run(load) {
        load();
        this.start();
        this.stop();
    }
}

class Bus extends EventEmitter {
    ping() {
        this.emit('ping');
    }
}

class Panel extends HTMLElement {
    show() {
        this.attachShadow({ mode: 'open' });
    }
}

// Functions handed in and kept in fields: `this.onTick()` calls a field, not a missing method.
class Ticker {
    format = null;

    constructor({ onTick = () => {}, clock }) {
        this.onTick = onTick;
        this.clock = clock;
    }

    tick() {
        this.onTick(this.clock());
        return this.format();
    }
}

class SlowTicker extends Ticker {
    slow() {
        this.onTick();
        this.rewind();
    }
}

export function main() {
    const app = new App();
    app.run(() => whisper);
    store.nothing();
    return [Bus, Panel];
}

export const later = () => import('./missing.js');

export const byName = (name) => import(name);

main();
