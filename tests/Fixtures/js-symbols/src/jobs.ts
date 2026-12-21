// TypeScript, read once its types are removed. It imports the CommonJS module by its .js name.
import { load } from './store.js';

export interface Job {
    id: number;
}

export class Worker {
    private ticks: number = 0;

    run(job: Job): void {
        this.tick();
        load(job.id);
    }

    tick(): void {
        this.ticks += 1;
    }
}

export default function makeWorker(): Worker {
    return new Worker();
}
