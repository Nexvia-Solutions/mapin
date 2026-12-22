const express = require("express");
const logger = require("./logger");
const { gate } = require("./gate");
const api = require("./api");

const app = express();
app.disable("x-powered-by");
app.use(logger.requestId);

app.get("/health", (req, res) => res.json({ ok: logger.uptime() }));

app.use("/hooks", require("./hooks").router);
app.use("/admin", require("./admin"));

app.use("/api", gate);
app.use("/api", api);

app.use("/extras", require("./extras"));

app.use((req, res) => res.status(404).end());

app.listen(3000);
