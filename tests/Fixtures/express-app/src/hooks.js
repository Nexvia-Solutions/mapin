const express = require("express");

const router = express.Router();
router.post("/payments", receive);

function receive(req, res) {
  res.status(204).end();
}

module.exports.router = router;
