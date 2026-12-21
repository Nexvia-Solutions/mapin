// CommonJS: the exports are an object literal of names declared above.
const path = require('path');

function save(record) {
    return path.join('records', String(record.id));
}

function load(id) {
    return save({ id });
}

const cache = new Map();

module.exports = { save, load, cache };
