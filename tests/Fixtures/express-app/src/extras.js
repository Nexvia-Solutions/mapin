const express = require("express");
const { requireUser } = require("./auth");
const { requireRight } = require("./rights");

const router = express.Router();

// An array of middleware, which Express flattens.
router.get("/audit", [requireUser, [requireRight("see_audit")]], audit);

// Registered only when the condition holds when the module loads.
if (process.env.DEMO) {
  router.get("/demo", requireRight("demo"), demo);
} else if (process.env.CLOSED) {
  router.get("/closed", closed);
}

router.get("/after", audit);

// Inside a function, on the module's router: only when setup() runs.
function setup() {
  router.post("/later", audit);
}
setup();

// In a loop, with a path built at runtime.
["a", "b"].forEach((n) => router.get("/loop-" + n, audit));

// On a router a function makes and returns.
function makeRouter() {
  const made = express.Router();
  made.get("/made", audit);
  return made;
}
router.use("/made", makeRouter());

// A parameter that happens to be called router is not this module's router.
function attach(router) {
  router.get("/elsewhere", audit);
}
attach(express.Router());

function audit(req, res) {
  res.json([]);
}

function demo(req, res) {
  res.end();
}

function closed(req, res) {
  res.end();
}

module.exports = router;
