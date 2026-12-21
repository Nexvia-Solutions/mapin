// An invented Express-style service: the host test only needs files Mapin reads, not a real app.
const routes = require('./routes');

function start(app) {
    app.use('/api', routes);
    return fetch('/api/health');
}

module.exports = { start };
