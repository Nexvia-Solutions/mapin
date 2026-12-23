const router = require("express").Router();

router.get("/", summary);

function summary(req, res) {
  res.json({});
}

module.exports = router;
