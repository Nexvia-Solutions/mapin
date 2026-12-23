const { Router } = require("express");

const openRouter = Router();
const closedRouter = Router();

openRouter.get("/accounts/status", status);

closedRouter.use(audit);
closedRouter.post("/accounts/lock", lockFactory("lock"));

function status(req, res) {
  res.json({ up: true });
}

function audit(req, res, next) {
  next();
}

const lockFactory = (action) => async (req, res) => {
  res.json({ action });
};

module.exports = { openRouter, closedRouter };
